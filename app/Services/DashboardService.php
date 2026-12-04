<?php

namespace App\Services;

use App\Models\CallLog;
use App\Models\Lead;

class DashboardService
{
    public function getPipelineKanban(?int $centerId = null): array
    {
        $stages = \App\Models\PipelineStage::active()->get();
        $leads = Lead::with('assignedTo:id,name')
            ->whereNotIn('status', ['lost', 'junk'])
            ->when($centerId, fn($q) => $q->where('center_id', $centerId))
            ->select('id', 'name', 'mobile', 'stage_id', 'assigned_to', 'score_band')
            ->get()
            ->each(fn ($l) => $l->setAttribute('mobile', \App\Support\PhoneNumber::display($l->mobile)))
            ->groupBy('stage_id');

        return $stages->map(fn($stage) => [
            'stage' => $stage,
            'leads' => $leads->get($stage->id, collect()),
            'count' => $leads->get($stage->id, collect())->count(),
        ])->toArray();
    }

    public function getTelecallerStats(int $userId, string $date = null): array
    {
        $date = $date ?? today()->toDateString();

        $calls = CallLog::where('user_id', $userId)->whereDate('created_at', $date);

        return [
            'total_calls'      => (clone $calls)->count(),
            'connected_calls'  => (clone $calls)->where('status', 'completed')->count(),
            'total_duration'   => (clone $calls)->sum('duration_seconds'),
            'dispositions'     => (clone $calls)
                ->selectRaw('disposition_id, COUNT(*) as cnt')
                ->groupBy('disposition_id')
                ->with('disposition:id,name,color')
                ->get(),
        ];
    }
}
