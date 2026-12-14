<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'role')) {
                // 'admin' | 'storekeeper' | 'viewer' (see App\Enums\UserRole)
                $table->string('role', 32)->default('storekeeper')->index();
            }

            if (! Schema::hasColumn('users', 'is_active')) {
                $table->boolean('is_active')->default(true);
            }
        });

        DB::table('users')
            ->whereRaw('LOWER(email) = ?', ['admin@aduutech.com'])
            ->update(['role' => 'admin']);

        // Never leave the system without an administrator: if the well-known
        // admin account does not exist, promote the oldest account instead.
        $hasActiveAdmin = DB::table('users')
            ->where('role', 'admin')
            ->where('is_active', true)
            ->exists();

        if (! $hasActiveAdmin) {
            // The five staff accounts created by the 2026_12_07 migration are
            // skipped, so a brand-new install does not hand admin rights to
            // staff1: there the seeder creates and promotes the admin account.
            $firstUserId = DB::table('users')
                ->whereRaw("LOWER(email) NOT LIKE 'staff_@aduutech.com'")
                ->min('id');

            if ($firstUserId !== null) {
                DB::table('users')
                    ->where('id', $firstUserId)
                    ->update(['role' => 'admin', 'is_active' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'role')) {
                $table->dropIndex(['role']);
                $table->dropColumn('role');
            }
        });

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'is_active')) {
                $table->dropColumn('is_active');
            }
        });
    }
};
