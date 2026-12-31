<?php

namespace App\Services\Reports;

use App\Models\Appointment;
use App\Models\CallLog;
use App\Models\FollowUp;
use App\Models\Lead;
use App\Models\PipelineStage;
use App\Models\TreatmentCycle;
use App\Models\User;
use App\Support\AcquisitionChannel;
use App\Support\PhoneNumber;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The dashboard's analytics engine. Every card is a measure (a SQL aggregate)
 * cut by a dimension (a SQL group expression) over one of a few bases:
 *
 *   leads         the leads created in the range, visible to the user, narrowed by the filters
 *   calls         calls made in the range to leads the user may see, same filters
 *   appointments  appointments scheduled in the range, likewise
 *   followups     follow-ups due in the range
 *   cycles        treatment cycles started in the range
 *   spend         ad spend recorded in the range (channel_spend)
 *
 * The registry in cards() says which measures, dimensions and chart types
 * each card offers; the page reads the same registry, so the server never
 * runs a combination the card does not show.
 */
class CrmAnalytics
{
    public const STATUSES = ['new' => 'New', 'working' => 'Working', 'won' => 'Won (booked)', 'lost' => 'Lost', 'junk' => 'Junk'];
    public const SCORES   = ['hot' => 'Hot', 'warm' => 'Warm', 'cold' => 'Cold'];

    /** Global filter: request key => the lead column it narrows on. Values are lists. */
    public const FILTERS = [
        'center_id'      => 'leads.center_id',
        'assigned_to'    => 'leads.assigned_to',
        'lead_source_id' => 'leads.lead_source_id',
        'channel'        => 'leads.channel',
        'campaign_id'    => 'leads.campaign_id',
        'stage_id'       => 'leads.stage_id',
        'status'         => 'leads.status',
        'score_band'     => 'leads.score_band',
    ];

    /** Dimension => the global filter key it maps to, for click-to-filter and per-card filters. */
    public const DIM_FILTER = [
        'center' => 'center_id', 'agent' => 'assigned_to', 'source' => 'lead_source_id', 'channel' => 'channel',
        'campaign' => 'campaign_id', 'stage' => 'stage_id', 'status' => 'status', 'score' => 'score_band',
    ];

    /** The filters ad spend can honour; with any other active, spend figures are not shown. */
    private const SPEND_FILTERS = ['center_id', 'campaign_id', 'channel'];

    /** Older rows carry the raw provider name rather than the normalised channel. */
    private const LEGACY_CHANNELS = [
        'meta' => AcquisitionChannel::META_ADS, 'facebook' => AcquisitionChannel::META_ADS, 'fb' => AcquisitionChannel::META_ADS,
        'google' => AcquisitionChannel::GOOGLE_ADS, 'adwords' => AcquisitionChannel::GOOGLE_ADS,
        'walk-in' => AcquisitionChannel::WALK_IN, 'walkin' => AcquisitionChannel::WALK_IN, 'offline' => AcquisitionChannel::WALK_IN,
        'website' => AcquisitionChannel::LANDING_PAGE, 'csv' => AcquisitionChannel::IMPORT,
    ];

    private const WEEKDAYS = [2 => 'Mon', 3 => 'Tue', 4 => 'Wed', 5 => 'Thu', 6 => 'Fri', 7 => 'Sat', 1 => 'Sun'];

    /** Bucketed dimensions: [upper bound inclusive or null, label]. */
    private const BUCKETS = [
        'resp'    => [[5, '< 5 min'], [30, '5-30 min'], [60, '30-60 min'], [240, '1-4 hrs'], [1440, '4-24 hrs'], [null, '> 1 day']],
        'vdays'   => [[0, 'Same day'], [3, '1-3 days'], [7, '4-7 days'], [14, '8-14 days'], [null, '15+ days']],
        'lage'    => [[0, 'Today'], [3, '1-3 days'], [7, '4-7 days'], [14, '8-14 days'], [null, '15+ days']],
        'talk'    => [[30, '< 30 sec'], [120, '30 sec - 2 min'], [300, '2-5 min'], [null, '5+ min']],
        'ageband' => [[25, '20-25'], [30, '26-30'], [35, '31-35'], [40, '36-40'], [null, '40+']],
        'trying'  => [[0, '< 1 year'], [2, '1-2 years'], [5, '3-5 years'], [null, '5+ years']],
    ];

    private const FIXED_LISTS = [
        'wa'   => ['none' => 'Not messaged', 'sent' => 'Sent', 'delivered' => 'Delivered', 'read' => 'Read', 'replied' => 'Replied'],
        'fu'   => ['completed' => 'Completed', 'pending' => 'Pending', 'overdue' => 'Overdue'],
        'appt' => ['booked' => 'Booked', 'confirmed' => 'Confirmed', 'visited' => 'Visited', 'no_show' => 'No show', 'cancelled' => 'Cancelled'],
        'status' => self::STATUSES,
        'score'  => self::SCORES,
        'origin' => ['incoming' => 'Incoming (added by the team)', 'digital' => 'Digital', 'import' => 'Bulk upload'],
    ];

    /** Channels that count as digital for the lead-origin split; every other channel is an enquiry the team keyed in, except a bulk upload. */
    private const DIGITAL_CHANNELS = ['meta_ads', 'meta', 'facebook', 'fb', 'google_ads', 'google', 'adwords', 'whatsapp', 'instagram', 'messenger', 'landing_page', 'website', 'organic', 'api'];
    private const IMPORT_CHANNELS  = ['import', 'csv'];

    // -----------------------------------------------------------------
    // Registry: measures, dimensions, cards
    // -----------------------------------------------------------------

    /**
     * Measures: key => [label, base, SQL aggregate | ['ratio', numerator, denominator], format].
     * Formats: count, pct, money, avg.
     */
    public static function measures(): array
    {
        static $m = null;

        $connected = "(call_logs.status IN ('answered', 'completed') OR COALESCE(call_logs.talk_seconds, 0) > 0)";
        $wrong     = 'call_logs.disposition_id IN (' . self::dispList(['wrong', 'invalid']) . ')';

        return $m ??= [
            'leads'      => ['Leads', 'leads', 'COUNT(*)', 'count'],
            'contacted'  => ['Contacted', 'leads', 'SUM(leads.first_contacted_at IS NOT NULL OR leads.contact_attempts > 0)', 'count'],
            'untouched'  => ['Untouched leads', 'leads', 'SUM(leads.first_contacted_at IS NULL AND COALESCE(leads.contact_attempts, 0) = 0)', 'count'],
            'interested' => ['Interested', 'leads', 'SUM(leads.stage_id IN (' . self::stageList('interested') . '))', 'count'],
            'booked'     => ['Appointment', 'leads', 'SUM(leads.stage_id IN (' . self::stageList('consultation-booked') . ") OR EXISTS (SELECT 1 FROM appointments a WHERE a.lead_id = leads.id AND a.deleted_at IS NULL AND a.status <> 'cancelled'))", 'count'],
            'visited'    => ['Visited', 'leads', 'SUM(leads.stage_id IN (' . self::stageList('consultation-visited') . ") OR EXISTS (SELECT 1 FROM appointments a WHERE a.lead_id = leads.id AND a.deleted_at IS NULL AND a.status = 'visited'))", 'count'],
            'noshow'     => ['No show', 'leads', "SUM(EXISTS (SELECT 1 FROM appointments a WHERE a.lead_id = leads.id AND a.deleted_at IS NULL AND a.status = 'no_show'))", 'count'],
            // Booked = went on to treatment: closed as won, the patient file in treatment, or a cycle opened.
            'won'        => ['Booked', 'leads', "SUM(leads.status = 'won' OR EXISTS (SELECT 1 FROM patients p WHERE p.id = leads.patient_id AND p.deleted_at IS NULL AND (p.journey_stage IN ('treatment', 'closed') OR EXISTS (SELECT 1 FROM treatment_cycles t WHERE t.patient_id = p.id))))", 'count'],
            'dead'       => ['Lost / junk', 'leads', "SUM(leads.status IN ('lost', 'junk'))", 'count'],
            'active'     => ['Active leads', 'leads', "SUM(leads.status NOT IN ('won', 'lost', 'junk'))", 'count'],
            'stopped'    => ['Stop calls', 'leads', 'SUM(leads.disposition_id IN (' . self::dispList(['stop']) . '))', 'count'],
            'cinv'       => ['Investigation', 'leads', 'SUM(leads.stage_id IN (' . self::stageList('investigation') . '))', 'count'],
            'cplan'      => ['Treatment plan', 'leads', 'SUM(leads.stage_id IN (' . self::stageList('treatment-planning') . '))', 'count'],
            'civf'       => ['IVF started', 'leads', 'SUM(leads.stage_id IN (' . self::stageList('ivf-started') . '))', 'count'],
            'cet'        => ['Embryo transfer', 'leads', 'SUM(leads.stage_id IN (' . self::stageList('embryo-transfer') . '))', 'count'],
            'cpreg'      => ['Pregnancy positive', 'leads', 'SUM(leads.stage_id IN (' . self::stageList('pregnancy-positive') . '))', 'count'],

            'calls'      => ['Dials', 'calls', "SUM(call_logs.direction = 'outbound')", 'count'],
            'conn'       => ['Connected', 'calls', "SUM(call_logs.direction = 'outbound' AND (call_logs.status IN ('answered', 'completed') OR COALESCE(call_logs.talk_seconds, 0) > 0))", 'count'],
            'missed'     => ['Missed calls', 'calls', "SUM(call_logs.provider = 'tata' AND call_logs.direction = 'inbound' AND call_logs.ended_at IS NOT NULL AND call_logs.status NOT IN ('completed', 'answered', 'ringing', 'in_progress') AND COALESCE(call_logs.talk_seconds, 0) = 0)", 'count'],
            'allcalls'   => ['Calls', 'calls', 'COUNT(*)', 'count'],
            'qsum'       => ['Quality total', 'calls', 'SUM(call_audits.quality_score)', 'count'],
            'qcnt'       => ['Audited calls', 'calls', 'COUNT(call_audits.quality_score)', 'count'],
            'talk'       => ['Talk time', 'calls', 'SUM(COALESCE(call_logs.talk_seconds, 0))', 'dur'],
            // Outbound call outcomes, one bucket per call: answered, rang out, never connected, wrong number.
            'ansok'      => ['Answered', 'calls', "SUM(call_logs.direction = 'outbound' AND $connected AND NOT ($wrong))", 'count'],
            'npu'        => ['Not picked up', 'calls', "SUM(call_logs.direction = 'outbound' AND NOT $connected AND COALESCE(call_logs.status, '') IN ('no_answer', 'busy', 'ringing'))", 'count'],
            'ncon'       => ['Not connected', 'calls', "SUM(call_logs.direction = 'outbound' AND NOT $connected AND COALESCE(call_logs.status, '') NOT IN ('no_answer', 'busy', 'ringing'))", 'count'],
            'wrong'      => ['Wrong number', 'calls', "SUM(call_logs.direction = 'outbound' AND $wrong)", 'count'],

            'appts'      => ['Appointments', 'appointments', 'COUNT(*)', 'count'],
            'abook'      => ['Appointments booked', 'bookings', "SUM(appointments.status <> 'cancelled')", 'count'],
            'avisited'   => ['Visited', 'appointments', "SUM(appointments.status = 'visited')", 'count'],
            'anoshow'    => ['No show', 'appointments', "SUM(appointments.status = 'no_show')", 'count'],
            'fus'        => ['Follow-ups', 'followups', 'COUNT(*)', 'count'],
            'fuoverdue'  => ['Overdue follow-ups', 'followups', "SUM(follow_ups.status = 'pending' AND follow_ups.scheduled_at < NOW())", 'count'],
            'fudone'     => ['Done', 'followups', "SUM(follow_ups.status = 'completed')", 'count'],
            'futoday'    => ['Due today', 'followups', "SUM(follow_ups.status <> 'completed' AND DATE(follow_ups.scheduled_at) = CURDATE())", 'count'],
            'fupend'     => ['Pending', 'followups', "SUM(follow_ups.status <> 'completed' AND follow_ups.scheduled_at >= NOW())", 'count'],
            'cycles'     => ['Cycles', 'cycles', 'COUNT(*)', 'count'],
            'pkg'        => ['Package value', 'cycles', 'SUM(COALESCE(treatment_cycles.package_amount, 0))', 'money'],
            'paid'       => ['Collected', 'cycles', 'SUM(COALESCE(treatment_cycles.paid_amount, 0))', 'money'],
            'spend'      => ['Spend', 'spend', 'SUM(channel_spend.spend)', 'money'],

            'contactR'   => ['Contact rate', null, ['ratio', 'contacted', 'leads'], 'pct'],
            'bookR'      => ['Lead to appointment', null, ['ratio', 'booked', 'leads'], 'pct'],
            'visitR'     => ['Lead to visit', null, ['ratio', 'visited', 'leads'], 'pct'],
            'showR'      => ['Appointment to visit', null, ['ratio', 'visited', 'booked'], 'pct'],
            'convR'      => ['Lead to booking', null, ['ratio', 'won', 'leads'], 'pct'],
            'connR'      => ['Connect rate', null, ['ratio', 'conn', 'calls'], 'pct'],
            'ashowR'     => ['Appointment to visit', null, ['ratio', 'avisited', 'appts'], 'pct'],
            'qs'         => ['Call quality (of 10)', null, ['ratio', 'qsum', 'qcnt'], 'avg'],
            'cpl'        => ['Cost per lead', null, ['ratio', 'spend', 'leads'], 'money'],
            'cpv'        => ['Cost per visit', null, ['ratio', 'spend', 'visited'], 'money'],
            'cpc'        => ['Cost per booking', null, ['ratio', 'spend', 'won'], 'money'],
            'fuR'        => ['Follow-ups done', null, ['ratio', 'fudone', 'fus'], 'pct'],
            'avgtalk'    => ['Avg talk time', null, ['ratio', 'talk', 'conn'], 'dur'],
            'dpl'        => ['Dials per lead', null, ['ratio', 'calls', 'leads'], 'avg'],
            'icR'        => ['Interested per connect', null, ['ratio', 'interested', 'conn'], 'pct'],
        ];
    }

