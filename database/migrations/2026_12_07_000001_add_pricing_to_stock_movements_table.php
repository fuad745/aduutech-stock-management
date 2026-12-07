<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            if (! Schema::hasColumn('stock_movements', 'unit_price')) {
                $table->decimal('unit_price', 12, 2)->nullable()->after('quantity_change');
            }
            if (! Schema::hasColumn('stock_movements', 'total_price')) {
                $table->decimal('total_price', 12, 2)->nullable()->after('unit_price');
            }
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            if (Schema::hasColumn('stock_movements', 'total_price')) {
                $table->dropColumn('total_price');
            }
            if (Schema::hasColumn('stock_movements', 'unit_price')) {
                $table->dropColumn('unit_price');
            }
        });
    }
};
