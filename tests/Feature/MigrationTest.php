<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Drives the migrations by hand (no RefreshDatabase) so the state BEFORE the
 * role migration can be arranged.
 */
class MigrationTest extends TestCase
{
    private const ROLE_MIGRATION = 'database/migrations/2026_12_14_000001_add_role_and_is_active_to_users_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        Artisan::call('migrate:fresh');
    }

    /** Roll everything from the role migration onwards back, leaving users as they were on 2026-12-07. */
    protected function tearDown(): void
    {
        // These tests commit real rows and schema changes. On a persistent
        // database (MySQL/MariaDB) that would leak into the tests that follow.
        Artisan::call('migrate:fresh');

        parent::tearDown();
    }

    private function rollBackToBeforeRoles(): void
    {
        $steps = count(glob(database_path('migrations/2026_12_14_*.php')));
        $this->assertSame(0, Artisan::call('migrate:rollback', ['--step' => $steps]), Artisan::output());
        $this->assertFalse(Schema::hasColumn('users', 'role'));
    }

    private function insertUser(string $email): int
    {
        return DB::table('users')->insertGetId([
            'name' => $email, 'email' => $email, 'password' => 'x',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_all_migrations_run_from_zero_and_produce_the_expected_schema(): void
    {
        foreach (['users', 'products', 'batches', 'customers', 'stock_movements', 'stock_count_sessions',
            'stock_count_items', 'imports', 'failed_import_rows', 'notifications', 'sessions', 'cache'] as $table) {
            $this->assertTrue(Schema::hasTable($table), "missing table {$table}");
        }

        $this->assertTrue(Schema::hasColumns('users', ['role', 'is_active']));
        $this->assertTrue(Schema::hasColumns('stock_count_items', ['product_id', 'batch_id']));
        $this->assertTrue(Schema::hasColumn('stock_count_sessions', 'active_slot'));
        $this->assertTrue(Schema::hasColumns('stock_movements', ['unit_price', 'total_price', 'batch_id', 'customer_id']));
        $this->assertTrue(Schema::hasIndex('batches', 'batches_product_id_lot_number_unique'));
        $this->assertTrue(Schema::hasIndex('stock_count_sessions', 'stock_count_sessions_active_slot_unique'));

        // Nothing left pending.
        Artisan::call('migrate:status');
        $this->assertStringNotContainsString('Pending', Artisan::output());
    }

    public function test_new_users_default_to_active_storekeeper(): void
    {
        $id = $this->insertUser('new@example.com');
        $row = DB::table('users')->find($id);

        $this->assertSame('storekeeper', $row->role);
        $this->assertEquals(1, $row->is_active);
    }

    public function test_role_migration_promotes_the_admin_account_case_insensitively_and_nobody_else(): void
    {
        $this->rollBackToBeforeRoles();
        $adminId = $this->insertUser('Admin@AduuTech.com');
        $otherId = $this->insertUser('zz-other@example.com');

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());

        $this->assertSame('admin', DB::table('users')->where('id', $adminId)->value('role'));
        $this->assertSame('storekeeper', DB::table('users')->where('id', $otherId)->value('role'));
        $this->assertSame(1, DB::table('users')->where('role', 'admin')->count());
    }

    public function test_role_migration_falls_back_to_the_lowest_id_user_when_there_is_no_admin_account(): void
    {
        $this->rollBackToBeforeRoles();
        DB::table('users')->where('email', 'admin@aduutech.com')->delete();
        $lowest = $this->insertUser('first@example.com');
        $this->insertUser('later@example.com');

        Artisan::call('migrate', ['--force' => true]);

        $this->assertSame([$lowest], DB::table('users')->where('role', 'admin')->pluck('id')->all());
        $this->assertEquals(1, DB::table('users')->where('id', $lowest)->value('is_active'));
    }

    public function test_role_migration_on_an_empty_users_table_does_not_fail(): void
    {
        $this->rollBackToBeforeRoles();
        DB::table('users')->delete();

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->assertSame(0, DB::table('users')->count());
    }

    public function test_stock_count_migration_backfills_product_and_keeps_one_session_open(): void
    {
        $this->rollBackToBeforeRoles();

        $productId = DB::table('products')->insertGetId([
            'product_name' => 'P', 'brand' => '', 'model' => '', 'price' => 10, 'quantity' => 5, 'type' => '',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $batchId = DB::table('batches')->insertGetId([
            'product_id' => $productId, 'lot_number' => 'L1', 'quantity' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $old = DB::table('stock_count_sessions')->insertGetId(['name' => 'old', 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);
        $new = DB::table('stock_count_sessions')->insertGetId(['name' => 'new', 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);
        $itemId = DB::table('stock_count_items')->insertGetId([
            'session_id' => $new, 'batch_id' => $batchId, 'system_quantity' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // A legacy sale with no stored price.
        $saleId = DB::table('stock_movements')->insertGetId([
            'product_id' => $productId, 'type' => 'removal', 'quantity_before' => 8, 'quantity_after' => 5,
            'quantity_change' => -3, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());

        $this->assertEquals($productId, DB::table('stock_count_items')->where('id', $itemId)->value('product_id'));
        $this->assertSame('cancelled', DB::table('stock_count_sessions')->where('id', $old)->value('status'));
        $this->assertSame('in_progress', DB::table('stock_count_sessions')->where('id', $new)->value('status'));
        $this->assertEquals(1, DB::table('stock_count_sessions')->where('id', $new)->value('active_slot'));
        $this->assertNull(DB::table('stock_count_sessions')->where('id', $old)->value('active_slot'));

        $sale = DB::table('stock_movements')->find($saleId);
        $this->assertEquals(10, $sale->unit_price);
        $this->assertEquals(30, $sale->total_price);
    }

    public function test_a_brand_new_install_does_not_promote_a_seeded_staff_account(): void
    {
        // migrate:fresh in setUp() ran every migration on an empty database.
        $this->assertSame(0, DB::table('users')->where('role', 'admin')->count());

        $this->seed();

        $this->assertSame(
            ['admin@aduutech.com'],
            DB::table('users')->where('role', 'admin')->pluck('email')->all()
        );
    }
}