    /** Dimension labels, and the ones whose order is fixed rather than by value. */
    public const DIMS = [
        'center' => 'Centre', 'agent' => 'Agent', 'channel' => 'Channel', 'source' => 'Source', 'campaign' => 'Campaign',
        'stage' => 'Stage', 'status' => 'Status', 'score' => 'Score', 'lost' => 'Lost reason', 'outcome' => 'Outcome',
        'appt' => 'Appointment status', 'fu' => 'Follow-up', 'resp' => 'First response', 'wd' => 'Weekday', 'city' => 'City',
        'ageband' => 'Age band', 'trying' => 'Trying since', 'vdays' => 'Lead to visit', 'talk' => 'Talk time',
        'doctor' => 'Doctor', 'wa' => 'WhatsApp', 'cyc' => 'Cycle type', 'lage' => 'Lead age', 'origin' => 'Lead origin',
    ];
    private const ORDERED = ['stage', 'status', 'score', 'resp', 'wd', 'ageband', 'trying', 'vdays', 'lage', 'wa', 'talk', 'fu', 'appt', 'origin'];

    /** The cards, as the page shows them. */
    public static function cards(): array
    {
        return [
            'trend'      => ['title' => 'Leads, appointments and visits', 'w' => 8, 'types' => ['line', 'area', 'col'], 'series' => ['leads', 'contacted', 'abook', 'avisited', 'won'], 'on' => ['leads', 'abook', 'avisited'], 'sub' => 'channel', 'time' => true, 'note' => 'Appointments by the day they were booked, visits by the appointment day'],
            'calltrend'  => ['title' => 'Calling activity', 'w' => 8, 'types' => ['line', 'area', 'col'], 'series' => ['calls', 'conn', 'missed'], 'on' => ['calls', 'conn'], 'sub' => 'agent', 'time' => true, 'note' => 'Calls made in the period'],
            'appttrend'  => ['title' => 'Appointments over time', 'w' => 8, 'types' => ['line', 'area', 'col'], 'series' => ['appts', 'avisited', 'anoshow'], 'on' => ['appts', 'avisited', 'anoshow'], 'sub' => 'center', 'time' => true, 'note' => 'By the appointment date'],
            'spendtrend' => ['title' => 'Ad spend over time', 'w' => 8, 'types' => ['area', 'line', 'col'], 'series' => ['spend'], 'on' => ['spend'], 'sub' => 'campaign', 'time' => true],
            'funnel'     => ['title' => 'Conversion funnel', 'w' => 4, 'types' => ['funnel', 'col'], 'funnel' => ['leads', 'contacted', 'interested', 'booked', 'visited', 'won'], 'sub' => 'center'],
            'journey'    => ['title' => 'Treatment journey', 'w' => 6, 'types' => ['funnel', 'col'], 'funnel' => ['visited', 'cinv', 'cplan', 'civf', 'cet', 'cpreg'], 'sub' => 'center'],
            'rates'      => ['title' => 'Key rates', 'w' => 4, 'types' => ['gauge'], 'gauge' => ['contactR', 'connR', 'bookR', 'showR', 'visitR', 'convR'], 'sub' => 'center'],
            'team'       => ['title' => 'Team performance', 'w' => 12, 'types' => ['group', 'bar'], 'dims' => ['agent', 'center'], 'series' => ['calls', 'conn', 'booked', 'visited', 'noshow'], 'ms' => ['visited', 'calls', 'conn', 'booked', 'noshow', 'visitR', 'connR', 'qs'], 'sub' => 'center'],
            'channel'    => ['title' => 'Lead sources', 'w' => 4, 'types' => ['donut', 'bar', 'col'], 'ms' => ['leads', 'booked', 'visited', 'won', 'visitR', 'cpl'], 'dims' => ['source', 'channel', 'campaign'], 'extra' => ['contactR', 'interested', 'dpl'], 'sub' => 'center'],
            'stage'      => ['title' => 'Pipeline stage', 'w' => 4, 'types' => ['bar', 'donut', 'col'], 'ms' => ['leads'], 'dims' => ['stage', 'status', 'score'], 'sub' => 'agent'],
            'heat'       => ['title' => 'When leads arrive', 'w' => 4, 'types' => ['heat', 'col'], 'ms' => ['leads', 'booked', 'visited', 'visitR'], 'dims' => ['wd'], 'heat' => true, 'sub' => 'channel'],
            'center'     => ['title' => 'Centre comparison', 'w' => 6, 'types' => ['group', 'stack', 'bar'], 'dims' => ['center', 'agent', 'channel'], 'series' => ['leads', 'booked', 'visited', 'won'], 'ms' => ['visited', 'leads', 'booked', 'won', 'visitR'], 'by' => 'status', 'sub' => 'channel'],
            'agents'     => ['title' => 'Agent performance', 'w' => 6, 'types' => ['bar', 'scatter', 'group'], 'dims' => ['agent'], 'series' => ['leads', 'booked', 'visited', 'won'], 'ms' => ['visited', 'visitR', 'booked', 'leads', 'calls', 'connR'], 'scatter' => ['calls', 'visited'], 'sub' => 'center'],
            'lost'       => ['title' => 'Why leads are lost', 'w' => 4, 'types' => ['bar', 'donut'], 'ms' => ['leads'], 'dims' => ['lost'], 'sub' => 'source'],
            'outcome'    => ['title' => 'Call outcomes', 'w' => 4, 'types' => ['donut', 'bar'], 'ms' => ['allcalls'], 'dims' => ['outcome'], 'sub' => 'agent', 'note' => 'Dispositions on calls made in the period'],
            'resp'       => ['title' => 'First response time', 'w' => 4, 'types' => ['col', 'bar'], 'ms' => ['leads', 'bookR', 'visitR'], 'dims' => ['resp'], 'sub' => 'agent'],
            'quality'    => ['title' => 'Lead quality by source', 'w' => 6, 'types' => ['stack', 'bar'], 'dims' => ['source', 'channel', 'campaign', 'agent'], 'ms' => ['visitR', 'leads', 'convR'], 'by' => 'score', 'sub' => 'center'],
            'score'      => ['title' => 'Lead score', 'w' => 6, 'types' => ['stack', 'bar', 'donut'], 'dims' => ['center', 'agent', 'score'], 'ms' => ['leads', 'visitR'], 'by' => 'score', 'sub' => 'channel'],
            'callteam'   => ['title' => 'Dials and connects by agent', 'w' => 6, 'types' => ['group', 'bar'], 'dims' => ['agent', 'center'], 'series' => ['calls', 'conn', 'missed'], 'ms' => ['calls', 'conn', 'connR'], 'sub' => 'center'],
            'callheat'   => ['title' => 'Best time to call', 'w' => 6, 'types' => ['heat', 'col'], 'ms' => ['connR', 'calls', 'conn'], 'dims' => ['wd'], 'heat' => true, 'sub' => 'agent'],
            'agenthour'  => ['title' => 'Hourly calling', 'w' => 12, 'types' => ['heat', 'col'], 'ms' => ['calls', 'conn', 'talk', 'connR'], 'dims' => ['agent', 'wd'], 'heat' => true, 'seg' => true, 'sub' => 'center'],
            'callquality' => ['title' => 'Call outcomes', 'w' => 4, 'types' => ['pair'], 'pair' => [['fixed' => ['ansok', 'npu', 'ncon', 'wrong'], 'center' => ['connR', 'Answered']]], 'sub' => 'agent', 'note' => 'Outbound calls made in the period'],
            'fuagent'    => ['title' => 'Overdue follow-ups by agent', 'w' => 4, 'types' => ['bar', 'col'], 'ms' => ['fuoverdue', 'futoday', 'fupend', 'fudone', 'fus'], 'dims' => ['agent', 'center'], 'sub' => 'center', 'note' => 'Follow-ups due in the period, by the agent who owes them'],
            'origin'     => ['title' => 'Incoming vs digital leads', 'w' => 8, 'types' => ['table', 'group'], 'dims' => ['origin', 'channel', 'source', 'agent'], 'series' => ['leads', 'booked', 'visited', 'won', 'stopped'], 'sub' => 'center', 'note' => 'Incoming = enquiries the team keyed in by hand (manual, walk-in, referral); digital = ads, website, WhatsApp and social; bulk upload = imported'],
            'futalk'     => ['title' => 'Follow-ups & talk time', 'w' => 4, 'types' => ['futalk'], 'sub' => 'agent', 'note' => 'Follow-ups due in the period; talk time on connected calls'],
            'scorecard'  => ['title' => 'Telecaller scorecard', 'w' => 8, 'types' => ['table'], 'table' => 'scorecard', 'dims' => ['agent'], 'series' => ['calls', 'conn', 'leads', 'interested', 'icR', 'visited'], 'sub' => 'center'],
            'hourdisp'   => ['title' => 'Hourly dispositions', 'w' => 8, 'types' => ['hstack'], 'sub' => 'agent', 'note' => 'Outcome recorded on calls made in the period, by hour of the call'],
            'fu'         => ['title' => 'Follow-ups', 'w' => 4, 'types' => ['donut', 'bar'], 'ms' => ['fus'], 'dims' => ['fu'], 'sub' => 'agent', 'note' => 'Follow-ups due in the period'],
            'appt'       => ['title' => 'Appointment status', 'w' => 4, 'types' => ['donut', 'bar', 'col'], 'ms' => ['appts'], 'dims' => ['appt'], 'sub' => 'center', 'note' => 'Appointments scheduled in the period'],
            'apptwd'     => ['title' => 'Visits by weekday', 'w' => 4, 'types' => ['col', 'bar'], 'ms' => ['avisited', 'appts', 'anoshow', 'ashowR'], 'dims' => ['wd'], 'sub' => 'center'],
            'camp'       => ['title' => 'Campaign performance', 'w' => 12, 'types' => ['bar', 'col'], 'dims' => ['campaign', 'channel', 'source'], 'ms' => ['leads', 'booked', 'visited', 'won', 'visitR', 'spend', 'cpl', 'cpv', 'cpc'], 'sub' => 'center'],
            'cost'       => ['title' => 'Cost by campaign', 'w' => 6, 'types' => ['bar', 'col'], 'ms' => ['cpl', 'cpv', 'cpc', 'spend'], 'dims' => ['campaign', 'channel'], 'sub' => 'center'],
            'ttv'        => ['title' => 'Time to first visit', 'w' => 4, 'types' => ['col', 'bar'], 'ms' => ['visited'], 'dims' => ['vdays'], 'sub' => 'center'],
            'untouched'  => ['title' => 'Untouched leads by age', 'w' => 4, 'types' => ['col', 'bar'], 'ms' => ['untouched', 'leads'], 'dims' => ['lage'], 'sub' => 'agent'],
            'profile'    => ['title' => 'Who enquires', 'w' => 6, 'types' => ['bar', 'col', 'donut'], 'ms' => ['leads', 'visitR', 'convR'], 'dims' => ['ageband', 'trying', 'city'], 'sub' => 'center'],
            'revenue'    => ['title' => 'Revenue by centre', 'w' => 6, 'types' => ['group', 'bar', 'col'], 'dims' => ['center', 'cyc', 'doctor'], 'series' => ['pkg', 'paid'], 'ms' => ['paid', 'pkg', 'cycles'], 'sub' => 'channel', 'note' => 'Cycles started in the period'],
            'cyc'        => ['title' => 'Cycle types', 'w' => 4, 'types' => ['donut', 'bar'], 'ms' => ['cycles', 'pkg'], 'dims' => ['cyc'], 'sub' => 'center'],
            'doctor'     => ['title' => 'Visits by doctor', 'w' => 4, 'types' => ['bar', 'col'], 'ms' => ['avisited', 'appts', 'anoshow', 'ashowR'], 'dims' => ['doctor'], 'sub' => 'center'],
            'talk'       => ['title' => 'Call duration', 'w' => 4, 'types' => ['col', 'bar', 'donut'], 'ms' => ['conn'], 'dims' => ['talk'], 'sub' => 'agent', 'note' => 'Connected calls by talk time'],
            'cq'         => ['title' => 'Call quality score', 'w' => 6, 'types' => ['bar', 'col'], 'ms' => ['qs'], 'dims' => ['agent', 'center'], 'sub' => 'center', 'note' => 'Average audit score on calls in the period'],
            'wa'         => ['title' => 'WhatsApp engagement', 'w' => 4, 'types' => ['donut', 'bar', 'col'], 'ms' => ['leads'], 'dims' => ['wa'], 'sub' => 'agent', 'note' => 'Furthest state of the conversation'],
        ];
    }

