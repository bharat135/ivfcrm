@php
    /** @var array $report Output of AgentPerformanceReport::build(). */
    $from   = $report['from'];
    $to     = $report['to'];
    $span   = $from->isSameDay($to) ? $to->format('l, d F Y') : $from->format('d M Y') . ' to ' . $to->format('d M Y');
    $cell   = 'border:1px solid #cfd4da;padding:8px 14px;font-size:14px;text-align:center;white-space:nowrap;';
    $head   = $cell . 'background:#f1f3f5;font-weight:600;';
    $totals = $report['totals'];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Team telecalling summary</title>
</head>
<body style="margin:0;padding:24px;background:#f6f7f9;font-family:Segoe UI,Arial,sans-serif;color:#212529;">
    <div style="max-width:760px;margin:0 auto;background:#fff;border:1px solid #e3e6ea;border-radius:8px;padding:24px;">
        <h2 style="margin:0 0 4px;font-size:18px;">Team telecalling summary</h2>
        <p style="margin:0 0 16px;color:#6c757d;font-size:13px;">{{ $span }} · {{ count($report['rows']) }} agents · generated {{ now()->format('d-m-Y h:i A') }}</p>

        <table cellspacing="0" cellpadding="0" style="border-collapse:collapse;width:100%;">
            <thead>
                <tr>
                    <th style="{{ $head }}">Team Dial Count</th>
                    <th style="{{ $head }}">Connected</th>
                    <th style="{{ $head }}">Appointmented</th>
                    <th style="{{ $head }}">Visited</th>
                    <th style="{{ $head }}">Missed visit</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <td style="{{ $cell }}font-size:20px;font-weight:600;">{{ number_format($totals['dials']) }}</td>
                    <td style="{{ $cell }}font-size:20px;font-weight:600;">{{ number_format($totals['connected']) }}</td>
                    <td style="{{ $cell }}font-size:20px;font-weight:600;">{{ number_format($totals['appointments_booked']) }}</td>
                    <td style="{{ $cell }}font-size:20px;font-weight:600;">{{ number_format($totals['visited']) }}</td>
                    <td style="{{ $cell }}font-size:20px;font-weight:600;">{{ number_format($totals['missed_visits']) }}</td>
                </tr>
            </tbody>
        </table>

        <p style="margin:16px 0 0;color:#6c757d;font-size:12px;">
            Totals across all active telecallers. Dials are outbound calls; connected means answered or with talk time.
            Appointmented counts bookings made in the period; Visited and Missed visit count appointments scheduled in the period.
            The agent-wise breakdown is in the separate "Telecalling report" mail. Live figures: <a href="{{ route('dashboard', ['from' => $from->toDateString(), 'to' => $to->toDateString()]) }}">{{ config('app.name') }} dashboard</a>.
        </p>
    </div>
</body>
</html>
