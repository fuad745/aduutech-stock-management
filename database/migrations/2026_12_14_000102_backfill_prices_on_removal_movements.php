<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sales recorded before prices were stored on the movement had NULL
 * unit_price / total_price and were valued at the product's CURRENT price, so
 * historic revenue moved whenever a price was edited. Freeze them at the
 * price in effect now.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A total without a unit price: derive the unit price from it.
        DB::table('stock_movements')
            ->where('type', 'removal')
            ->whereNull('unit_price')
            ->whereNotNull('total_price')
            ->where('quantity_change', '!=', 0)
            ->update([
                'unit_price' => DB::raw('ROUND(total_price / ABS(quantity_change), 2)'),
            ]);

        // No unit price: take the product's current price (deleted products included).
        DB::table('stock_movements')
            ->where('type', 'removal')
            ->whereNull('unit_price')
            ->update([
                'unit_price' => DB::raw('(select p.price from products p where p.id = stock_movements.product_id)'),
            ]);

        DB::table('stock_movements')
            ->where('type', 'removal')
            ->whereNull('total_price')
            ->whereNotNull('unit_price')
            ->update([
                'total_price' => DB::raw('ROUND(unit_price * ABS(quantity_change), 2)'),
            ]);
    }

    public function down(): void
    {
        // Not reversible: backfilled rows cannot be told apart from rows that
        // were recorded with a price. Leaving the values in place is harmless.
    }
};
