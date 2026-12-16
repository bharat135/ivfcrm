<?php

namespace App\Exports;

use App\Models\Lead;
use App\Support\AcquisitionChannel;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/**
 * Every enquiry the current filters match, not just the page on screen, with
 * the last remark alongside the disposition so the sheet reads like the
 * worklist does.
 */
class LeadsExport implements FromQuery, WithHeadings, WithMapping, ShouldAutoSize
{
    public function __construct(private Builder $query) {}

    public function query()
    {
        return $this->query
            ->with(['source:id,name', 'stage:id,name', 'disposition:id,name', 'subDisposition:id,name',
                'assignedTo:id,name', 'center:id,name', 'campaign:id,name', 'patient:id,patient_code'])
            ->orderByDesc('leads.created_at');
    }

    public function headings(): array
    {
        return [
            'Name', 'Mobile', 'Alt. mobile', 'Email', 'Patient code', 'Came from', 'Sub source', 'Campaign',
            'Stage', 'Status', 'Disposition', 'Stop-call reason', 'Remark', 'Assigned to', 'Assigned on',
            'Center', 'Score', 'Next follow-up', 'Last activity', 'Added on',
        ];
    }

    public function map($lead): array
    {
        /** @var Lead $lead */
        return [
            $lead->name,
            PhoneNumber::display($lead->mobile),
            PhoneNumber::display($lead->alt_mobile),
            $lead->email,
            $lead->patient?->patient_code,
            AcquisitionChannel::label($lead->channel),
            $lead->sub_source ?: ($lead->source?->name ?: $lead->utm_source),
            $lead->campaign?->name,
            $lead->stage?->name,
            $lead->status,
            $lead->disposition?->name,
            $lead->subDisposition?->name,
            $lead->remark,
            $lead->assignedTo?->name,
            $lead->assigned_at?->format('d-m-Y H:i'),
            $lead->center?->name,
            $lead->score_band,
            $lead->next_follow_up_at?->format('d-m-Y H:i'),
            $lead->last_activity_at?->format('d-m-Y H:i'),
            $lead->created_at?->format('d-m-Y H:i'),
        ];
    }
}
