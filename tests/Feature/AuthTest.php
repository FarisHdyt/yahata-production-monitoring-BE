<?php

namespace Tests\Feature;

use App\Models\DowntimeCategory;
use App\Models\DowntimeEvent;
use App\Models\Machine;
use App\Models\MasterProduction;
use App\Models\ProductionRecord;
use App\Models\ShiftAssignment;
use App\Models\User;
use App\SsoTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\AccountAuditLog;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_success_returns_token_and_user(): void
    {
        User::factory()->admin()->create(['username' => 'budi', 'name' => 'Budi']);

        $res = $this->postJson('/api/auth/login', ['username' => 'BUDI', 'password' => 'Password123']);

        $res->assertOk()
            ->assertJsonPath('data.tokenType', 'Bearer')
            ->assertJsonPath('data.user.username', 'budi')
            ->assertJsonPath('data.user.nik', null)
            ->assertJsonPath('data.user.permissions.canManageUsers', true)
            ->assertJsonStructure(['data' => ['token', 'expiresAt', 'user' => ['id', 'nik', 'role', 'isActive']]]);

        $this->assertNotNull(User::first()->last_login_at);
    }

    public function test_wrong_password_returns_422_not_401(): void
    {
        User::factory()->create(['username' => 'budi']);

        $this->postJson('/api/auth/login', ['username' => 'budi', 'password' => 'salah'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('username');
    }

    public function test_inactive_user_cannot_login(): void
    {
        User::factory()->inactive()->create(['username' => 'budi']);

        $this->postJson('/api/auth/login', ['username' => 'budi', 'password' => 'Password123'])
            ->assertStatus(403);
    }

    public function test_login_is_rate_limited_after_five_failures(): void
    {
        User::factory()->create(['username' => 'budi']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['username' => 'budi', 'password' => 'salah'])->assertStatus(422);
        }

        $this->postJson('/api/auth/login', ['username' => 'budi', 'password' => 'Password123'])
            ->assertStatus(429);
    }

    public function test_protected_endpoints_require_token(): void
    {
        $this->getJson('/api/meta')->assertStatus(401);
        $this->getJson('/api/dashboard')->assertStatus(401);
        $this->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_me_returns_current_authenticated_user(): void
    {
        $user = User::factory()->create(['username' => 'budi', 'name' => 'Budi']);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('data.username', 'budi')
            ->assertJsonPath('data.name', 'Budi')
            ->assertJsonPath('data.role', 'operator');
    }

    public function test_token_works_and_logout_revokes_it(): void
    {
        User::factory()->admin()->create(['username' => 'budi']);

        $token = $this->postJson('/api/auth/login', ['username' => 'budi', 'password' => 'Password123'])
            ->json('data.token');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me')->assertOk()->assertJsonPath('data.username', 'budi');

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/auth/logout')->assertNoContent();

        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/auth/me')->assertStatus(401);
    }

    public function test_operator_cannot_manage_users_or_delete_data(): void
    {
        $machine = Machine::create(['name' => 'BP-450']);
        $record = ProductionRecord::create([
            'date' => '2026-11-24', 'shift' => 1, 'machine_id' => $machine->id, 'part_number' => 'PN-1',
            'start_time' => '07:00:00', 'end_time' => '08:00:00', 'output' => 100, 'pic' => 'Budi',
        ]);
        $assignment = ShiftAssignment::create([
            'date' => '2026-11-24', 'shift' => 1, 'machine_id' => $machine->id, 'pic' => 'Budi',
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/users')->assertStatus(403);
        $this->deleteJson("/api/production-records/{$record->id}")->assertStatus(403);
        $this->deleteJson("/api/shift-assignments/{$assignment->id}")->assertStatus(403);
        $this->postJson('/api/shift-assignments/bulk', [
            'date' => '2026-11-24',
            'shift' => 1,
            'assignments' => [['machine' => 'BP-450', 'pic' => '', 'notes' => '']],
        ])->assertStatus(403);
        $this->putJson('/api/master-productions/BP-450', ['partNumber' => 'X'])->assertStatus(403);
        $this->getJson('/api/meta')->assertOk();
        $this->assertDatabaseHas('production_records', ['id' => $record->id]);
        $this->assertDatabaseHas('shift_assignments', ['id' => $assignment->id]);

        Sanctum::actingAs(User::factory()->admin()->create());
        $this->deleteJson("/api/production-records/{$record->id}")->assertNoContent();
        $this->postJson('/api/shift-assignments/bulk', [
            'date' => '2026-11-24',
            'shift' => 1,
            'assignments' => [['machine' => 'BP-450', 'pic' => '', 'notes' => '']],
        ])->assertOk();
        $this->assertDatabaseMissing('shift_assignments', ['id' => $assignment->id]);
    }

    public function test_only_admin_can_reset_operational_data(): void
    {
        $machine = Machine::create(['name' => 'BP-450']);
        $category = DowntimeCategory::create([
            'code' => 99,
            'name' => 'Test Downtime',
            'is_downtime' => true,
        ]);
        $production = ProductionRecord::create([
            'date' => '2026-11-24', 'shift' => 1, 'machine_id' => $machine->id, 'part_number' => 'PN-1',
            'start_time' => '07:00:00', 'end_time' => '08:00:00', 'output' => 100, 'pic' => 'Budi',
        ]);
        $downtime = DowntimeEvent::create([
            'machine_id' => $machine->id,
            'category_code' => $category->code,
            'start_at' => '2026-11-24 09:00:00',
        ]);
        $assignment = ShiftAssignment::create([
            'date' => '2026-11-24', 'shift' => 1, 'machine_id' => $machine->id, 'pic' => 'Budi',
        ]);
        $master = MasterProduction::create([
            'machine_id' => $machine->id,
            'part_number' => 'PN-1',
        ]);

        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/admin/reset-operational-data')->assertStatus(403);
        $this->assertDatabaseHas('production_records', ['id' => $production->id]);
        $this->assertDatabaseHas('downtime_events', ['id' => $downtime->id]);
        $this->assertDatabaseHas('shift_assignments', ['id' => $assignment->id]);
        $this->assertDatabaseHas('master_productions', ['id' => $master->id]);

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/admin/reset-operational-data')
            ->assertOk()
            ->assertJsonPath('data.resetMasters', true);

        $this->assertDatabaseMissing('production_records', ['id' => $production->id]);
        $this->assertDatabaseMissing('downtime_events', ['id' => $downtime->id]);
        $this->assertDatabaseMissing('shift_assignments', ['id' => $assignment->id]);
        $this->assertDatabaseMissing('master_productions', ['id' => $master->id]);
    }

    public function test_admin_creates_user_with_optional_nik_and_nik_is_locked_once_set(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $created = $this->postJson('/api/users', [
            'name' => 'Budi', 'username' => 'Budi', 'role' => 'operator', 'nik' => 'YFI-0001',
        ])->assertCreated()->assertJsonPath('data.nik', 'YFI-0001')->assertJsonPath('data.username', 'budi');

        $id = $created->json('data.id');
        $this->assertNotSame('Operator123', User::find($id)->password); // ter-hash, bukan plaintext

        $payload = ['name' => 'Budi', 'username' => 'budi', 'role' => 'operator', 'isActive' => true];

        $this->putJson("/api/users/{$id}", $payload + ['nik' => 'YFI-9999'])->assertStatus(422);

        // NIK tidak ikut terhapus bila request tidak mengirim nik
        $this->putJson("/api/users/{$id}", $payload)->assertOk()->assertJsonPath('data.nik', 'YFI-0001');
    }

    public function test_nik_must_be_unique_but_many_nulls_allowed(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        foreach (['user-a', 'user-b', 'user-c'] as $u) {
            $this->postJson('/api/users', ['name' => $u, 'username' => $u, 'role' => 'operator', 'nik' => 'NIK-' . substr($u, -1)])
                ->assertCreated();
        }

        $this->postJson('/api/users', ['name' => 'x', 'username' => 'user-x', 'role' => 'operator', 'password' => 'Operator123', 'nik' => 'N-1'])->assertCreated();
        $this->postJson('/api/users', ['name' => 'y', 'username' => 'user-y', 'role' => 'operator', 'password' => 'Operator123', 'nik' => 'n-1'])
            ->assertStatus(422)->assertJsonValidationErrors('nik');
    }

    public function test_admin_cannot_demote_deactivate_or_delete_self(): void
    {
        $admin = User::factory()->admin()->create(['username' => 'boss']);
        Sanctum::actingAs($admin);

        $this->putJson("/api/users/{$admin->id}", ['name' => 'B', 'username' => 'boss', 'role' => 'operator', 'isActive' => true])->assertStatus(422);
        $this->putJson("/api/users/{$admin->id}", ['name' => 'B', 'username' => 'boss', 'role' => 'admin', 'isActive' => false])->assertStatus(422);
        $this->deleteJson("/api/users/{$admin->id}")->assertStatus(422);
    }

    public function test_deactivating_a_user_revokes_their_tokens(): void
    {
        $target = User::factory()->create(['username' => 'budi']);
        $target->createToken('web');

        Sanctum::actingAs(User::factory()->admin()->create());

        $this->putJson("/api/users/{$target->id}", ['name' => 'B', 'username' => 'budi', 'role' => 'operator', 'nik' => 'BUDI-1', 'isActive' => false])->assertOk();

        $this->assertSame(0, $target->tokens()->count());
    }

    public function test_change_password(): void
    {
        $user = User::factory()->admin()->create(['username' => 'budi']);
        Sanctum::actingAs($user);

        $this->putJson('/api/auth/password', [
            'currentPassword' => 'salah', 'newPassword' => 'Baru12345', 'newPasswordConfirmation' => 'Baru12345',
        ])->assertStatus(422)->assertJsonValidationErrors('currentPassword');

        $this->putJson('/api/auth/password', [
            'currentPassword' => 'Password123', 'newPassword' => 'Baru12345', 'newPasswordConfirmation' => 'Baru12345',
        ])->assertOk();

        $this->postJson('/api/auth/login', ['username' => 'budi', 'password' => 'Baru12345'])->assertOk();
    }

    public function test_user_search_by_name_username_and_nik(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create(['name' => 'Zed Admin', 'username' => 'zed']));
        User::factory()->create(['name' => 'Siti Aminah', 'username' => 'siti', 'nik' => 'YFI-777']);

        $this->getJson('/api/users?search=yfi-777')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/users?search=AMINAH')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_operator_password_login_is_rejected_but_admin_password_login_is_allowed(): void
    {
        User::factory()->create(['username' => 'operator1', 'password' => 'Operator123']);
        User::factory()->admin()->create(['username' => 'admin1', 'password' => 'Admin12345']);

        $this->postJson('/api/auth/login', [
            'username' => 'operator1',
            'password' => 'Operator123',
        ])->assertStatus(403)
            ->assertJsonPath('message', 'Masuk melalui Superapps YFI.');

        $this->postJson('/api/auth/login', [
            'username' => 'admin1',
            'password' => 'Admin12345',
        ])->assertOk();
    }

    public function test_admin_can_create_operator_without_password_and_admin_requires_password(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/users', [
            'name' => 'Operator Tanpa Password',
            'username' => 'operator2',
            'role' => 'operator',
            'nik' => 'OP-002',
        ])->assertCreated();

        $this->postJson('/api/users', [
            'name' => 'Admin Baru',
            'username' => 'admin2',
            'role' => 'admin',
        ])->assertStatus(422)
            ->assertJsonValidationErrors('password');
    }

    public function test_sso_operator_and_admin_remain_allowed_but_inactive_operator_is_rejected(): void
    {
        config()->set('services.sso.secret', str_repeat('sso-secret-', 4));

        $operator = User::factory()->create([
            'username' => 'operator-sso',
            'nik' => '12345',
            'role' => 'operator',
            'is_active' => true,
        ]);
        $admin = User::factory()->admin()->create([
            'username' => 'admin-sso',
            'nik' => 'ABCDE',
            'is_active' => true,
        ]);

        $this->postJson('/api/auth/sso', ['tiket' => SsoTicket::make('12345')])
            ->assertOk()
            ->assertJsonPath('data.user.username', 'operator-sso');

        $this->postJson('/api/auth/sso', ['tiket' => SsoTicket::make('ABCDE')])
            ->assertOk()
            ->assertJsonPath('data.user.username', 'admin-sso');

        $operator->update(['is_active' => false]);
        $this->postJson('/api/auth/sso', ['tiket' => SsoTicket::make('12345')])
            ->assertStatus(422);
    }

    public function test_account_audit_records_deactivation_role_change_activation_and_name_update(): void
    {
        $admin = User::factory()->admin()->create(['username' => 'audit-admin']);
        $target = User::factory()->create([
            'name' => 'Nama Lama',
            'username' => 'audit-target',
            'nik' => 'AUDIT-1',
            'role' => 'operator',
            'is_active' => true,
        ]);
        Sanctum::actingAs($admin);

        $this->putJson("/api/users/{$target->id}", [
            'name' => 'Nama Lama',
            'username' => 'audit-target',
            'email' => $target->email,
            'nik' => 'AUDIT-1',
            'role' => 'admin',
            'isActive' => false,
        ])->assertOk();

        $log = AccountAuditLog::where('target_id', $target->id)->latest('id')->first();
        $this->assertSame('deactivated', $log->action);
        $this->assertSame([
            'role' => ['from' => 'operator', 'to' => 'admin'],
            'is_active' => ['from' => true, 'to' => false],
        ], $log->details);
        $this->assertSame(0, $target->fresh()->tokens()->count());

        $this->putJson("/api/users/{$target->id}", [
            'name' => 'Nama Lama',
            'username' => 'audit-target',
            'nik' => 'AUDIT-1',
            'role' => 'admin',
            'isActive' => true,
        ])->assertOk();
        $this->assertSame('activated', AccountAuditLog::where('target_id', $target->id)->latest('id')->first()->action);

        $this->putJson("/api/users/{$target->id}", [
            'name' => 'Nama Lama',
            'username' => 'audit-target',
            'nik' => 'AUDIT-1',
            'role' => 'operator',
            'isActive' => true,
        ])->assertOk();
        $roleLog = AccountAuditLog::where('target_id', $target->id)->latest('id')->first();
        $this->assertSame('role_changed', $roleLog->action);
        $this->assertSame(['from' => 'admin', 'to' => 'operator'], $roleLog->details['role']);

        $this->putJson("/api/users/{$target->id}", [
            'name' => 'Nama Baru',
            'username' => 'audit-target',
            'nik' => 'AUDIT-1',
            'role' => 'operator',
            'isActive' => true,
        ])->assertOk();
        $nameLog = AccountAuditLog::where('target_id', $target->id)->latest('id')->first();
        $this->assertSame('updated', $nameLog->action);
        $this->assertSame(['from' => 'Nama Lama', 'to' => 'Nama Baru'], $nameLog->details['name']);
    }

    public function test_audit_failure_rolls_back_update_and_preserves_tokens(): void
    {
        $admin = User::factory()->admin()->create(['username' => 'audit-admin-fail']);
        $target = User::factory()->create([
            'name' => 'Sebelum',
            'username' => 'audit-fail',
            'nik' => 'FAIL-1',
            'role' => 'operator',
            'is_active' => true,
        ]);
        $target->createToken('web');
        Sanctum::actingAs($admin);

        Schema::dropIfExists('account_audit_logs');

        $this->putJson("/api/users/{$target->id}", [
            'name' => 'Sesudah',
            'username' => 'audit-fail',
            'nik' => 'FAIL-1',
            'role' => 'admin',
            'isActive' => false,
        ])->assertStatus(500);

        $fresh = $target->fresh();
        $this->assertSame('Sebelum', $fresh->name);
        $this->assertSame('operator', $fresh->role);
        $this->assertTrue($fresh->is_active);
        $this->assertSame(1, $fresh->tokens()->count());
    }

    public function test_operator_requires_nik_but_admin_may_be_created_without_nik(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->postJson('/api/users', [
            'name' => 'Operator Baru',
            'username' => 'operator-new',
            'role' => 'operator',
        ])->assertStatus(422)->assertJsonValidationErrors('nik');

        $this->postJson('/api/users', [
            'name' => 'Operator Baru',
            'username' => 'operator-new',
            'role' => 'operator',
            'nik' => 'NEW-1',
        ])->assertCreated();

        $this->postJson('/api/users', [
            'name' => 'Admin Baru',
            'username' => 'admin-new',
            'role' => 'admin',
            'password' => 'Admin12345',
        ])->assertCreated();
    }

    public function test_update_requires_nik_for_operator_role(): void
    {
        Sanctum::actingAs(User::factory()->admin()->create());

        $operator = User::factory()->create([
            'name' => 'Operator',
            'username' => 'operator-update',
            'nik' => 'UPDATE-1',
            'role' => 'operator',
        ]);

        $this->putJson("/api/users/{$operator->id}", [
            'name' => 'Operator',
            'username' => 'operator-update',
            'role' => 'operator',
            'nik' => '',
            'isActive' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('nik');

        $admin = User::factory()->admin()->create([
            'name' => 'Admin Kosong NIK',
            'username' => 'admin-no-nik',
            'nik' => null,
        ]);

        $this->putJson("/api/users/{$admin->id}", [
            'name' => 'Admin Kosong NIK',
            'username' => 'admin-no-nik',
            'role' => 'operator',
            'isActive' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('nik');
    }

    public function test_legacy_operator_without_nik_can_be_deactivated_but_not_kept_active(): void
    {
        $admin = User::factory()->admin()->create();
        Sanctum::actingAs($admin);

        $legacy = User::factory()->create([
            'name' => 'Operator Lama',
            'username' => 'operator-lama',
            'nik' => null,
            'role' => 'operator',
            'is_active' => true,
        ]);
        $legacy->createToken('web');

        // Tetap aktif tanpa NIK: ditolak (akun tidak akan pernah bisa masuk).
        $this->putJson("/api/users/{$legacy->id}", [
            'name' => 'Operator Lama',
            'username' => 'operator-lama',
            'role' => 'operator',
            'nik' => null,
            'isActive' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('nik');

        // Dinonaktifkan tanpa NIK: boleh, dan semua token dicabut.
        $this->putJson("/api/users/{$legacy->id}", [
            'name' => 'Operator Lama',
            'username' => 'operator-lama',
            'role' => 'operator',
            'nik' => null,
            'isActive' => false,
        ])->assertOk()->assertJsonPath('data.isActive', false);

        $this->assertFalse($legacy->fresh()->is_active);
        $this->assertSame(0, $legacy->tokens()->count());
        $this->assertDatabaseHas('account_audit_logs', [
            'target_id' => $legacy->id,
            'action' => 'deactivated',
        ]);

        // Diaktifkan lagi hanya bila NIK diisi.
        $this->putJson("/api/users/{$legacy->id}", [
            'name' => 'Operator Lama',
            'username' => 'operator-lama',
            'role' => 'operator',
            'nik' => 'LAMA-1',
            'isActive' => true,
        ])->assertOk()->assertJsonPath('data.nik', 'LAMA-1');
    }

    public function test_emergency_admin_reset_command_reactivates_and_revokes_tokens(): void
    {
        $admin = User::factory()->admin()->create([
            'username' => 'boss',
            'is_active' => false,
        ]);
        $admin->createToken('web');

        $this->artisan('user:reset-admin', [
            'username' => 'boss',
            '--password' => 'Emergency123',
        ])->assertSuccessful();

        $this->assertTrue($admin->fresh()->is_active);
        $this->assertSame(0, $admin->tokens()->count());
        $this->assertDatabaseHas('account_audit_logs', [
            'target_id' => $admin->id,
            'action' => 'emergency_admin_reset',
        ]);
    }
}