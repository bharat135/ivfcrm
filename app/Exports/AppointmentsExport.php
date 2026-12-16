<?php

namespace App\Exports;

use App\Models\Appointment;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

/** Every appointment the current filters match, with who booked it. */
class AppointmentsExport implements FromQuery, WithHeadings, WithMapping, ShouldAutoSize
{
    public function __construct(private Builder $query) {}

    public function query()
    {
        return $this->query
            ->with(['patient:id,wife_name,mobile', 'lead:id,name,mobile', 'doctor:id,name', 'center:id,name',
                'creator:id,name', 'canceller:id,name'])
            ->orderByDesc('appointments.scheduled_at');
    }

    public function headings(): array
    {
        return [
            'Patient', 'Mobile', 'Doctor', 'Date', 'Time', 'Duration (min)', 'Type', 'Status', 'Center',
            'Booked by', 'Booked on', 'Notes', 'Cancel reason', 'Cancelled by',
        ];
    }

    public function map($a): array
    {
        /** @var Appointment $a */
        return [
            $a->patient?->wife_name ?: $a->lead?->name,
            PhoneNumber::display($a->patient?->mobile ?: $a->lead?->mobile),
            $a->doctor ? 'Dr. ' . $a->doctor->name : null,
            $a->scheduled_at?->format('d-m-Y'),
            $a->scheduled_at?->format('h:i A'),
            $a->duration_minutes,
            $a->type,
            $a->status,
            $a->center?->name,
            $a->creator?->name,
            $a->created_at?->format('d-m-Y H:i'),
            $a->notes,
            $a->cancel_reason,
            $a->canceller?->name,
        ];
    }
}
