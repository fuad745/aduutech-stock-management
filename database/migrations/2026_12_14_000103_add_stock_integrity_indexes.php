<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A lot number is unique per product (soft-deleted lots included).
        if (! Schema::hasIndex('batches', 'batches_product_id_lot_number_unique')) {
            $duplicates = DB::table('batches')
                ->select('product_id', 'lot_number')
                ->groupBy('product_id', 'lot_number')
                ->havingRaw('COUNT(*) > 1')
                ->limit(20)
                ->get();

            if ($duplicates->isEmpty()) {
                Schema::table('batches', function (Blueprint $table) {
                    $table->unique(['product_id', 'lot_number'], 'batches_product_id_lot_number_unique');
                });
            } else {
                // Do not fail the deploy or guess which duplicate to keep.
                // The application still refuses new duplicates; merge these
                // by hand, then add the index.
                $list = $duplicates
                    ->map(fn ($d) => "product #{$d->product_id} lot \"{$d->lot_number}\"")
                    ->implode(', ');

                Log::warning("batches(product_id, lot_number) unique index NOT created — duplicate lots exist: {$list}");
                echo "\n  WARNING: unique index on batches(product_id, lot_number) skipped; duplicate lots exist: {$list}\n";
            }
        }

        Schema::table('stock_movements', function (Blueprint $table) {
            if (! Schema::hasIndex('stock_movements', 'stock_movements_created_at_index')) {
                $table->index('created_at', 'stock_movements_created_at_index');
            }

            if (! Schema::hasIndex('stock_movements', 'stock_movements_type_created_at_index')) {
                $table->index(['type', 'created_at'], 'stock_movements_type_created_at_index');
            }
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            if (Schema::hasIndex('stock_movements', 'stock_movements_type_created_at_index')) {
                $table->dropIndex('stock_movements_type_created_at_index');
            }

            if (Schema::hasIndex('stock_movements', 'stock_movements_created_at_index')) {
                $table->dropIndex('stock_movements_created_at_index');
            }
        });

        if (Schema::hasIndex('batches', 'batches_product_id_lot_number_unique')) {
            Schema::table('batches', function (Blueprint $table) {
                $table->dropUnique('batches_product_id_lot_number_unique');
            });
        }
    }
};
