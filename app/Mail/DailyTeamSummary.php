<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The one-line team summary that goes with the agent-wise telecalling report:
 * team dial count, connected, appointments booked, visited and missed visits
 * for the period.
 */
class DailyTeamSummary extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array $report Output of AgentPerformanceReport::build(). */
    public function __construct(public array $report) {}

    public function envelope(): Envelope
    {
        $day  = $this->report['to']->format('d-m-Y');
        $span = $this->report['from']->isSameDay($this->report['to'])
            ? $day
            : $this->report['from']->format('d-m-Y') . ' to ' . $day;

        return new Envelope(subject: 'Team telecalling summary · ' . $span);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.daily-team-summary', with: ['report' => $this->report]);
    }
}
