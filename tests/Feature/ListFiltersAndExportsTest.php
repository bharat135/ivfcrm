<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Center;
use App\Models\Doctor;
use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\UsesProjectDatabase;
use Tests\TestCase;

/**
 * Date-range filter and "Download all" (with remark) on Enquiries, CSV export
 * on the telecaller report, and the filters + export on Appointments.
 */
class ListFiltersAndExportsTest extends TestCase
{
    use DatabaseTransactions, UsesProjectDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::whereHas('roles', fn ($q) => $q->where('name', 'Super Admin'))->first() ?? User::first();
    }

    private function csvBody($response): string
    {
        return $response->streamedContent();
    }

    public function test_enquiries_list_filters_by_added_on_date_range(): void
    {
        $old = Lead::create(['name' => 'Range Old Lead', 'mobile' => '9123411001', 'status' => 'new']);
        $old->forceFill(['created_at' => now()->subDays(10)])->save();
        $new = Lead::create(['name' => 'Range New Lead', 'mobile' => '9123411002', 'status' => 'new']);

        $ids = collect($this->actingAs($this->admin)
            ->getJson(route('leads.index', ['from' => now()->subDays(2)->toDateString(), 'to' => now()->toDateString(), 'length' => 1000]),
                ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($new->id));
        $this->assertFalse($ids->contains($old->id));
    }

    public function test_download_all_enquiries_includes_every_filtered_row_and_the_remark(): void
    {
        $lead  = Lead::create(['name' => 'Export Remark Lead', 'mobile' => '9123411003', 'status' => 'new', 'remark' => 'Wants IVF consult next week']);
        $other = Lead::create(['name' => 'Export Other Lead', 'mobile' => '9123411004', 'status' => 'lost']);

        $response = $this->actingAs($this->admin)
            ->get(route('leads.export', ['format' => 'csv', 'status' => 'new']))
            ->assertOk()
            ->assertHeader('content-disposition');

        $body = $this->csvBody($response);
        $this->assertStringContainsString('Remark', $body);
        $this->assertStringContainsString('Wants IVF consult next week', $body);
        $this->assertStringContainsString('Export Remark Lead', $body);
        $this->assertStringNotContainsString('Export Other Lead', $body);
    }

    public function test_telecaller_report_exports_csv(): void
    {
        $tc = User::factory()->create(['name' => 'Telecaller Export Zed', 'is_active' => true, 'center_id' => null]);
        $tc->assignRole('Telecaller');

        $body = $this->csvBody($this->actingAs($this->admin)
            ->get(route('reports.telecaller', ['export' => 'csv', 'from' => today()->toDateString(), 'to' => today()->toDateString(), 'center_id' => '']))
            ->assertOk());

        $this->assertStringContainsString('Telecaller,"Total leads"', str_replace("\r", '', $body));
        $this->assertStringContainsString('Telecaller Export Zed', $body);
    }

    public function test_appointments_filter_by_date_range_agent_status_and_export(): void
    {
        $center = Center::create(['name' => 'Filter Centre', 'code' => 'FC' . random_int(100, 999)]);
        $doctor = Doctor::create(['name' => 'Dr Filter', 'code' => 'DF' . random_int(1000, 9999), 'center_id' => $center->id, 'is_active' => true]);
        $agentA = User::factory()->create(['name' => 'Agent Alpha Booker', 'is_active' => true]);
        $agentB = User::factory()->create(['name' => 'Agent Beta Booker', 'is_active' => true]);

        $make = fn (User $by, $when, string $status = 'booked') => Appointment::create([
            'doctor_id' => $doctor->id, 'center_id' => $center->id, 'created_by' => $by->id,
            'scheduled_at' => $when, 'type' => 'consultation', 'status' => $status,
        ]);

        $soonA  = $make($agentA, now()->addDay());
        $soonB  = $make($agentB, now()->addDay());
        $laterA = $make($agentA, now()->addDays(20), 'cancelled');

        $list = fn (array $filters) => collect($this->actingAs($this->admin)
            ->getJson(route('appointments.index', $filters + ['length' => 1000]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->json('data'))->pluck('id');

        $range = $list(['from' => now()->toDateString(), 'to' => now()->addDays(2)->toDateString()]);
        $this->assertTrue($range->contains($soonA->id) && $range->contains($soonB->id));
        $this->assertFalse($range->contains($laterA->id));

        $byAgent = $list(['agent_id' => $agentA->id]);
        $this->assertTrue($byAgent->contains($soonA->id) && $byAgent->contains($laterA->id));
        $this->assertFalse($byAgent->contains($soonB->id));

        $cancelled = $list(['status' => 'cancelled', 'center_id' => $center->id]);
        $this->assertEquals([$laterA->id], $cancelled->all());

        // The agent filter is offered on the page.
        $this->actingAs($this->admin)->get(route('appointments.index'))->assertOk()
            ->assertSee('Agent Alpha Booker')->assertSee('All agents (booked by)');

        $body = $this->csvBody($this->actingAs($this->admin)
            ->get(route('appointments.export', ['format' => 'csv', 'agent_id' => $agentA->id]))
            ->assertOk());
        $this->assertStringContainsString('Booked by', $body);
        $this->assertStringContainsString('Agent Alpha Booker', $body);
        $this->assertStringNotContainsString('Agent Beta Booker', $body);
    }
}
