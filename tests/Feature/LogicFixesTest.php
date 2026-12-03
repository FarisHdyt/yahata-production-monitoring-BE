<?php

namespace Tests\Feature;

use App\Models\Machine;
use App\Models\MasterProduction;
use App\Models\User;
use App\Support\Shift;
use Database\Seeders\DowntimeCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LogicFixesTest extends TestCase
{
    use RefreshDatabase;

    private function login(): void
    {
        Sanctum::actingAs(User::factory()->create());
    }

    public function test_future_downtime_is_rejected(): void
    {
        $this->login();
        $this->seed(DowntimeCategorySeeder::class);
        $machine = Machine::create(['name' => 'TEST-01']);
        $category = \App\Models\DowntimeCategory::where('is_downtime', true)->first();

        $this->postJson('/api/downtime-events', [
            'machine' => $machine->name,
            'categoryCode' => $category->code,
            'startAt' => now()->addHours(3)->toIso8601String(),
        ])->assertStatus(422)->assertJsonValidationErrors('startAt');
    }

    public function test_production_target_uses_record_rpm_not_master_rpm(): void
    {
        $this->login();
        $machine = Machine::create(['name' => 'TEST-02']);
        MasterProduction::create([
            'machine_id' => $machine->id,
            'part_number' => 'MASTER-PART',
            'rpm' => 100,
            'pcs_per_revolution' => 1,
        ]);

        $res = $this->postJson('/api/production-records', [
            'date' => now()->subDay()->toDateString(),
            'shift' => 1,
            'machine' => $machine->name,
            'partNumber' => 'OTHER-PART',
            'startTime' => '07:00',
            'endTime' => '08:00',
            'counterStart' => 1000,
            'counterEnd' => 2000,
            'rpm' => 50,
            'output' => 1000,
            'pic' => 'Budi',
        ]);

        $res->assertCreated()
            ->assertJsonPath('data.rpm', 50)
            ->assertJsonPath('data.counterStart', 1000)
            ->assertJsonPath('data.counterEnd', 2000)
            ->assertJsonPath('data.targetOutput', 50 * 60)
            ->assertJsonPath('data.productivity', round(1000 / 3000 * 100, 1));
    }

    public function test_zero_record_rpm_uses_master_rpm_in_resource(): void
    {
        $this->login();
        $machine = Machine::create(['name' => 'TEST-04']);
        MasterProduction::create([
            'machine_id' => $machine->id,
            'part_number' => 'MASTER-PART',
            'rpm' => 100,
            'pcs_per_revolution' => 1,
        ]);

        $this->postJson('/api/production-records', [
            'date' => now()->subDay()->toDateString(),
            'shift' => 1,
            'machine' => $machine->name,
            'partNumber' => 'OTHER-PART',
            'startTime' => '07:00',
            'endTime' => '08:00',
            'rpm' => 0,
            'output' => 1000,
            'pic' => 'Budi',
        ])->assertCreated()
            ->assertJsonPath('data.rpm', 100)
            ->assertJsonPath('data.targetOutput', 100 * 60)
            ->assertJsonPath('data.productivity', round(1000 / 6000 * 100, 1));

        $this->assertDatabaseHas('production_records', [
            'machine_id' => $machine->id,
            'rpm' => 0,
        ]);
    }

    public function test_future_production_date_is_rejected(): void
    {
        $this->login();
        $machine = Machine::create(['name' => 'TEST-03']);

        $this->postJson('/api/production-records', [
            'date' => now()->addDay()->toDateString(),
            'shift' => 1,
            'machine' => $machine->name,
            'partNumber' => 'P-1',
            'startTime' => '07:00',
            'endTime' => '08:00',
            'output' => 100,
            'pic' => 'Budi',
        ])->assertStatus(422)->assertJsonValidationErrors('date');
    }

    public function test_production_end_time_too_far_in_future_is_rejected_today(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $this->login();
        $machine = Machine::create(['name' => 'TEST-05']);

        $this->postJson('/api/production-records', [
            'date' => now()->toDateString(),
            'shift' => 1,
            'machine' => $machine->name,
            'partNumber' => 'P-1',
            'startTime' => '10:00',
            'endTime' => '10:06',
            'output' => 100,
            'pic' => 'Budi',
        ])->assertStatus(422)->assertJsonValidationErrors('endTime');
    }

    public function test_future_downtime_end_is_rejected(): void
    {
        $this->travelTo(now()->setTime(10, 0));
        $this->login();
        $this->seed(DowntimeCategorySeeder::class);
        $machine = Machine::create(['name' => 'TEST-06']);
        $category = \App\Models\DowntimeCategory::where('is_downtime', true)->first();

        $this->postJson('/api/downtime-events', [
            'machine' => $machine->name,
            'categoryCode' => $category->code,
            'startAt' => now()->subMinutes(30)->toIso8601String(),
            'endAt' => now()->addMinutes(6)->toIso8601String(),
        ])->assertStatus(422)->assertJsonValidationErrors('endAt');
    }

    public function test_shift_boundary_is_1500(): void
    {
        $this->assertSame(1, Shift::forDateTime(\Carbon\Carbon::parse('2026-09-01 14:30')));
        $this->assertSame(2, Shift::forDateTime(\Carbon\Carbon::parse('2026-09-01 15:00')));
    }
}