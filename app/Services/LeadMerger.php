<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\Patient;
use App\Support\PatientJourney;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Folds duplicate enquiries for one mobile number into a single lead.
 *
 * One person is one lead: `leads.mobile` is unique. Before that index existed,
 * a webhook delivered twice in the same second could open two leads (with two
 * patient files and two WhatsApp threads) for the same number, and agents then
 * worked both. Merging keeps all of that work: every call, follow-up,
 * appointment, activity and message is moved onto the surviving lead, its
 * patient file and its thread, and the duplicate rows are deleted outright,
 * since even a soft-deleted row would hold the number against the index.
 *
 * The survivor is the oldest live lead. The working state (owner, stage,
 * disposition, next follow-up) comes from whichever copy was worked last,
 * unless the other one is already Booked, which is never undone.
 */
class LeadMerger
{
    /** `teams.lead_id` is the team leader (a user), not an enquiry. */
    private const NOT_AN_ENQUIRY = ['teams'];

    /** The working state, taken as a whole from one copy. */
    private const WORK_STATE = [
        'assigned_to', 'assigned_at', 'stage_id', 'disposition_id', 'sub_disposition_id',
        'status', 'next_follow_up_at', 'last_activity_at', 'score', 'score_band',
    ];

    /** Never copied from the duplicate. */
    private const LEAD_KEEP = [
        'id', 'uuid', 'mobile', 'dedup_hash', 'patient_id', 'merged_into_id',
        'created_at', 'updated_at', 'deleted_at', 'extra', 'remark',
        'contact_attempts', 'first_contacted_at', 'lead_date',
    ];

    private const PATIENT_KEEP = [
        'id', 'patient_code', 'lead_id', 'mobile', 'dedup_hash', 'meta', 'journey_stage',
        'registered_at', 'first_enquiry_at', 'created_at', 'updated_at', 'deleted_at',
    ];

    /** @var array<string,list<string>> column => tables that carry it */
    private array $tables = [];

    /**
     * Lead ids per duplicated mobile, survivor first.
     *
     * @return Collection<int,list<int>>
     */
    public function duplicateGroups(): Collection
    {
        return Lead::withTrashed()
            ->whereNotNull('mobile')
            ->select('mobile')
            ->groupBy('mobile')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('mobile')
            ->map(fn (string $mobile) => Lead::withTrashed()
                ->where('mobile', $mobile)
                ->orderByRaw('deleted_at IS NOT NULL')
                ->orderBy('id')
                ->pluck('id')
                ->all())
            ->values();
    }

    /**
     * Merge every duplicate group.
     *
     * @return int Duplicate leads folded away.
     */
    public function mergeAll(?callable $progress = null): int
    {
        $merged = 0;

        foreach ($this->duplicateGroups() as $ids) {
            $keepId = array_shift($ids);

            foreach ($ids as $dupId) {
                $this->merge($keepId, $dupId);
                $merged++;

                if ($progress) {
                    $progress($keepId, $dupId);
                }
            }
        }

        return $merged;
    }

    public function merge(int $keepId, int $dupId): void
    {
        DB::transaction(function () use ($keepId, $dupId) {
            $keep = Lead::withTrashed()->lockForUpdate()->findOrFail($keepId);
            $dup  = Lead::withTrashed()->lockForUpdate()->findOrFail($dupId);

            $this->mergeLeadFields($keep, $dup);
            $patientId = $this->mergePatients($keep, $dup);

            foreach ($this->tablesWith('lead_id') as $table) {
                if (in_array($table, self::NOT_AN_ENQUIRY, true) || $table === 'patients') {
                    continue;
                }
                DB::table($table)->where('lead_id', $dup->id)->update(['lead_id' => $keep->id]);
            }

            DB::table('patients')->where('lead_id', $dup->id)->update(['lead_id' => $keep->id]);
            DB::table('leads')->where('merged_into_id', $dup->id)->update(['merged_into_id' => $keep->id]);
            $this->moveTags(Lead::class, $dup->id, $keep->id);

            $keep->patient_id = $patientId;
            $keep->saveQuietly();

            $this->mergeConversations($keep);

            DB::table('leads')->where('id', $dup->id)->delete();

            LeadActivity::create([
                'lead_id'     => $keep->id,
                'type'        => 'system',
                'title'       => 'Lead Merged',
                'description' => "Duplicate lead #{$dup->id} for the same mobile was merged into this record.",
            ]);
        });
    }

    private function mergeLeadFields(Lead $keep, Lead $dup): void
    {
        $stateFrom = $this->stateSource($keep, $dup);

        if ($stateFrom === $dup) {
            foreach (self::WORK_STATE as $column) {
                $keep->{$column} = $dup->{$column};
            }
        }

        foreach ($dup->getAttributes() as $column => $value) {
            if (in_array($column, self::LEAD_KEEP, true) || in_array($column, self::WORK_STATE, true)) {
                continue;
            }
            if (blank($keep->getAttributes()[$column] ?? null) && ! blank($value)) {
                $keep->setRawAttributes(array_merge($keep->getAttributes(), [$column => $value]));
            }
        }

        $keep->contact_attempts   = (int) $keep->contact_attempts + (int) $dup->contact_attempts;
        $keep->first_contacted_at = $this->earliest($keep->first_contacted_at, $dup->first_contacted_at);
        $keep->lead_date          = $this->earliest($keep->lead_date, $dup->lead_date);
        $keep->remark             = $this->joinText($keep->remark, $dup->remark);
        $keep->extra              = array_merge((array) $dup->extra, (array) $keep->extra);

        if ($keep->trashed() && ! $dup->trashed()) {
            $keep->deleted_at = null;
        }
    }

