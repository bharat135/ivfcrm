@extends('layouts.app')

@section('title', 'Appointments')

@section('breadcrumb')
    <li class="breadcrumb-item active">Appointments</li>
@endsection

@section('content')
<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="fw-bold mb-0">Appointment Management</h5>
    @can('appointments.create')
    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#bookModal">
        <i class="bi bi-plus-lg me-1"></i>Book Appointment
    </button>
    @endcan
</div>

@if($reopenRequests > 0)
    {{-- Appointments marked done / no-show by mistake, waiting on this admin. --}}
    <div class="alert alert-warning d-flex justify-content-between align-items-center gap-2 py-2 small" id="reopenBanner">
        <span><i class="bi bi-hourglass-split me-1"></i><strong>{{ $reopenRequests }}</strong> closed {{ Str::plural('appointment', $reopenRequests) }} waiting for your approval to be reopened.</span>
        <button type="button" class="btn btn-sm btn-warning" id="toggleReopenFilter">Show them</button>
    </div>
@endif

<!-- Filters -->
<div class="card border-0 shadow-sm mb-3">
    <div class="card-body py-2">
        <div class="row g-2 align-items-end">
            <div class="col-6 col-md-2">
                <div class="input-group input-group-sm" title="Appointment date: from">
                    <span class="input-group-text">From</span>
                    <input type="date" class="form-control" id="filterFrom">
                </div>
            </div>
            <div class="col-6 col-md-2">
                <div class="input-group input-group-sm" title="Appointment date: to">
                    <span class="input-group-text">To</span>
                    <input type="date" class="form-control" id="filterTo">
                </div>
            </div>
            <div class="col-6 col-md-2">
                <select class="form-select form-select-sm" id="filterAgent" title="Who booked the appointment">
                    <option value="">All agents (booked by)</option>
                    @foreach($agents as $u)
                        <option value="{{ $u->id }}">{{ $u->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-2">
                <select class="form-select form-select-sm" id="filterDoctor">
                    <option value="">All doctors</option>
                    @foreach($doctors as $d)
                        <option value="{{ $d->id }}">Dr. {{ $d->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-2">
                <select class="form-select form-select-sm" id="filterCenter">
                    <option value="">All centers</option>
                    @foreach($centers as $c)
                        <option value="{{ $c->id }}">{{ $c->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-2">
                <select class="form-select form-select-sm" id="filterStatus">
                    <option value="">All statuses</option>
                    @foreach($statuses as $st)
                        <option value="{{ $st }}">{{ Str::of($st)->replace('_', ' ')->ucfirst() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-2">
                <select class="form-select form-select-sm" id="filterType">
                    <option value="">All types</option>
                    @foreach($types as $t)
                        <option value="{{ $t }}">{{ Str::of($t)->replace('_', ' ')->ucfirst() }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-2">
                <div class="btn-group btn-group-sm w-100">
                    <button type="button" class="btn btn-outline-secondary" id="quickToday">Today</button>
                    <button type="button" class="btn btn-outline-secondary" id="quickWeek">This week</button>
                    <button type="button" class="btn btn-outline-secondary" id="quickMonth">Month</button>
                </div>
            </div>
            <div class="col-6 col-md-2">
                <button class="btn btn-outline-secondary btn-sm w-100" id="resetFilters">Reset</button>
            </div>
            <div class="col-12 col-md-3 ms-auto">
                {{-- Every appointment the filters match, not only the page on screen. --}}
                <div class="btn-group btn-group-sm w-100">
                    <a href="#" class="btn btn-outline-success" id="downloadAllXlsx" title="Download all appointments matching the filters as Excel">
                        <i class="bi bi-file-earmark-spreadsheet me-1"></i>Download all (Excel)
                    </a>
                    <a href="#" class="btn btn-outline-success" id="downloadAllCsv" title="Download all appointments matching the filters as CSV">
                        <i class="bi bi-filetype-csv me-1"></i>CSV
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card border-0 shadow-sm">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover table-sm mb-0" id="appointmentTable" style="width:100%">
                <thead class="table-light">
                    <tr>
                        {{-- Secondary columns are hidden on phones so the table fits the screen. --}}
                        <th>Patient</th><th class="d-none d-md-table-cell">Mobile</th><th>Doctor</th>
                        <th>Date</th><th class="d-none d-md-table-cell">Slot</th><th class="d-none d-lg-table-cell">Type</th>
                        <th>Status</th><th class="d-none d-lg-table-cell">Center</th><th class="d-none d-lg-table-cell">Booked by</th><th width="120">Actions</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
    </div>
</div>

@include('appointments._support')

<!-- Book Modal -->
<div class="modal fade" id="bookModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h6 class="modal-title">Book Appointment</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Doctor <span class="text-danger">*</span></label>
                        <select class="form-select" id="bookDoctor" required>
                            <option value="">Select Doctor</option>
                            @foreach($doctors as $d)
                                <option value="{{ $d->id }}" data-center="{{ $d->center_id ?? '' }}">
                                    Dr. {{ $d->name }}{{ $d->specialization ? ' — ' . $d->specialization : '' }}{{ $d->center ? ' (' . $d->center->name . ')' : '' }}
                                </option>
                            @endforeach
                        </select>
                        @if($doctors->isEmpty())
                            <div class="form-text text-danger">
                                No active doctors yet.
                                @can('doctors.create')
                                    <a href="{{ route('settings.doctors.index') }}">Add doctors under Settings → Doctors</a> first.
                                @else
                                    Ask an administrator to add doctors under Settings → Doctors.
                                @endcan
                            </div>
                        @endif
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Center <span class="text-danger">*</span></label>
                        <select class="form-select" id="bookCenter" required>
                            @foreach($centers as $c)
                                <option value="{{ $c->id }}">{{ $c->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Date &amp; Time <span class="text-danger">*</span></label>
                        <input type="text" class="form-control flatpickr-dt" id="bookScheduledAt" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Duration (minutes)</label>
                        <select class="form-select" id="bookDuration">
                            <option value="30">30 min</option>
                            <option value="45">45 min</option>
                            <option value="60">60 min</option>
                            <option value="90">90 min</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Type</label>
                        <select class="form-select" id="bookType">
                            <option value="consultation">Consultation</option>
                            <option value="follow_up">Follow-Up</option>
                            <option value="procedure">Procedure</option>
                            <option value="investigation">Investigation</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Patient (if existing)</label>
                        <select class="form-select" id="bookPatient" style="width:100%">
                            <option value="">New / Walk-In</option>
                        </select>
                        <div class="form-text">Search any enquiry by name or mobile; it need not be assigned to you.</div>
                    </div>
                    <div class="col-12">
                        <label class="form-label small fw-semibold">Notes</label>
                        <textarea class="form-control" id="bookNotes" rows="2"></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button class="btn btn-primary btn-sm" id="saveAppointment">Book Appointment</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
flatpickr('.flatpickr-dt', { enableTime: true, altInput: true, altFormat: 'd-m-Y h:i K', dateFormat: 'Y-m-d H:i', minDate: 'today', minuteIncrement: 15 });

// Only offer doctors who consult at the chosen centre (doctors with no centre consult everywhere).
function filterDoctorsByCenter() {
    const center = $('#bookCenter').val();
    $('#bookDoctor option[data-center]').each(function () {
        const own = $(this).data('center');
        const show = !center || !own || String(own) === String(center);
        $(this).prop('hidden', !show).prop('disabled', !show);
    });
    if ($('#bookDoctor option:selected').prop('disabled')) $('#bookDoctor').val('');
}
$('#bookCenter').on('change', filterDoctorsByCenter);
$('#bookModal').on('show.bs.modal', filterDoctorsByCenter);
filterDoctorsByCenter();

// Any enquiry can be booked in, not only the ones assigned to the person booking.
$('#bookPatient').select2({
    dropdownParent: $('#bookModal'),
    placeholder: 'New / Walk-In',
    allowClear: true,
    minimumInputLength: 0,
    ajax: {
        url: '{{ route("appointments.people") }}',
        dataType: 'json',
        delay: 250,
        data: params => ({ q: params.term || '' }),
        processResults: data => data,
        cache: true,
    },
});

// The banner narrows the list to the appointments waiting for a reopen approval.
let reopenOnly = new URLSearchParams(window.location.search).get('reopen') === '1';
function syncReopenToggle() { $('#toggleReopenFilter').text(reopenOnly ? 'Show all appointments' : 'Show them'); }
syncReopenToggle();
$('#toggleReopenFilter').on('click', function () {
    reopenOnly = !reopenOnly;
    syncReopenToggle();
    table.ajax.reload();
});

const filterInputs = '#filterFrom,#filterTo,#filterAgent,#filterDoctor,#filterCenter,#filterStatus,#filterType';
function currentFilters() {
    return {
        from:      $('#filterFrom').val(),
        to:        $('#filterTo').val(),
        agent_id:  $('#filterAgent').val(),
        doctor_id: $('#filterDoctor').val(),
        center_id: $('#filterCenter').val(),
        status:    $('#filterStatus').val(),
        type:      $('#filterType').val(),
    };
}

const table = $('#appointmentTable').DataTable({
    processing: true, serverSide: true,
    order: [[3, 'desc']],   // Scheduled, newest first
    ajax: {
        url: '{{ route("appointments.index") }}',
        data: d => { Object.assign(d, currentFilters()); if (reopenOnly) d.reopen = 1; },
    },
    columns: [
        // Walk-ins booked straight from an enquiry have no patient row yet; show the enquiry.
        { data: 'patient.wife_name', defaultContent: '—', render: (d, t, row) => d || (row.lead && row.lead.name) || '—' },
        { data: 'patient.mobile', defaultContent: '—', className: 'd-none d-md-table-cell', render: (d, t, row) => d || (row.lead && row.lead.mobile) || '—' },
        { data: 'doctor.name', defaultContent: '—', render: d => d ? 'Dr. ' + d : '—' },
        // On phones the slot column is hidden, so the time rides with the date.
        { data: 'scheduled_at', render: d => FUI.date(d) + '<span class="d-md-none d-block small text-muted">' + FUI.time(d) + '</span>' },
        { data: 'scheduled_at', render: d => FUI.time(d), className: 'd-none d-md-table-cell' },
        { data: 'type', render: d => `<span class="badge bg-info text-dark">${d}</span>`, className: 'd-none d-lg-table-cell' },
        { data: 'status', render: d => {
            const c = {booked:'primary',confirmed:'info',visited:'success',cancelled:'danger',no_show:'warning text-dark',rescheduled:'secondary'};
            return `<span class="badge bg-${c[d]||'secondary'}">${d}</span>`;
        }},
        { data: 'center.code', defaultContent: '—', className: 'd-none d-lg-table-cell' },
        { data: 'creator.name', defaultContent: '—', className: 'd-none d-lg-table-cell' },
        { data: 'action', orderable: false, searchable: false }
    ],
    // Export lives in the filter bar (Download all): the whole filtered list, not just this page.
    buttons: [],
    language: { emptyTable: FUI.emptyState('bi-calendar-check', 'No appointments', 'Book one from a lead or patient record.') }
});

window.appointmentTable = table;

$(filterInputs).on('change', () => table.ajax.reload());
$('#resetFilters').on('click', () => { $(filterInputs).val(''); table.ajax.reload(); });

// Quick ranges set the From/To dates.
const iso = d => d.toISOString().slice(0, 10);
function setRange(from, to) { $('#filterFrom').val(iso(from)); $('#filterTo').val(iso(to)); table.ajax.reload(); }
$('#quickToday').on('click', () => { const d = new Date(); setRange(d, d); });
$('#quickWeek').on('click', () => {
    const d = new Date(), day = (d.getDay() + 6) % 7;          // Monday = 0
    const from = new Date(d); from.setDate(d.getDate() - day);
    const to = new Date(from); to.setDate(from.getDate() + 6);
    setRange(from, to);
});
$('#quickMonth').on('click', () => {
    const d = new Date();
    setRange(new Date(d.getFullYear(), d.getMonth(), 1), new Date(d.getFullYear(), d.getMonth() + 1, 0));
});

// Download all: the server applies the same filters and returns every matching appointment.
function exportUrl(format) {
    const p = new URLSearchParams({ format, ...currentFilters() });
    if (reopenOnly) p.set('reopen', '1');
    return '{{ route("appointments.export") }}?' + p.toString();
}
$('#downloadAllXlsx').on('click', function (e) { e.preventDefault(); window.location = exportUrl('xlsx'); });
$('#downloadAllCsv').on('click', function (e) { e.preventDefault(); window.location = exportUrl('csv'); });

$('#saveAppointment').on('click', function() {
    $.post('{{ route("appointments.store") }}', {
        doctor_id:        $('#bookDoctor').val(),
        center_id:        $('#bookCenter').val(),
        scheduled_at:     $('#bookScheduledAt').val(),
        duration_minutes: $('#bookDuration').val(),
        type:             $('#bookType').val(),
        lead_id:          $('#bookPatient').val() || null,
        patient_id:       ($('#bookPatient').select2('data')[0] || {}).patient_id || null,
        notes:            $('#bookNotes').val(),
    }).done(r => {
        if (r.success) {
            toastr.success('Appointment booked successfully.');
            bootstrap.Modal.getInstance($('#bookModal')[0]).hide();
            $('#bookPatient').val(null).trigger('change');
            table.ajax.reload();
        }
    }).fail(x => toastr.error((x.responseJSON && x.responseJSON.message) || 'Could not book the appointment.'));
});
</script>
@endpush
