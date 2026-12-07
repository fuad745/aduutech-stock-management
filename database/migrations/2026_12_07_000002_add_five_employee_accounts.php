<?php

use Database\Seeders\EmployeeSeeder;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        (new EmployeeSeeder())->run();
    }

    public function down(): void
    {
        // Intentionally left empty so rolling back never deletes user accounts.
    }
};
