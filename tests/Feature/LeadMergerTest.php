<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Patient;
use App\Models\User;
use App\Rules\UniqueLeadMobile;
use App\Services\LeadMerger;
use App\Services\LeadService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Concerns\UsesProjectDatabase;
use Tests\TestCase;

/**
 * One mobile number, one lead: the unique index, and the merge that folds the
 * twins created before it into one record without losing any work.
 */
class LeadMergerTest extends TestCase
{
    use DatabaseTransactions, UsesProjectDatabase;

    private function mobile(): string
    {
        return '9' . random_int(100000000, 999999999);
    }

    private function lead(string $mobile, array $extra = []): Lead
    {
        return app(LeadService::class)->create(['name' => 'Merge Test', 'mobile' => $mobile, 'source_name' => 'phpunit'] + $extra, autoAssign: false);
    }

    private function thread(Lead $lead, string $wamid, ?string $number = null): int
    {
        $number ??= '91' . $lead->mobile;
        $id = DB::table('conversations')->insertGetId([
            'channel' => 'whatsapp', 'lead_id' => $lead->id, 'patient_id' => $lead->patient_id,
            'contact_identifier' => $number, 'wa_id' => $number,
            'status' => 'open', 'unread_count' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('messages')->insert([
            'conversation_id' => $id, 'direction' => 'inbound', 'provider_message_id' => $wamid,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    public function test_the_database_refuses_a_second_lead_for_one_mobile(): void
    {
        $mobile = $this->mobile();
        $this->lead($mobile);

        $this->expectException(QueryException::class);

        // Straight past LeadService, which would hand back the existing lead.
        Lead::create(['name' => 'Twin', 'mobile' => $mobile]);
    }

    public function test_merging_moves_every_piece_of_work_onto_the_oldest_lead(): void
    {
        $keep = $this->lead($this->mobile(), ['remark' => 'first form']);
        $dup  = $this->lead($this->mobile(), ['email' => 'twin@example.com', 'remark' => 'second form']);

        $agent = User::first();
        $dup->forceFill(['status' => 'working', 'assigned_to' => $agent->id, 'last_activity_at' => now()->addHour(), 'contact_attempts' => 2])->saveQuietly();
        $keep->forceFill(['contact_attempts' => 1, 'last_activity_at' => now()])->saveQuietly();

        DB::table('follow_ups')->insert(['lead_id' => $dup->id, 'scheduled_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('call_logs')->insert(['lead_id' => $dup->id, 'patient_id' => $dup->patient_id, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('appointments')->insert(['lead_id' => $dup->id, 'patient_id' => $dup->patient_id, 'scheduled_at' => now()->addDays(2), 'created_at' => now(), 'updated_at' => now()]);
        $keepThread = $this->thread($keep, 'wamid.MERGE-A-' . $keep->id);
        // Twins share one number, so their threads share one contact.
        $dupThread  = $this->thread($dup, 'wamid.MERGE-B-' . $dup->id, '91' . $keep->mobile);
        $dupPatient = $dup->patient_id;

        app(LeadMerger::class)->merge($keep->id, $dup->id);

        $this->assertNull(Lead::withTrashed()->find($dup->id), 'The duplicate lead must be gone, not soft-deleted.');
        $this->assertNull(Patient::withTrashed()->find($dupPatient), 'The duplicate patient file must be gone.');
        $this->assertNull(DB::table('conversations')->find($dupThread));

        $keep->refresh();
        $this->assertSame(1, DB::table('follow_ups')->where('lead_id', $keep->id)->count());
        $this->assertSame(1, DB::table('call_logs')->where('lead_id', $keep->id)->where('patient_id', $keep->patient_id)->count());
        $this->assertSame(1, DB::table('appointments')->where('lead_id', $keep->id)->where('patient_id', $keep->patient_id)->count());
        $this->assertSame(2, DB::table('messages')->where('conversation_id', $keepThread)->count());
        $this->assertSame(2, (int) DB::table('conversations')->where('id', $keepThread)->value('unread_count'));

        // The copy worked last decides the working state; blanks are filled in.
        $this->assertSame('working', $keep->status);
        $this->assertSame($agent->id, $keep->assigned_to);
        $this->assertSame(3, (int) $keep->contact_attempts);
        $this->assertSame('twin@example.com', $keep->email);
        $this->assertSame('first form | second form', $keep->remark);
        $this->assertTrue($keep->activities()->where('title', 'Lead Merged')->exists());
    }

    public function test_a_booked_lead_is_never_downgraded_by_its_twin(): void
    {
        $keep = $this->lead($this->mobile());
        $dup  = $this->lead($this->mobile());

        $keep->forceFill(['status' => 'won', 'last_activity_at' => now()->subDay()])->saveQuietly();
        $dup->forceFill(['status' => 'working', 'last_activity_at' => now()])->saveQuietly();

        app(LeadMerger::class)->merge($keep->id, $dup->id);

        $this->assertSame('won', $keep->fresh()->status);
    }

    public function test_a_deleted_lead_comes_back_when_its_number_enquires_again(): void
    {
        $mobile = $this->mobile();
        $lead   = $this->lead($mobile);
        $lead->delete();

        $again = $this->lead($mobile);

        $this->assertSame($lead->id, $again->id);
        $this->assertFalse($again->fresh()->trashed());
    }

    public function test_editing_a_lead_to_another_leads_number_is_a_validation_error(): void
    {
        $taken = $this->lead($this->mobile());
        $mine  = $this->lead($this->mobile());

        $clash = Validator::make(['mobile' => '+91 ' . $taken->mobile], ['mobile' => [new UniqueLeadMobile($mine->id)]]);
        $own   = Validator::make(['mobile' => $mine->mobile], ['mobile' => [new UniqueLeadMobile($mine->id)]]);

        $this->assertTrue($clash->fails());
        $this->assertStringContainsString("#{$taken->id}", $clash->errors()->first('mobile'));
        $this->assertTrue($own->passes());
    }

    public function test_changing_a_mobile_updates_its_dedup_hash(): void
    {
        $lead = $this->lead($this->mobile());
        $new  = $this->mobile();

        $lead->update(['mobile' => $new]);

        $this->assertSame(\App\Support\PhoneNumber::dedupHash($new), $lead->fresh()->dedup_hash);
    }
}