    /** Booked is never undone; otherwise the copy worked last wins. */
    private function stateSource(Lead $keep, Lead $dup): Lead
    {
        if ($keep->status === 'won') {
            return $keep;
        }
        if ($dup->status === 'won') {
            return $dup;
        }

        $k = $keep->last_activity_at;
        $d = $dup->last_activity_at;

        return $d && (! $k || $d->gt($k)) ? $dup : $keep;
    }

    /** @return int|null The surviving patient file. */
    private function mergePatients(Lead $keep, Lead $dup): ?int
    {
        $kp = $keep->patient_id ? Patient::withTrashed()->find($keep->patient_id) : null;
        $dp = $dup->patient_id ? Patient::withTrashed()->find($dup->patient_id) : null;

        if (! $dp || ($kp && $kp->id === $dp->id)) {
            return $kp?->id;
        }

        if (! $kp) {
            DB::table('patients')->where('id', $dp->id)->update(['lead_id' => $keep->id]);

            return $dp->id;
        }

        // A registered file (one with a patient ID) is the one that survives:
        // the ID and its registration date belong together.
        if (blank($kp->patient_code) && filled($dp->patient_code)) {
            [$kp, $dp] = [$dp, $kp];
        }
        $kp->lead_id = $keep->id;

        foreach ($dp->getAttributes() as $column => $value) {
            if (in_array($column, self::PATIENT_KEEP, true)) {
                continue;
            }
            if (blank($kp->getAttributes()[$column] ?? null) && ! blank($value)) {
                $kp->setRawAttributes(array_merge($kp->getAttributes(), [$column => $value]));
            }
        }

        if (PatientJourney::rank($dp->journey_stage) > PatientJourney::rank($kp->journey_stage)) {
            $kp->journey_stage = $dp->journey_stage;
        }
        $kp->first_enquiry_at = $this->earliest($kp->first_enquiry_at, $dp->first_enquiry_at);
        $kp->meta             = array_merge((array) $dp->meta, (array) $kp->meta);
        if ($kp->trashed() && ! $dp->trashed()) {
            $kp->deleted_at = null;
        }
        $kp->saveQuietly();

        foreach ($this->tablesWith('patient_id') as $table) {
            DB::table($table)->where('patient_id', $dp->id)->update(['patient_id' => $kp->id]);
        }
        $this->moveTags(Patient::class, $dp->id, $kp->id);

        DB::table('patients')->where('id', $dp->id)->delete();

        return $kp->id;
    }

    /** One thread per channel and contact: fold the rest into the oldest. */
    private function mergeConversations(Lead $keep): void
    {
        DB::table('conversations')
            ->where('lead_id', $keep->id)
            ->orderBy('id')
            ->get()
            ->groupBy(fn ($c) => $c->channel . '|' . $c->contact_identifier)
            ->each(function (Collection $threads) use ($keep) {
                $main = $threads->shift();

                foreach ($threads as $other) {
                    foreach ($this->tablesWith('conversation_id') as $table) {
                        DB::table($table)->where('conversation_id', $other->id)->update(['conversation_id' => $main->id]);
                    }

                    DB::table('conversations')->where('id', $main->id)->update(array_filter([
                        'unread_count'      => (int) $main->unread_count + (int) $other->unread_count,
                        'last_message_at'   => max($main->last_message_at, $other->last_message_at),
                        'last_inbound_at'   => max($main->last_inbound_at, $other->last_inbound_at),
                        'window_expires_at' => max($main->window_expires_at, $other->window_expires_at),
                        'patient_id'        => $main->patient_id ?: $other->patient_id,
                        'contact_name'      => $main->contact_name ?: $other->contact_name,
                    ], fn ($v) => $v !== null));

                    DB::table('conversations')->where('id', $other->id)->delete();
                }

                DB::table('conversations')->where('id', $main->id)->update([
                    'patient_id'  => $keep->patient_id,
                    'assigned_to' => $keep->assigned_to ?? $main->assigned_to,
                ]);
            });
    }

    private function moveTags(string $type, int $from, int $to): void
    {
        if (! Schema::hasTable('taggables')) {
            return;
        }

        $existing = DB::table('taggables')->where('taggable_type', $type)->where('taggable_id', $to)->pluck('tag_id');

        DB::table('taggables')->where('taggable_type', $type)->where('taggable_id', $from)
            ->whereIn('tag_id', $existing)->delete();
        DB::table('taggables')->where('taggable_type', $type)->where('taggable_id', $from)
            ->update(['taggable_id' => $to]);
    }

    /** @return list<string> */
    private function tablesWith(string $column): array
    {
        if (! isset($this->tables[$column])) {
            $this->tables[$column] = collect(Schema::getTableListing(schemaQualified: false))
                ->filter(fn (string $table) => Schema::hasColumn($table, $column))
                ->values()
                ->all();
        }

        return $this->tables[$column];
    }

    private function earliest($a, $b): ?Carbon
    {
        $a = $a ? Carbon::parse($a) : null;
        $b = $b ? Carbon::parse($b) : null;

        if (! $a || ! $b) {
            return $a ?: $b;
        }

        return $a->lt($b) ? $a : $b;
    }

    private function joinText(?string $a, ?string $b): ?string
    {
        $a = trim((string) $a);
        $b = trim((string) $b);

        if ($a === '' || $a === $b) {
            return $b !== '' ? $b : ($a !== '' ? $a : null);
        }
        if ($b === '' || str_contains($a, $b)) {
            return $a;
        }

        return $a . ' | ' . $b;
    }
}
