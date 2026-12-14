<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock counts:
 *  - every count line belongs to a product; a line with no batch is the
 *    product's "unbatched" stock (so products without lots can be counted);
 *  - sessions can be 'cancelled';
 *  - at most one session can be in progress (enforced by a unique slot).
 */
return new class extends Migration
{
    /**
     * SQLite rebuilds a table to change a column and must switch foreign keys
     * off while doing so, which it cannot do inside a transaction.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        // --- stock_count_items -------------------------------------------
        if (! Schema::hasColumn('stock_count_items', 'product_id')) {
            Schema::table('stock_count_items', function (Blueprint $table) {
                $table->foreignId('product_id')
                    ->nullable()
                    ->after('session_id')
                    ->constrained('products')
                    ->cascadeOnDelete();
            });
        }

        // Backfill from the batch (portable: no UPDATE ... JOIN).
        DB::table('stock_count_items')
            ->whereNull('product_id')
            ->whereNotNull('batch_id')
            ->update([
                'product_id' => DB::raw('(select b.product_id from batches b where b.id = stock_count_items.batch_id)'),
            ]);

        Schema::table('stock_count_items', function (Blueprint $table) {
            $table->unsignedBigInteger('batch_id')->nullable()->change();
        });

        // --- stock_count_sessions ----------------------------------------
        // The status was ENUM(draft, in_progress, completed); a plain string
        // lets us add 'cancelled' identically on MySQL and SQLite.
        Schema::table('stock_count_sessions', function (Blueprint $table) {
            $table->string('status', 20)->default('draft')->change();
        });

        if (! Schema::hasColumn('stock_count_sessions', 'active_slot')) {
            Schema::table('stock_count_sessions', function (Blueprint $table) {
                // 1 while in progress, NULL otherwise. UNIQUE allows many
                // NULLs but only one 1, so two sessions can never be open.
                $table->unsignedTinyInteger('active_slot')->nullable()->after('status');
            });
        }

        // Keep the newest in-progress session open; cancel older ones (a
        // cancelled count has no stock effect).
        $keep = DB::table('stock_count_sessions')->where('status', 'in_progress')->max('id');

        if ($keep) {
            DB::table('stock_count_sessions')
                ->where('status', 'in_progress')
                ->where('id', '!=', $keep)
                ->update(['status' => 'cancelled', 'active_slot' => null]);

            DB::table('stock_count_sessions')->where('id', $keep)->update(['active_slot' => 1]);
        }

        if (! Schema::hasIndex('stock_count_sessions', 'stock_count_sessions_active_slot_unique')) {
            Schema::table('stock_count_sessions', function (Blueprint $table) {
                $table->unique('active_slot', 'stock_count_sessions_active_slot_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('stock_count_sessions', 'stock_count_sessions_active_slot_unique')) {
            Schema::table('stock_count_sessions', function (Blueprint $table) {
                $table->dropUnique('stock_count_sessions_active_slot_unique');
            });
        }

        if (Schema::hasColumn('stock_count_sessions', 'active_slot')) {
            Schema::table('stock_count_sessions', function (Blueprint $table) {
                $table->dropColumn('active_slot');
            });
        }

        // The status column stays a string and batch_id stays nullable:
        // narrowing them again would fail on rows written since ('cancelled'
        // sessions, unbatched count lines).

        if (Schema::hasColumn('stock_count_items', 'product_id')) {
            Schema::table('stock_count_items', function (Blueprint $table) {
                $table->dropConstrainedForeignId('product_id');
            });
        }
    }
};
