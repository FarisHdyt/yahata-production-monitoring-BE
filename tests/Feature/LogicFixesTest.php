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

    /**
     * Shift 2 dijadwalkan mulai 14:00, tetapi jam 14:00-14:59 tumpang tindih dengan Shift 1
     * (serah terima) dan MILIK SHIFT 1. Shift 2 baru berlaku sejak 15:00.
     */
    public function test_shift_boundary_overlap_hour_belongs_to_shift1(): void
    {
        $at = fn (string $time) => Shift::forDateTime(\Carbon\Carbon::parse("2026-09-01 {$time}"));

        $this->assertNull($at('05:59'));
        $this->assertSame(1, $at('06:00'));
        $this->assertSame(1, $at('13:59'));
        $this->assertSame(1, $at('14:00'));
        $this->assertSame(1, $at('14:59'));
        $this->assertSame(2, $at('15:00'));
        $this->assertSame(2, $at('22:59'));
        $this->assertNull($at('23:00'));
    }

    public function test_production_window_trims_overlap_owned_by_shift1(): void
    {
        $this->assertSame(['start' => '06:00', 'end' => '15:00'], Shift::productionWindow(1));
        $this->assertSame(['start' => '15:00', 'end' => '23:00'], Shift::productionWindow(2));
        $this->assertNull(Shift::productionWindow(3));
    }

    private function productionPayload(string $machine, int $shift, string $start, string $end): array
    {
        return [
            'date' => now()->subDay()->toDateString(),
            'shift' => $shift,
            'machine' => $machine,
            'partNumber' => 'PART-X',
            'startTime' => $start,
            'endTime' => $end,
            'rpm' => 50,
            'output' => 1000,
            'pic' => 'Budi',
        ];
    }

    public function test_shift2_production_cannot_start_in_handover_hour(): void
    {
        $this->login();
        $machine = Machine::create(['name' => 'TEST-07']);

        $this->postJson('/api/production-records', $this->productionPayload($machine->name, 2, '14:00', '15:00'))
            ->assertStatus(422)->assertJsonValidationErrors('startTime');

        $this->postJson('/api/production-records', $this->productionPayload($machine->name, 2, '14:30', '16:00'))
            ->assertStatus(422)->assertJsonValidationErrors('startTime');

        $this->postJson('/api/production-records', $this->productionPayload($machine->name, 2, '15:00', '16:00'))
            ->assertCreated();
    }

    public function test_shift1_production_may_cover_handover_hour_and_blocks_shift2_overlap(): void
    {
        $this->login();
        $machine = Machine::create(['name' => 'TEST-08']);

        $this->postJson('/api/production-records', $this->productionPayload($machine->name, 1, '14:00', '15:00'))
            ->assertCreated();

        // Shift 1 tidak boleh lewat 15:00.
        $this->postJson('/api/production-records', $this->productionPayload($machine->name, 1, '14:30', '15:30'))
            ->assertStatus(422)->assertJsonValidationErrors('startTime');

        // Shift 2 yang mulai tepat 15:00 tidak bertabrakan dengan catatan Shift 1 sampai 15:00.
        $this->postJson('/api/production-records', $this->productionPayload($machine->name, 2, '15:00', '16:00'))
            ->assertCreated();
    }

    public function test_downtime_started_in_handover_hour_is_counted_as_shift1(): void
    {
        $this->login();
        $this->seed(DowntimeCategorySeeder::class);
        $machine = Machine::create(['name' => 'TEST-09']);
        $category = \App\Models\DowntimeCategory::where('is_downtime', true)->first();
        $day = now()->subDay()->toDateString();

        $this->postJson('/api/downtime-events', [
            'machine' => $machine->name,
            'categoryCode' => $category->code,
            'startAt' => "{$day} 14:30:00",
            'endAt' => "{$day} 14:50:00",
        ])->assertCreated()->assertJsonPath('data.shift', 'Shift 1');
    }
}