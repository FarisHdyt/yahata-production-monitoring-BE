<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Admin pertama. NIK sengaja null (diisi saat integrasi super app).
 * firstOrCreate: akun yang sudah ada TIDAK ditimpa (password tidak ikut ter-reset).
 * Password plain karena model User punya cast 'hashed' (jangan Hash::make -> double hash).
 *
 * Di production password WAJIB diisi lewat SEED_ADMIN_PASSWORD (tidak ada password bawaan).
 */
class AdminUserSeeder extends Seeder
{
    public function run(): void
    {
        $password = config('yahata.admin_password');

        if (! $password) {
            if (app()->isProduction()) {
                throw new RuntimeException('SEED_ADMIN_PASSWORD wajib diisi di .env saat seeding di production.');
            }

            $password = 'Admin12345'; // hanya untuk development
        }

        User::firstOrCreate(
            ['username' => 'admin'],
            [
                'nik' => null,
                'name' => 'Administrator',
                'role' => 'admin',
                'is_active' => true,
                'password' => $password,
            ]
        );
    }
}