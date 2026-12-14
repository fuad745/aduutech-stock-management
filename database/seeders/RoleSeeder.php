<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;

/**
 * Roles live in the `users.role` column (see App\Enums\UserRole) — there are
 * no role/permission tables. This seeder only guarantees that an active
 * administrator exists; it never demotes anyone and never touches passwords.
 */
class RoleSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasColumn('users', 'role')) {
            $this->command?->warn('users.role column is missing — run `php artisan migrate` first.');

            return;
        }

        User::query()
            ->whereRaw('LOWER(email) = ?', ['admin@aduutech.com'])
            ->get()
            ->each(fn (User $user) => $user->forceFill(['role' => UserRole::Admin->value])->save());

        $hasActiveAdmin = User::query()
            ->where('role', UserRole::Admin->value)
            ->where('is_active', true)
            ->exists();

        if (! $hasActiveAdmin) {
            User::query()->orderBy('id')->first()
                ?->forceFill(['role' => UserRole::Admin->value, 'is_active' => true])
                ->save();
        }
    }
}
