<?php

namespace App\Console\Commands;

use App\Models\AccountAuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class ResetAdminAccount extends Command
{
    protected $signature = 'user:reset-admin
        {username : Username admin yang dipulihkan}
        {--password= : Password baru; bila kosong diminta dengan input tersembunyi}
        {--activate : Pastikan akun aktif dan cabut semua token}';

    protected $description = 'Darurat: aktifkan atau reset password akun admin';

    public function handle(): int
    {
        $username = mb_strtolower(trim((string) $this->argument('username')));
        $user = User::where('username', $username)->first();

        if (! $user) {
            $this->components->error('Akun tidak ditemukan.');
            return self::FAILURE;
        }

        if ($user->role !== 'admin') {
            $this->components->error('Akun tersebut bukan admin.');
            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?: $this->secret('Password baru admin'));

        if ($password === '') {
            $this->components->error('Password tidak boleh kosong.');
            return self::FAILURE;
        }

        $validator = Validator::make(
            ['password' => $password],
            ['password' => ['required', 'string', Password::min(8)->letters()->numbers()]]
        );

        if ($validator->fails()) {
            $this->components->error('Password baru tidak memenuhi aturan (minimal 8 karakter, huruf dan angka).');
            return self::FAILURE;
        }

        $user->forceFill([
            'password' => $password,
            'is_active' => true,
        ])->save();

        $user->tokens()->delete();

        AccountAuditLog::create([
            'actor_id' => null,
            'target_id' => $user->id,
            'action' => 'emergency_admin_reset',
            'details' => ['isActive' => true],
            'ip_address' => null,
        ]);

        $this->components->info("Admin {$username} berhasil aktif dan password berhasil direset.");
        return self::SUCCESS;
    }
}