    /** Tabs: label, cards (id or id:width), and the permission the tab needs. */
    public static function tabs(): array
    {
        return [
            'o' => ['label' => 'Overview',     'cards' => ['trend', 'funnel', 'callquality', 'futalk', 'fuagent', 'origin', 'channel', 'scorecard:6', 'agenthour:6', 'hourdisp:4', 'stage', 'center:4', 'untouched', 'lost', 'heat', 'wa', 'ttv', 'resp']],
            'l' => ['label' => 'Leads',        'cards' => ['trend', 'channel', 'origin', 'stage', 'heat', 'lost', 'quality', 'score', 'profile', 'untouched:6']],
            'c' => ['label' => 'Calls',        'cards' => ['calltrend', 'callquality', 'agenthour', 'hourdisp', 'futalk', 'fuagent', 'scorecard', 'rates', 'outcome', 'talk', 'callteam', 'callheat', 'cq', 'resp', 'wa:6', 'fu:6', 'untouched:6']],
            'a' => ['label' => 'Appointments', 'cards' => ['appttrend', 'funnel', 'appt', 'apptwd', 'ttv', 'doctor:6', 'center', 'agents', 'fu:6']],
            't' => ['label' => 'Team',         'cards' => ['scorecard', 'fuagent', 'team', 'agenthour', 'hourdisp', 'futalk', 'agents:4', 'callteam', 'rates', 'resp', 'cq:4', 'fu:6', 'untouched:6']],
            'm' => ['label' => 'Marketing',    'cards' => ['spendtrend', 'funnel', 'camp', 'cost', 'quality', 'channel', 'revenue:8'], 'can' => 'reports.view'],
            'k' => ['label' => 'Clinical',     'cards' => ['journey', 'revenue', 'cyc', 'doctor', 'ttv', 'profile', 'stage:6'], 'can' => 'reports.view'],
        ];
    }

    /** What the page needs to build itself: the registries plus labels. */
    public static function config(User $user): array
    {
        $tabs = array_filter(self::tabs(), fn ($t) => empty($t['can']) || $user->can($t['can']));
        $measures = [];
        foreach (self::measures() as $k => $m) {
            $measures[$k] = ['label' => $m[0], 'fmt' => $m[3]];
        }

        return [
            'cards'     => self::cards(),
            'tabs'      => $tabs,
            'measures'  => $measures,
            'dims'      => self::DIMS,
            'dimFilter' => self::DIM_FILTER,
        ];
    }

    // -----------------------------------------------------------------
    // Filters
    // -----------------------------------------------------------------

    /**
     * Normalised filters from the request: a date range (default: the last
     * 30 days) plus list values for the narrowing keys.
     */
    public static function filters(array $input): array
    {
        $from = ! empty($input['from']) ? Carbon::parse($input['from']) : today()->subDays(29);
        $to   = ! empty($input['to']) ? Carbon::parse($input['to']) : today();
        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }
        // A range longer than two years is never what anyone meant.
        if ($from->diffInDays($to) > 740) {
            $from = $to->copy()->subDays(740);
        }

