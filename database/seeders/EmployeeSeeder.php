<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class EmployeeSeeder extends Seeder
{
    public const DEFAULT_ACCOUNTS = [
        ['name' => 'Abebe Kebede',  'email' => 'staff1@aduutech.com'],
        ['name' => 'Tigist Alemu',  'email' => 'staff2@aduutech.com'],
        ['name' => 'Dawit Tadesse', 'email' => 'staff3@aduutech.com'],
        ['name' => 'Mekdes Haile',  'email' => 'staff4@aduutech.com'],
        ['name' => 'Yosef Bekele',  'email' => 'staff5@aduutech.com'],
    ];

    public function run(): void
    {
        $roleClass = 'Spatie\Permission\Models\Role';
        $hasRoles  = class_exists($roleClass);

        if ($hasRoles) {
            $roleClass::firstOrCreate(['name' => 'Storekeeper', 'guard_name' => 'web']);
        }

        foreach (self::DEFAULT_ACCOUNTS as $account) {
            $user = User::firstOrCreate(
                ['email' => $account['email']],
                [
                    'name'     => $account['name'],
                    'password' => Hash::make('Staff@2025!'),
                ]
            );

            if ($hasRoles && method_exists($user, 'assignRole') && ! $user->hasRole('Storekeeper')) {
                $user->assignRole('Storekeeper');
            }
        }
    }
}
