<?php

namespace App\Http\Controllers;

use App\Models\Campaign;
use App\Models\Center;
use App\Models\LeadSource;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\Reports\AgentPerformanceReport;
use App\Services\Reports\CrmAnalytics;
use App\Support\AcquisitionChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The dashboard: the whole CRM in cards, over a date range and filters.
 * The page renders the filter bar and the card registry; every number
 * comes from summary() and card(), scoped to what the user may see.
 */
class DashboardController extends Controller
{
    public function __construct(private DashboardService $service, private CrmAnalytics $analytics) {}

    public function index(Request $request)
    {
        $user = $request->user();

        return view('dashboard.index', [
            'filters' => CrmAnalytics::filters($request->all()),
            'config'  => CrmAnalytics::config($user),
            'options' => [
                'center_id'      => Center::active()->orderBy('name')->pluck('name', 'id'),
                // Supervisors pick any agent; an agent's own list is only ever theirs.
                'assigned_to'    => $user->can('view_all_leads') || $user->hasRole(['Super Admin', 'Management', 'Marketing Head', 'Center Manager'])
                    ? User::active()->whereHas('roles', fn ($q) => $q->whereIn('name', AgentPerformanceReport::AGENT_ROLES))->orderBy('name')->pluck('name', 'id')
                    : collect([$user->id => $user->name]),
                'lead_source_id' => LeadSource::active()->orderBy('name')->pluck('name', 'id'),
                'channel'        => collect(AcquisitionChannel::options()),
                'campaign_id'    => Campaign::orderByDesc('id')->pluck('name', 'id'),
                'stage_id'       => PipelineStage::active()->orderBy('sort_order')->pluck('name', 'id'),
                'status'         => collect(CrmAnalytics::STATUSES),
                'score_band'     => collect(CrmAnalytics::SCORES),
            ],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $this->validateRange($request);

        return response()->json($this->analytics->summary($request->user(), CrmAnalytics::filters($request->all())));
    }

    public function card(Request $request, string $id): JsonResponse
    {
        $this->validateRange($request);
        abort_unless(array_key_exists($id, CrmAnalytics::cards()), 404);

        return response()->json($this->analytics->card(
            $request->user(),
            CrmAnalytics::filters($request->all()),
            $id,
            $request->only(['type', 'ms', 'dim', 'gran', 'sub'])
        ));
    }

    /** The people or records behind one number on the dashboard. */
    public function records(Request $request): JsonResponse
    {
        $this->validateRange($request);
        $request->validate(['ms' => ['required', 'string'], 'pf' => ['nullable', 'date'], 'pt' => ['nullable', 'date'], 'hour' => ['nullable', 'integer', 'between:0,23']]);

        return response()->json($this->analytics->records(
            $request->user(),
            CrmAnalytics::filters($request->all()),
            $request->only(['ms', 'dim', 'key', 'by', 'bykey', 'hour', 'pf', 'pt', 'card', 'sub'])
        ));
    }

    public function options(Request $request, string $key): JsonResponse
    {
        $this->validateRange($request);
        abort_unless(array_key_exists($key, CrmAnalytics::FILTERS), 404);

        return response()->json($this->analytics->options($request->user(), CrmAnalytics::filters($request->all()), $key));
    }

    private function validateRange(Request $request): void
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to'   => ['nullable', 'date'],
        ]);
    }

    public function pipeline(Request $request)
    {
        $user = Auth::user();
        $kanban = $this->service->getPipelineKanban($user->center_id);
        return view('dashboard.pipeline', compact('kanban'));
    }

    public function telecallerStats(Request $request)
    {
        $user  = Auth::user();
        $stats = $this->service->getTelecallerStats($user->id);
        return response()->json($stats);
    }
}