        $filters = ['from' => $from->toDateString(), 'to' => $to->toDateString()];

        foreach (array_keys(self::FILTERS) as $key) {
            $value = $input[$key] ?? null;
            if (is_string($value)) {
                $value = $value === '' ? [] : explode(',', $value);
            }
            $value = array_values(array_filter(array_map('trim', (array) $value), fn ($v) => $v !== '' && $v !== null));
            if ($value !== []) {
                $filters[$key] = array_map('strval', $value);
            }
        }

        return $filters;
    }

    // -----------------------------------------------------------------
    // Public entry points
    // -----------------------------------------------------------------

    /** Headline figures: the six KPIs with sparklines and the previous period, plus the strip. */
    public function summary(User $user, array $filters): array
    {
        return $this->remember($user, $filters, 'summary', [], function () use ($user, $filters) {
            [$from, $to] = $this->range($filters);
            [$pFrom, $pTo] = $this->previous($from, $to);
            $days = $this->days($from, $to);

            // Appointments booked counts bookings made in the period, and Visited the visits that
            // took place in it, whatever the lead's date: most visits belong to older leads.
            $kpiKeys = ['leads', 'contacted', 'abook', 'avisited', 'won', 'dead'];
            $now  = $this->totals($user, $filters, $kpiKeys, $from, $to);
            $prev = $this->totals($user, $filters, $kpiKeys, $pFrom, $pTo);

            // Sparklines: the KPI counts per day, folded into at most 14 points.
            $daily = $this->dailyTotals($user, $filters, $kpiKeys, $from, $to);
            $points = min(max($days, 2), 14);
            $sparks = array_fill_keys($kpiKeys, array_fill(0, $points, 0));
            for ($i = 0; $i < $days; $i++) {
                $row = $daily[$from->copy()->addDays($i)->toDateString()] ?? null;
                if (! $row) {
                    continue;
                }
                $slot = min($points - 1, (int) floor($i / ($days / $points)));
                foreach ($kpiKeys as $k) {
                    $sparks[$k][$slot] += (int) ($row[$k] ?? 0);
                }
            }

            $kpis = [];
            foreach ($kpiKeys as $k) {
                $kpis[] = [
                    'key'      => $k,
                    'label'    => $k === 'leads' ? 'Leads created' : self::measures()[$k][0],
                    'value'    => $now[$k],
                    'previous' => $prev[$k],
                    'rate'     => in_array($k, ['leads', 'abook', 'avisited']) ? null : ($now['leads'] > 0 ? round($now[$k] / $now['leads'] * 100, 1) : 0.0),
                    'inverse'  => $k === 'dead',
                    'spark'    => $sparks[$k],
                ];
            }

            $miniKeys = ['active', 'calls', 'conn', 'fus', 'fuoverdue'];
            $strip = $this->totals($user, $filters, $miniKeys, $from, $to);
            $minis = [];
            foreach ($miniKeys as $k) {
                $m = self::measures()[$k];
                $minis[] = ['key' => $k, 'label' => $k === 'conn' ? 'Answered calls' : $m[0], 'value' => $strip[$k], 'fmt' => $m[3], 'bad' => $k === 'fuoverdue'];
            }

            return [
                'range'    => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $days],
                'previous' => ['from' => $pFrom->toDateString(), 'to' => $pTo->toDateString()],
                'kpis'     => $kpis,
                'minis'    => $minis,
            ];
        });
    }

    /**
     * One card's data. $opt: ms, dim, gran (auto|day|week|month), sub (a
     * value of the card's per-card filter dimension), type.
     */
    public function card(User $user, array $filters, string $id, array $opt): array
    {
        $def = self::cards()[$id] ?? abort(404, 'Unknown card.');

        // The per-card filter is just another global filter for this query.
        if (! empty($opt['sub']) && ! empty($def['sub']) && isset(self::DIM_FILTER[$def['sub']])) {
            $filters[self::DIM_FILTER[$def['sub']]] = [(string) $opt['sub']];
        }

        $type = in_array($opt['type'] ?? '', $def['types']) ? $opt['type'] : $def['types'][0];
        $ms   = in_array($opt['ms'] ?? '', $def['ms'] ?? []) ? $opt['ms'] : ($def['ms'][0] ?? null);
        $dim  = in_array($opt['dim'] ?? '', $def['dims'] ?? []) ? $opt['dim'] : ($def['dims'][0] ?? null);
        $gran = in_array($opt['gran'] ?? '', ['day', 'week', 'month']) ? $opt['gran'] : 'auto';

        return $this->remember($user, $filters, $id, compact('type', 'ms', 'dim', 'gran'), function () use ($user, $filters, $def, $type, $ms, $dim, $gran) {
            [$from, $to] = $this->range($filters);

            if (! empty($def['time'])) {
                return $this->timeSeries($user, $filters, $def['series'], $gran, $from, $to);
            }
            if (! empty($def['funnel'])) {
                $totals = $this->totals($user, $filters, $def['funnel'], $from, $to);
                $steps = [];
                foreach ($def['funnel'] as $k) {
                    $steps[] = ['key' => $k, 'label' => self::measures()[$k][0], 'count' => (int) $totals[$k]];
                }
                return ['kind' => 'funnel', 'steps' => $steps];
            }
            if (! empty($def['gauge'])) {
                [$pFrom, $pTo] = $this->previous($from, $to);
                $now  = $this->totals($user, $filters, $def['gauge'], $from, $to);
                $prev = $this->totals($user, $filters, $def['gauge'], $pFrom, $pTo);
                $items = [];
                foreach ($def['gauge'] as $k) {
                    $items[] = ['key' => $k, 'label' => self::measures()[$k][0], 'value' => $now[$k], 'previous' => $prev[$k]];
                }
                return ['kind' => 'gauge', 'items' => $items];
            }
            if (! empty($def['pair'])) {
                return $this->pair($user, $filters, $def['pair'], $from, $to);
            }
            if ($type === 'futalk') {
                return $this->followTalk($user, $filters, $from, $to);
            }
            if ($type === 'hstack') {
                return $this->hourStack($user, $filters, 'outcome', $from, $to);
            }
            if ($type === 'table') {
                return $this->grouped($user, $filters, $dim, $def['series'], $from, $to);
            }
            if ($type === 'heat') {
                return $this->heat($user, $filters, $dim, $ms, $from, $to);
            }
            if ($type === 'stack') {
                return $this->stacked($user, $filters, $dim, $def['by'], $from, $to);
            }
            if ($type === 'group') {
                return $this->grouped($user, $filters, $dim, $def['series'], $from, $to);
            }
            if ($type === 'scatter') {
                return $this->grouped($user, $filters, $dim, $def['scatter'], $from, $to);
            }

            return $this->grouped($user, $filters, $dim, array_values(array_unique(array_merge([$ms], $def['extra'] ?? []))), $from, $to);
        });
    }

    /**
     * The records behind one number: the rows a measure counts, narrowed to
     * a dimension value, a split value, an hour of day and/or a date bucket.
     * One row per thing counted (a lead, a call, an appointment...), newest
     * first, capped at 300, with the full count alongside.
     */
    public function records(User $user, array $filters, array $opt): array
    {
        $ms = (string) ($opt['ms'] ?? '');
        $m  = self::measures()[$ms] ?? abort(404, 'Unknown measure.');
        if (is_array($m[2])) { // a rate: list what its numerator counts
            $ms = $m[2][1];
            $m  = self::measures()[$ms];
        }
        $base = $m[1];
        if ($base === 'spend') {
            return ['base' => $base, 'total' => 0, 'rows' => [], 'note' => 'Ad spend is a figure per day and campaign, not a list of people.'];
        }

        // The per-card filter, as card() applies it.
        $def = self::cards()[$opt['card'] ?? ''] ?? null;
        if ($def && ! empty($opt['sub']) && ! empty($def['sub']) && isset(self::DIM_FILTER[$def['sub']])) {
            $filters[self::DIM_FILTER[$def['sub']]] = [(string) $opt['sub']];
        }

        [$from, $to] = $this->range($filters);
        if (! empty($opt['pf'])) {
            $from = max($from, Carbon::parse($opt['pf'])->startOfDay());
        }
        if (! empty($opt['pt'])) {
            $to = min($to, Carbon::parse($opt['pt'])->endOfDay());
        }

        $q = $this->base($base, $user, $filters, $from, $to, [$ms]);

        // The measure's own condition: SUM(cond) counts the rows where cond holds.
        if (preg_match('/^SUM\((.*)\)$/s', $m[2], $mm)) {
            $q->whereRaw('(' . $mm[1] . ') > 0');
        } elseif (preg_match('/^COUNT\((.+)\)$/s', $m[2], $mm) && trim($mm[1]) !== '*') {
            $q->whereRaw($mm[1] . ' IS NOT NULL');
        }

        foreach ([['dim', 'key'], ['by', 'bykey']] as [$dk, $kk]) {
            $dim = (string) ($opt[$dk] ?? '');
            if ($dim === '' || ! isset($opt[$kk])) {
                continue;
            }
            $expr = $this->dimExpr($dim, $base) ?? abort(422, 'That split is not available here.');
            $this->dimWhere($q, $dim, $base);
            $key = (string) $opt[$kk];
            if ($dim === 'channel') {
                $q->whereRaw('LOWER(' . $expr . ') IN (' . implode(',', array_fill(0, count($this->channelAliases([$key])), '?')) . ')', $this->channelAliases([$key]));
            } elseif ($key === '') {
                $q->whereRaw('(' . $expr . ') IS NULL');
            } else {
                $q->whereRaw('(' . $expr . ') = ?', [$key]);
            }
        }
        if (isset($opt['hour']) && $opt['hour'] !== '') {
            $q->whereRaw($this->hourExpr($base) . ' = ?', [(int) $opt['hour']]);
        }

        $agent = '(SELECT u.name FROM users u WHERE u.id = leads.assigned_to)';
        $stage = '(SELECT ps.name FROM pipeline_stages ps WHERE ps.id = leads.stage_id)';
        $disp  = fn ($col) => "(SELECT d.name FROM dispositions d WHERE d.id = $col)";
        [$when, $detail, $whenLabel] = match ($base) {
            'calls'        => ['COALESCE(call_logs.started_at, call_logs.created_at)', "CONCAT_WS(' · ', call_logs.direction, call_logs.status, IF(COALESCE(call_logs.talk_seconds, 0) > 0, CONCAT(call_logs.talk_seconds, 's talk'), NULL), " . $disp('call_logs.disposition_id') . ", (SELECT u.name FROM users u WHERE u.id = call_logs.user_id))", 'Called'],
            'appointments' => ['appointments.scheduled_at', "CONCAT_WS(' · ', appointments.status, appointments.type, (SELECT dr.name FROM doctors dr WHERE dr.id = appointments.doctor_id))", 'Scheduled'],
            'bookings'     => ['appointments.created_at', "CONCAT_WS(' · ', appointments.status, DATE_FORMAT(appointments.scheduled_at, 'for %d %b %H:%i'), (SELECT dr.name FROM doctors dr WHERE dr.id = appointments.doctor_id))", 'Booked'],
            'followups'    => ['follow_ups.scheduled_at', "CONCAT_WS(' · ', follow_ups.status, follow_ups.type, (SELECT u.name FROM users u WHERE u.id = COALESCE(follow_ups.delegated_to, follow_ups.user_id)))", 'Due'],
            'cycles'       => ['treatment_cycles.started_on', "CONCAT_WS(' · ', treatment_cycles.type, treatment_cycles.status, IF(COALESCE(treatment_cycles.package_amount, 0) > 0, CONCAT('₹', FORMAT(treatment_cycles.package_amount, 0)), NULL))", 'Started'],
            default        => ['leads.created_at', "CONCAT_WS(' · ', " . $disp('leads.disposition_id') . ', ' . $disp('leads.sub_disposition_id') . ')', 'Created'],
        };

        $total = (clone $q)->count(DB::raw('*'));
        $rows = $q->selectRaw("leads.id AS lead_id, leads.name, leads.mobile, leads.status, $agent AS agent, $stage AS stage, $when AS at, $detail AS detail")
            ->reorder()->orderByDesc(DB::raw($when))->limit(300)->get();

        return [
            'base'      => $base,
            'measure'   => $m[0],
            'whenLabel' => $whenLabel,
            'total'     => (int) $total,
            'rows'      => $rows->map(fn ($r) => [
                'id'     => (int) $r->lead_id,
                'name'   => $r->name ?: 'Unnamed',
                'mobile' => PhoneNumber::display($r->mobile),
                'agent'  => $r->agent,
                'stage'  => $r->stage,
                'status' => $r->status,
                'at'     => $r->at ? Carbon::parse($r->at)->format('d M Y H:i') : null,
                'detail' => $r->detail,
            ])->values()->all(),
        ];
    }

    /** Options for one global filter dropdown, with the lead count behind each. */
    public function options(User $user, array $filters, string $key): array
    {
        $dim = array_search($key, self::DIM_FILTER, true);
        if ($dim === false) {
            abort(404, 'Unknown filter.');
        }
        unset($filters[$key]);
        [$from, $to] = $this->range($filters);

        $counts = $this->base('leads', $user, $filters, $from, $to)
            ->selectRaw($this->dimExpr($dim, 'leads') . ' AS k, COUNT(*) AS c')
            ->groupBy('k')->pluck('c', 'k');
        if ($dim === 'channel') {
            $folded = [];
            foreach ($counts as $k => $c) {
                $folded[$this->foldChannel($k)] = ($folded[$this->foldChannel($k)] ?? 0) + $c;
            }
            $counts = collect($folded);
        }

        $out = [];
        foreach ($this->fullList($dim, $user) as $id => $label) {
            $out[] = ['value' => (string) $id, 'label' => $label, 'count' => (int) ($counts[$id] ?? 0)];
        }

        return $out;
    }

    // -----------------------------------------------------------------
    // Shapes
    // -----------------------------------------------------------------

    /** Measures over the whole base(s), ratios resolved. @return array<string,float|int|null> */
    private function totals(User $user, array $filters, array $keys, Carbon $from, Carbon $to): array
    {
        $raw = [];
        foreach ($this->byBase($keys) as $base => $mkeys) {
            if ($base === 'spend' && ! $this->spendAllowed($filters)) {
                foreach ($mkeys as $k) {
                    $raw[$k] = null;
                }
                continue;
            }
            $row = $this->base($base, $user, $filters, $from, $to, $mkeys)->selectRaw($this->selects($mkeys))->first();
            foreach ($mkeys as $k) {
                // SUM over no rows is NULL; the base ran, so that is a zero.
                $raw[$k] = $row ? ($row->{'m_' . $k} ?? 0) : 0;
            }
        }

        return $this->resolve($keys, $raw);
    }

    /** Measures cut by one dimension, merged across bases by key. */
    private function grouped(User $user, array $filters, string $dim, array $keys, Carbon $from, Carbon $to): array
    {
        $cells = [];
        foreach ($this->byBase($keys) as $base => $mkeys) {
            if ($base === 'spend' && ! $this->spendAllowed($filters)) {
                continue;
            }
            $expr = $this->dimExpr($dim, $base);
            if ($expr === null) {
                continue;
            }
            $q = $this->base($base, $user, $filters, $from, $to, $mkeys);
            $this->dimWhere($q, $dim, $base);
            $rows = $q->selectRaw("$expr AS k, " . $this->selects($mkeys))->groupBy('k')->get();
            foreach ($rows as $r) {
                $k = $this->foldKey($dim, $r->k);
                foreach ($mkeys as $m) {
                    $cells[$k][$m] = ($cells[$k][$m] ?? 0) + (float) $r->{'m_' . $m};
                }
            }
        }

        $labels = $this->labels($dim, array_keys($cells), $user);
        $out = [];
        foreach ($labels as $k => $info) {
            $values = $this->resolve($keys, $cells[$k] ?? []);
            if (! array_filter($values, fn ($v) => $v !== null && $v != 0)) {
                continue;
            }
            $out[] = ['key' => (string) $k, 'label' => $info['label'], 'color' => $info['color'] ?? null, 'values' => $values];
        }
        if (! in_array($dim, self::ORDERED)) {
            usort($out, fn ($a, $b) => ($b['values'][$keys[0]] ?? 0) <=> ($a['values'][$keys[0]] ?? 0));
        }

        $note = null;
        if (in_array('spend', array_keys($this->byBase($keys))) && ! $this->spendAllowed($filters)) {
            $note = 'Spend only answers to the centre, channel and campaign filters; clear the others to see it.';
        } elseif (in_array('spend', array_keys($this->byBase($keys))) && $this->dimExpr($dim, 'spend') === null) {
            $note = 'Spend is recorded per campaign and channel, so it cannot be split by ' . strtolower(self::DIMS[$dim]) . '.';
        }

        return ['kind' => 'grouped', 'dim' => $dim, 'filterKey' => self::DIM_FILTER[$dim] ?? null, 'rows' => $out, 'note' => $note];
    }

    /** Lead counts by dimension and a second lead attribute, for stacked bars. */
    private function stacked(User $user, array $filters, string $dim, string $by, Carbon $from, Carbon $to): array
    {
        $q = $this->base('leads', $user, $filters, $from, $to);
        $this->dimWhere($q, $dim, 'leads');
        $rows = $q->selectRaw($this->dimExpr($dim, 'leads') . ' AS k, ' . $this->dimExpr($by, 'leads') . ' AS b, COUNT(*) AS c')->groupBy('k', 'b')->get();

        $cells = [];
        foreach ($rows as $r) {
            $k = $this->foldKey($dim, $r->k);
            $b = $this->foldKey($by, $r->b);
            $cells[$k][$b] = ($cells[$k][$b] ?? 0) + (int) $r->c;
        }
        $labels = $this->labels($dim, array_keys($cells), $user);
        $byLabels = $this->fullList($by, $user);
        // Leads with no value for the split (unscored, no status) still count.
        if (collect($cells)->contains(fn ($c) => isset($c['']))) {
            $byLabels[''] = $this->fallbackLabel($by, '');
        }

        $out = [];
        foreach ($labels as $k => $info) {
            $segs = [];
            $total = 0;
            foreach ($byLabels as $bk => $bl) {
                $c = (int) ($cells[$k][$bk] ?? 0);
                $total += $c;
                $segs[] = ['key' => (string) $bk, 'label' => $bl, 'count' => $c];
            }
            if ($total > 0) {
                $out[] = ['key' => (string) $k, 'label' => $info['label'], 'total' => $total, 'segments' => $segs];
            }
        }
        if (! in_array($dim, self::ORDERED)) {
            usort($out, fn ($a, $b) => $b['total'] <=> $a['total']);
        }
        $legend = [];
        foreach ($byLabels as $bk => $bl) {
            $legend[] = ['key' => (string) $bk, 'label' => $bl, 'count' => array_sum(array_map(fn ($r) => collect($r['segments'])->firstWhere('key', (string) $bk)['count'] ?? 0, $out))];
        }

        return ['kind' => 'stack', 'dim' => $dim, 'by' => $by, 'filterKey' => self::DIM_FILTER[$dim] ?? null, 'rows' => $out, 'legend' => $legend];
    }

    /** A measure over rows of one dimension × hour of day. */
    private function heat(User $user, array $filters, string $dim, string $ms, Carbon $from, Carbon $to): array
    {
        $keys = [$ms];
        $cells = [];
        $base = null;
        foreach ($this->byBase($keys) as $b => $mkeys) {
            $base = $b;
            $q = $this->base($b, $user, $filters, $from, $to, $mkeys);
            $rows = $q->selectRaw($this->dimExpr($dim, $b) . ' AS k, ' . $this->hourExpr($b) . ' AS h, ' . $this->selects($mkeys))->groupBy('k', 'h')->get();
            foreach ($rows as $r) {
                $k = $this->foldKey($dim, $r->k);
                foreach ($mkeys as $m) {
                    $cells[$k][(int) $r->h][$m] = ($cells[$k][(int) $r->h][$m] ?? 0) + (float) $r->{'m_' . $m};
                }
            }
        }
        $labels = $this->labels($dim, array_keys($cells), $user);
        $out = [];
        foreach ($labels as $k => $info) {
            if (! isset($cells[$k]) && $dim !== 'wd') {
                continue;
            }
            $hours = [];
            for ($h = 0; $h < 24; $h++) {
                $hours[] = $this->resolve($keys, $cells[$k][$h] ?? [])[$ms];
            }
            $out[] = ['key' => (string) $k, 'label' => $info['label'], 'hours' => $hours];
        }

        $team = null;
        $rate = null;
        if ($dim !== 'wd') {
            $hk = $base === 'calls' ? array_values(array_unique([$ms, 'connR'])) : [$ms];
            $hourly = $this->hourly($user, $filters, $hk, $from, $to);
            $team = $hourly[$ms];
            $rate = $base === 'calls' ? $hourly['connR'] : null;
        }

        return ['kind' => 'heat', 'dim' => $dim, 'ms' => $ms, 'rows' => $out, 'team' => $team, 'rate' => $rate, 'hourOf' => $base === 'calls' ? 'the call' : ($base === 'appointments' ? 'the appointment' : 'lead creation')];
    }

    /** Measures per hour of day over the whole base. @return array<string,array<int,float|int|null>> key => [24 values] */
    private function hourly(User $user, array $filters, array $keys, Carbon $from, Carbon $to): array
    {
        $cells = [];
        foreach ($this->byBase($keys) as $b => $mkeys) {
            if ($b === 'spend') {
                continue;
            }
            $rows = $this->base($b, $user, $filters, $from, $to, $mkeys)->selectRaw($this->hourExpr($b) . ' AS h, ' . $this->selects($mkeys))->groupBy('h')->get();
            foreach ($rows as $r) {
                foreach ($mkeys as $m) {
                    $cells[(int) $r->h][$m] = ($cells[(int) $r->h][$m] ?? 0) + (float) $r->{'m_' . $m};
                }
            }
        }
        $zero = array_fill_keys($this->components($keys), 0);
        $out = array_fill_keys($keys, []);
        for ($h = 0; $h < 24; $h++) {
            $v = $this->resolve($keys, ($cells[$h] ?? []) + $zero);
            foreach ($keys as $k) {
                $out[$k][] = $v[$k];
            }
        }

        return $out;
    }

    /** Two donuts side by side: a fixed set of measures, or one measure cut by a dimension, each with a headline figure. */
    private function pair(User $user, array $filters, array $parts, Carbon $from, Carbon $to): array
    {
        $out = [];
        foreach ($parts as $p) {
            [$ck, $cl] = $p['center'];
            if (isset($p['fixed'])) {
                $t = $this->totals($user, $filters, array_values(array_unique(array_merge($p['fixed'], [$ck]))), $from, $to);
                $rows = [];
                foreach ($p['fixed'] as $k) {
                    $rows[] = ['key' => $k, 'label' => self::measures()[$k][0], 'value' => $t[$k] ?? 0, 'color' => null];
                }
                $center = $t[$ck];
                $filterKey = null;
            } else {
                $g = $this->grouped($user, $filters, $p['dim'], [$p['ms']], $from, $to);
                $rows = array_map(fn ($r) => ['key' => $r['key'], 'label' => $r['label'], 'value' => $r['values'][$p['ms']], 'color' => $r['color']], $g['rows']);
                $center = $this->totals($user, $filters, [$ck], $from, $to)[$ck];
                $filterKey = $g['filterKey'];
            }
            $out[] = ['label' => $cl, 'rows' => $rows, 'center' => ['value' => $center, 'fmt' => self::measures()[$ck][3], 'label' => $cl], 'filterKey' => $filterKey];
        }

        return ['kind' => 'pair', 'parts' => $out];
    }

    /** Follow-up completion and the hourly talk-time profile. */
    private function followTalk(User $user, array $filters, Carbon $from, Carbon $to): array
    {
        return [
            'kind'  => 'futalk',
            'stats' => $this->totals($user, $filters, ['fuR', 'fudone', 'futoday', 'fupend', 'fuoverdue', 'conn', 'talk', 'avgtalk'], $from, $to),
            'hours' => $this->hourly($user, $filters, ['conn', 'talk', 'avgtalk'], $from, $to),
        ];
    }

    /** Calls per hour of day, stacked by disposition (the eight commonest, the rest as Other). */
    private function hourStack(User $user, array $filters, string $by, Carbon $from, Carbon $to): array
    {
        $rows = $this->base('calls', $user, $filters, $from, $to)
            ->selectRaw($this->hourExpr('calls') . ' AS h, ' . $this->dimExpr($by, 'calls') . ' AS b, COUNT(*) AS c')
            ->groupBy('h', 'b')->get();
        $cells = [];
        $tot = [];
        foreach ($rows as $r) {
            $b = $this->foldKey($by, $r->b);
            $cells[$b][(int) $r->h] = ($cells[$b][(int) $r->h] ?? 0) + (int) $r->c;
            $tot[$b] = ($tot[$b] ?? 0) + (int) $r->c;
        }
        arsort($tot);
        $labels = $this->labels($by, array_keys($tot), $user);
        $series = [];
        $other = array_fill(0, 24, 0);
        foreach (array_keys($tot) as $k) {
            $data = [];
            for ($h = 0; $h < 24; $h++) {
                $data[] = $cells[$k][$h] ?? 0;
            }
            if (count($series) < 8) {
                $series[] = ['key' => (string) $k, 'label' => $labels[$k]['label'], 'color' => $labels[$k]['color'], 'total' => $tot[$k], 'data' => $data];
            } else {
                foreach ($data as $h => $v) {
                    $other[$h] += $v;
                }
            }
        }
        if (array_sum($other)) {
            $series[] = ['key' => '__other', 'label' => 'Other', 'color' => null, 'total' => array_sum($other), 'data' => $other];
        }

        return ['kind' => 'hstack', 'by' => $by, 'series' => $series];
    }

    /** Series over time, bucketed by day, week or month, with the previous period alongside. */
    private function timeSeries(User $user, array $filters, array $keys, string $gran, Carbon $from, Carbon $to): array
    {
        $days = $this->days($from, $to);
        if ($gran === 'auto') {
            $gran = $days <= 45 ? 'day' : ($days <= 200 ? 'week' : 'month');
        }
        [$pFrom, $pTo] = $this->previous($from, $to);

        $daily = fn (Carbon $a, Carbon $b) => $this->dailyTotals($user, $filters, $keys, $a, $b);
        $now  = $daily($from, $to);
        $prev = $daily($pFrom, $pTo);

        $bucket = fn (Carbon $d) => match ($gran) {
            'day'   => $d->toDateString(),
            'week'  => $d->copy()->startOfWeek()->toDateString(),
            default => $d->format('Y-m'),
        };
        $label = fn (Carbon $d) => match ($gran) {
            'day'   => $d->format('d M'),
            'week'  => $d->copy()->startOfWeek()->format('d M'),
            default => $d->format('M Y'),
        };

        $labels = [];
        $index  = [];
        $series = array_fill_keys($keys, []);
        $starts = [];
        $previous = array_fill_keys($keys, []);
        $rawNow = array_fill_keys($keys, []);
        $rawPrev = array_fill_keys($keys, []);
        $components = $this->components($keys);

        for ($i = 0; $i < $days; $i++) {
            $d = $from->copy()->addDays($i);
            $b = $bucket($d);
            if (! isset($index[$b])) {
                $index[$b] = count($labels);
                $labels[] = $label($d);
                $starts[] = $d->toDateString();
                foreach ($keys as $k) {
                    $rawNow[$k][] = [];
                    $rawPrev[$k][] = [];
                }
            }
            $slot = $index[$b];
            foreach ($components as $c) {
                $rawNow['_'][$slot][$c] = ($rawNow['_'][$slot][$c] ?? 0) + (float) ($now[$d->toDateString()][$c] ?? 0);
                $rawPrev['_'][$slot][$c] = ($rawPrev['_'][$slot][$c] ?? 0) + (float) ($prev[$pFrom->copy()->addDays($i)->toDateString()][$c] ?? 0);
            }
        }
        foreach ($labels as $slot => $_) {
            $n = $this->resolve($keys, $rawNow['_'][$slot] ?? []);
            $p = $this->resolve($keys, $rawPrev['_'][$slot] ?? []);
            foreach ($keys as $k) {
                $series[$k][] = $n[$k];
                $previous[$k][] = $p[$k];
            }
        }

        $totals = $this->resolve($keys, array_map(fn ($c) => array_sum(array_column($now, $c)), array_combine($components, $components)));

        return ['kind' => 'time', 'unit' => $gran, 'labels' => $labels, 'starts' => $starts, 'series' => $series, 'previous' => $previous, 'totals' => $totals,
            'note' => in_array('spend', $components) && ! $this->spendAllowed($filters) ? 'Spend only answers to the centre, channel and campaign filters; clear the others to see it.' : null];
    }

    /** @return array<string,array<string,float>> date => component => value */
    private function dailyTotals(User $user, array $filters, array $keys, Carbon $from, Carbon $to): array
    {
        $out = [];
        foreach ($this->byBase($keys) as $base => $mkeys) {
            if ($base === 'spend' && ! $this->spendAllowed($filters)) {
                continue;
            }
            $rows = $this->base($base, $user, $filters, $from, $to, $mkeys)
                ->selectRaw($this->dateExpr($base) . ' AS d, ' . $this->selects($mkeys))
                ->groupBy('d')->get();
            foreach ($rows as $r) {
                foreach ($mkeys as $m) {
                    $out[$r->d][$m] = ($out[$r->d][$m] ?? 0) + (float) $r->{'m_' . $m};
                }
            }
        }

        return $out;
    }

    // -----------------------------------------------------------------
    // Bases
    // -----------------------------------------------------------------

    /**
     * The rows a base counts over, scoped to the user, the range and the
     * filters. $needs lists the measures, so joins only needed by some
     * (call audits) are added only then.
     */
    private function base(string $base, User $user, array $filters, Carbon $from, Carbon $to, array $needs = []): Builder|QueryBuilder
    {
        $lead = new Lead();

        switch ($base) {
            case 'leads':
                $q = Lead::query()->forUser($user)->whereNull('leads.merged_into_id')->whereBetween('leads.created_at', [$from, $to]);
                break;

            case 'calls':
                $q = CallLog::query()
                    ->join('leads', 'leads.id', '=', 'call_logs.lead_id')
                    ->whereNull('leads.merged_into_id')
                    ->whereBetween(DB::raw('COALESCE(call_logs.started_at, call_logs.created_at)'), [$from, $to]);
                $lead->scopeForUser($q, $user);
                if (array_intersect($needs, ['qsum', 'qcnt'])) {
                    $q->leftJoin('call_audits', 'call_audits.call_log_id', '=', 'call_logs.id');
                }
                break;

            case 'appointments':
                $q = Appointment::query()
                    ->join('leads', 'leads.id', '=', 'appointments.lead_id')
                    ->whereNull('leads.merged_into_id')
                    ->whereBetween('appointments.scheduled_at', [$from, $to]);
                $lead->scopeForUser($q, $user);
                break;

            case 'bookings':
                $q = Appointment::query()
                    ->join('leads', 'leads.id', '=', 'appointments.lead_id')
                    ->whereNull('leads.merged_into_id')
                    ->whereBetween('appointments.created_at', [$from, $to]);
                $lead->scopeForUser($q, $user);
                break;

            case 'followups':
                $q = FollowUp::query()
                    ->join('leads', 'leads.id', '=', 'follow_ups.lead_id')
                    ->whereNull('leads.merged_into_id')
                    ->whereBetween('follow_ups.scheduled_at', [$from, $to]);
                $lead->scopeForUser($q, $user);
                break;

            case 'cycles':
                $q = TreatmentCycle::query()
                    ->join('patients', 'patients.id', '=', 'treatment_cycles.patient_id')
                    ->join('leads', 'leads.id', '=', 'patients.lead_id')
                    ->whereNull('patients.deleted_at')
                    ->whereBetween('treatment_cycles.started_on', [$from->toDateString(), $to->toDateString()]);
                $lead->scopeForUser($q, $user);
                break;

            case 'spend':
                $q = DB::table('channel_spend')->whereBetween('channel_spend.date', [$from->toDateString(), $to->toDateString()]);
                if (! empty($filters['center_id'])) {
                    $q->whereIn('channel_spend.center_id', $filters['center_id']);
                }
                if (! empty($filters['campaign_id'])) {
                    $q->whereIn('channel_spend.campaign_id', $filters['campaign_id']);
                }
                if (! empty($filters['channel'])) {
                    $q->whereIn('channel_spend.channel', $this->channelAliases($filters['channel']));
                }
                return $q;

            default:
                abort(500, "Unknown base $base.");
        }

        return $this->applyFilters($q, $filters, $base);
    }

    private function applyFilters(Builder $q, array $filters, string $base = 'leads'): Builder
    {
        foreach (self::FILTERS as $key => $column) {
            $values = $filters[$key] ?? [];
            if ($values === []) {
                continue;
            }
            // On calls, "agent" is the person who made the call; on follow-ups, the person who owes it; not the lead's owner.
            if ($key === 'assigned_to' && $base === 'calls') {
                $column = 'call_logs.user_id';
            }
            if ($key === 'assigned_to' && $base === 'followups') {
                $q->where(fn ($w) => $w->whereIn('follow_ups.delegated_to', $values)->orWhere(fn ($x) => $x->whereNull('follow_ups.delegated_to')->whereIn('follow_ups.user_id', $values)));
                continue;
            }
            if ($key === 'channel') {
                $aliases = $this->channelAliases($values);
                $q->where(function ($w) use ($aliases, $values) {
                    $w->whereIn('leads.channel', $aliases);
                    if (in_array(AcquisitionChannel::MANUAL, $values)) {
                        $w->orWhereNull('leads.channel');
                    }
                });
            } else {
                $q->whereIn($column, $values);
            }
        }

        return $q;
    }

    /** Every raw spelling a normalised channel may be stored under. */
    private function channelAliases(array $channels): array
    {
        $out = $channels;
        foreach (self::LEGACY_CHANNELS as $raw => $norm) {
            if (in_array($norm, $channels)) {
                $out[] = $raw;
            }
        }

        return array_values(array_unique($out));
    }

    private function spendAllowed(array $filters): bool
    {
        foreach (array_keys(self::FILTERS) as $key) {
            if (! empty($filters[$key]) && ! in_array($key, self::SPEND_FILTERS)) {
                return false;
            }
        }

        return true;
    }

    // -----------------------------------------------------------------
    // Dimensions
    // -----------------------------------------------------------------

    /** The SQL group expression for a dimension on a base, or null when the base cannot be cut by it. */
    private function dimExpr(string $dim, string $base): ?string
    {
        $time = match ($base) {
            'calls'        => 'COALESCE(call_logs.started_at, call_logs.created_at)',
            'appointments' => 'appointments.scheduled_at',
            'bookings'     => 'appointments.created_at',
            'followups'    => 'follow_ups.scheduled_at',
            'cycles'       => 'treatment_cycles.started_on',
            'spend'        => 'channel_spend.date',
            default        => 'leads.created_at',
        };

        return match ($dim) {
            'center'   => match ($base) { 'appointments', 'bookings' => 'appointments.center_id', 'cycles' => 'treatment_cycles.center_id', 'spend' => null, default => 'leads.center_id' },
            'agent'    => match ($base) { 'calls' => 'call_logs.user_id', 'followups' => 'COALESCE(follow_ups.delegated_to, follow_ups.user_id)', 'appointments', 'bookings' => 'appointments.created_by', 'cycles', 'spend' => null, default => 'leads.assigned_to' },
            'origin'   => $base === 'spend' ? null : "CASE WHEN LOWER(COALESCE(leads.channel, 'manual')) IN ('" . implode("','", self::DIGITAL_CHANNELS) . "') THEN 'digital' WHEN LOWER(COALESCE(leads.channel, 'manual')) IN ('" . implode("','", self::IMPORT_CHANNELS) . "') THEN 'import' ELSE 'incoming' END",
            'channel'  => $base === 'spend' ? 'channel_spend.channel' : "COALESCE(leads.channel, 'manual')",
            'source'   => $base === 'spend' ? null : 'leads.lead_source_id',
            'campaign' => $base === 'spend' ? 'channel_spend.campaign_id' : 'leads.campaign_id',
            'stage'    => $base === 'spend' ? null : 'leads.stage_id',
            'status'   => $base === 'spend' ? null : 'leads.status',
            'score'    => $base === 'spend' ? null : 'leads.score_band',
            'lost'     => 'COALESCE(leads.sub_disposition_id, leads.disposition_id)',
            'city'     => 'leads.city_id',
            'wd'       => "DAYOFWEEK($time)",
            'resp'     => $this->bucketCase('TIMESTAMPDIFF(MINUTE, leads.created_at, leads.first_contacted_at)', 'resp'),
            'lage'     => $this->bucketCase('DATEDIFF(NOW(), leads.created_at)', 'lage'),
            'vdays'    => $this->bucketCase("DATEDIFF((SELECT MIN(a.scheduled_at) FROM appointments a WHERE a.lead_id = leads.id AND a.deleted_at IS NULL AND a.status = 'visited'), leads.created_at)", 'vdays'),
            'ageband'  => $this->bucketCase('COALESCE(TIMESTAMPDIFF(YEAR, leads.wife_dob, CURDATE()), leads.age)', 'ageband'),
            'trying'   => $this->bucketCase('TIMESTAMPDIFF(YEAR, leads.trying_since, CURDATE())', 'trying'),
            'wa'       => "CASE
                WHEN EXISTS (SELECT 1 FROM conversations c JOIN messages m ON m.conversation_id = c.id WHERE c.lead_id = leads.id AND m.direction = 'inbound') THEN 'replied'
                WHEN EXISTS (SELECT 1 FROM conversations c JOIN messages m ON m.conversation_id = c.id WHERE c.lead_id = leads.id AND m.direction = 'outbound' AND (m.read_at IS NOT NULL OR m.status = 'read')) THEN 'read'
                WHEN EXISTS (SELECT 1 FROM conversations c JOIN messages m ON m.conversation_id = c.id WHERE c.lead_id = leads.id AND m.direction = 'outbound' AND (m.delivered_at IS NOT NULL OR m.status = 'delivered')) THEN 'delivered'
                WHEN EXISTS (SELECT 1 FROM conversations c JOIN messages m ON m.conversation_id = c.id WHERE c.lead_id = leads.id AND m.direction = 'outbound') THEN 'sent'
                ELSE 'none' END",
            'outcome'  => 'call_logs.disposition_id',
            'talk'     => $this->bucketCase('call_logs.talk_seconds', 'talk'),
            'appt'     => 'appointments.status',
            'doctor'   => $base === 'cycles' ? 'treatment_cycles.doctor_id' : 'appointments.doctor_id',
            'fu'       => "CASE WHEN follow_ups.status = 'completed' THEN 'completed' WHEN follow_ups.scheduled_at < NOW() THEN 'overdue' ELSE 'pending' END",
            'cyc'      => 'treatment_cycles.type',
            default    => null,
        };
    }

    /** Rows a dimension leaves out: a lost reason only exists on lost leads, talk time only on connected calls. */
    private function dimWhere(Builder|QueryBuilder $q, string $dim, string $base): void
    {
        match ($dim) {
            'lost'  => $q->whereIn('leads.status', ['lost', 'junk']),
            'resp'  => $q->whereNotNull('leads.first_contacted_at'),
            'talk'  => $q->where('call_logs.talk_seconds', '>', 0),
            'vdays' => $q->whereExists(fn ($s) => $s->selectRaw('1')->from('appointments AS v')->whereColumn('v.lead_id', 'leads.id')->whereNull('v.deleted_at')->where('v.status', 'visited')),
            default => null,
        };
    }

    private function hourExpr(string $base): string
    {
        return match ($base) {
            'calls'        => 'HOUR(COALESCE(call_logs.started_at, call_logs.created_at))',
            'appointments' => 'HOUR(appointments.scheduled_at)',
            'bookings'     => 'HOUR(appointments.created_at)',
            default        => 'HOUR(leads.created_at)',
        };
    }

    private function dateExpr(string $base): string
    {
        return match ($base) {
            'calls'        => 'DATE(COALESCE(call_logs.started_at, call_logs.created_at))',
            'appointments' => 'DATE(appointments.scheduled_at)',
            'bookings'     => 'DATE(appointments.created_at)',
            'followups'    => 'DATE(follow_ups.scheduled_at)',
            'cycles'       => 'treatment_cycles.started_on',
            'spend'        => 'channel_spend.date',
            default        => 'DATE(leads.created_at)',
        };
    }

    private function bucketCase(string $expr, string $name): string
    {
        $sql = "CASE WHEN ($expr) IS NULL THEN NULL";
        foreach (self::BUCKETS[$name] as $i => [$max, $label]) {
            $sql .= $max === null ? " ELSE 'b$i'" : " WHEN ($expr) <= $max THEN 'b$i'";
        }

        return $sql . ' END';
    }

    /** Group keys the SQL returns, normalised: legacy channel names folded, nulls kept as ''. */
    private function foldKey(string $dim, $k): string
    {
        if ($k === null) {
            return '';
        }
        if ($dim === 'channel') {
            return $this->foldChannel($k);
        }

        return (string) $k;
    }

    private function foldChannel($k): string
    {
        $k = strtolower(trim((string) $k));

        return self::LEGACY_CHANNELS[$k] ?? $k;
    }

    /**
     * Labels (and colours) for the keys a query returned, in display order:
     * the dimension's own order for fixed lists, else the key order given.
     *
     * @return array<string,array{label:string,color:?string}>
     */
    private function labels(string $dim, array $keys, User $user): array
    {
        $keys = array_map('strval', $keys);
        $list = $this->fullList($dim, $user, $keys);
        $out = [];
        if (in_array($dim, self::ORDERED)) {
            foreach ($list as $k => $label) {
                $out[(string) $k] = ['label' => $label, 'color' => $this->color($dim, (string) $k)];
            }
            foreach ($keys as $k) {
                if (! isset($out[$k])) {
                    $out[$k] = ['label' => $this->fallbackLabel($dim, $k), 'color' => null];
                }
            }
            if ($dim === 'wd') {
                $out = array_filter($out, fn ($v, $k) => $k !== '', ARRAY_FILTER_USE_BOTH);
            }
            return $out;
        }
        foreach ($keys as $k) {
            $out[$k] = ['label' => $list[$k] ?? $this->fallbackLabel($dim, $k), 'color' => $this->color($dim, $k)];
        }

        return $out;
    }

    private function fallbackLabel(string $dim, string $k): string
    {
        if ($k === '') {
            return match ($dim) {
                'agent' => 'Unassigned', 'center' => 'No centre', 'source' => 'No source', 'campaign' => 'No campaign',
                'stage' => 'No stage', 'lost' => 'No reason recorded', 'outcome' => 'No outcome', 'doctor' => 'No doctor',
                'city' => 'No city', 'cyc' => 'Untyped', 'score' => 'Unscored', default => 'Unknown',
            };
        }

        return ucfirst(str_replace(['_', '-'], ' ', $k));
    }

    private function color(string $dim, string $k): ?string
    {
        static $stageColors = null, $dispColors = null;
        if ($dim === 'channel') {
            return array_key_exists($k, AcquisitionChannel::options()) ? AcquisitionChannel::color($k) : null;
        }
        if ($dim === 'stage') {
            $stageColors ??= PipelineStage::pluck('color', 'id')->all();
            return $stageColors[(int) $k] ?? null;
        }
        if ($dim === 'outcome') {
            $dispColors ??= DB::table('dispositions')->pluck('color', 'id')->all();
            return $dispColors[(int) $k] ?? null;
        }

        return null;
    }

    /**
     * The full option list of a dimension (id => label). For lookup tables,
     * every row for small tables, else only the ids asked for.
     */
    private function fullList(string $dim, User $user, array $only = []): array
    {
        static $cache = [];
        $ck = $dim . ':' . md5(json_encode($only));
        if (isset($cache[$ck])) {
            return $cache[$ck];
        }

        $byId = function (string $table, string $column = 'name', ?string $order = null) use ($only) {
            $q = DB::table($table);
            if ($only !== []) {
                $q->whereIn('id', array_filter($only, fn ($v) => $v !== ''));
            }
            return $q->orderBy($order ?? $column)->pluck($column, 'id')->all();
        };

        $list = match ($dim) {
            'center'   => $byId('centers'),
            'agent'    => $byId('users'),
            'source'   => $byId('lead_sources'),
            'campaign' => $byId('campaigns'),
            'stage'    => PipelineStage::orderBy('sort_order')->pluck('name', 'id')->all(),
            'status'   => self::STATUSES,
            'score'    => self::SCORES,
            'channel'  => AcquisitionChannel::options(),
            'lost', 'outcome' => $byId('dispositions'),
            'city'     => $byId('cities'),
            'doctor'   => $byId('doctors'),
            'wd'       => self::WEEKDAYS,
            'wa', 'fu', 'appt', 'origin' => self::FIXED_LISTS[$dim],
            'cyc'      => [],
            default    => isset(self::BUCKETS[$dim]) ? collect(self::BUCKETS[$dim])->mapWithKeys(fn ($b, $i) => ["b$i" => $b[1]])->all() : [],
        };

        return $cache[$ck] = $list;
    }

    // -----------------------------------------------------------------
    // Measures
    // -----------------------------------------------------------------

    /** The SQL measures (ratio components expanded), grouped by base. @return array<string,string[]> */
    private function byBase(array $keys): array
    {
        $out = [];
        foreach ($this->components($keys) as $k) {
            $out[self::measures()[$k][1]][] = $k;
        }

        return $out;
    }

    /** The plain SQL measures behind a list of keys, ratios expanded. */
    private function components(array $keys): array
    {
        $out = [];
        foreach ($keys as $k) {
            $m = self::measures()[$k] ?? abort(400, "Unknown measure $k.");
            if (is_array($m[2])) {
                $out[] = $m[2][1];
                $out[] = $m[2][2];
            } else {
                $out[] = $k;
            }
        }

        return array_values(array_unique($out));
    }

    private function selects(array $keys): string
    {
        return implode(', ', array_map(fn ($k) => self::measures()[$k][2] . " AS m_$k", $keys));
    }

    /** Values for the requested keys from raw component sums; ratios computed, missing components null. */
    private function resolve(array $keys, array $raw): array
    {
        $out = [];
        foreach ($keys as $k) {
            $m = self::measures()[$k];
            if (is_array($m[2])) {
                $n = $raw[$m[2][1]] ?? null;
                $d = $raw[$m[2][2]] ?? null;
                if ($n === null || $d === null) {
                    $out[$k] = null;
                } elseif ((float) $d == 0) {
                    $out[$k] = 0;
                } else {
                    $v = $n / $d;
                    $out[$k] = $m[3] === 'pct' ? round($v * 100, 1) : ($m[3] === 'avg' ? round($v, 1) : round($v));
                }
            } else {
                $out[$k] = array_key_exists($k, $raw) ? ($raw[$k] === null ? null : ($m[3] === 'money' ? round((float) $raw[$k]) : (int) $raw[$k])) : null;
            }
        }

        return $out;
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    private function remember(User $user, array $filters, string $what, array $opt, \Closure $fn)
    {
        $key = 'dash_' . $user->id . '_' . md5(json_encode([$filters, $what, $opt]));

        return Cache::remember($key, 60, $fn);
    }

    /** @return array{0:Carbon,1:Carbon} */
    private function range(array $filters): array
    {
        return [Carbon::parse($filters['from'])->startOfDay(), Carbon::parse($filters['to'])->endOfDay()];
    }

    /** The same number of days immediately before the range. */
    private function previous(Carbon $from, Carbon $to): array
    {
        $days = $this->days($from, $to);

        return [$from->copy()->subDays($days)->startOfDay(), $from->copy()->subDay()->endOfDay()];
    }

    private function days(Carbon $from, Carbon $to): int
    {
        return (int) round($from->diffInSeconds($to) / 86400);
    }

    /** Ids of dispositions whose name contains any of the words, as a SQL list ("0" when none). */
    private static function dispList(array $words): string
    {
        static $cache = [];
        $k = implode('|', $words);
        if (! isset($cache[$k])) {
            $q = DB::table('dispositions');
            foreach ($words as $w) {
                $q->orWhere('name', 'like', "%$w%");
            }
            $ids = $q->pluck('id')->all();
            $cache[$k] = $ids === [] ? '0' : implode(',', array_map('intval', $ids));
        }

        return $cache[$k];
    }

    /**
     * Every stage at or beyond the slug, as a SQL list, so the funnel stays
     * cumulative. "0" when the stage is missing: IN (0) matches nothing.
     */
    private static function stageList(string $slug): string
    {
        static $cache = [];

        if (! isset($cache[$slug])) {
            $order = PipelineStage::where('slug', $slug)->value('sort_order');
            $ids   = $order === null ? [] : PipelineStage::where('sort_order', '>=', $order)->where('is_lost', false)->pluck('id')->all();
            $cache[$slug] = $ids === [] ? '0' : implode(',', array_map('intval', $ids));
        }

        return $cache[$slug];
    }
}
