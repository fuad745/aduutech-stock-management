<?php

namespace Tests\Feature;

use App\Filament\Imports\BatchImporter;
use App\Models\Batch;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockMovementService;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Feeds CSV rows (as the strings a CSV reader produces) through the importer,
 * exactly as Filament's import job does.
 */
class BatchImporterTest extends TestCase
{
    use RefreshDatabase;

    private const COLUMNS = ['product_name', 'lot_number', 'expiry_date', 'supplier', 'received_date', 'landed_cost', 'storage_condition', 'quantity'];

    private User $user;
    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->storekeeper();
        $this->product = Product::factory()->create(['product_name' => 'Dialyzer F8', 'quantity' => 10]);
    }

    /** @return string|null null on success, otherwise the reason the row failed */
    private function import(array $row, string $mode = StockMovementService::BATCH_NEW_STOCK): ?string
    {
        $import = Import::create([
            'file_name' => 'lots.csv', 'file_path' => 'lots.csv', 'importer' => BatchImporter::class,
            'total_rows' => 1, 'user_id' => $this->user->id,
        ]);
        $importer = new BatchImporter($import, array_combine(self::COLUMNS, self::COLUMNS), ['stock_mode' => $mode]);

        try {
            $importer($row + array_fill_keys(self::COLUMNS, ''));
        } catch (RowImportFailedException $e) {
            return $e->getMessage();
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->implode(' ');
        }

        return null;
    }

    public function test_a_valid_row_creates_the_lot_as_new_stock_with_a_movement(): void
    {
        $error = $this->import([
            'product_name' => 'Dialyzer F8', 'lot_number' => ' LOT-1 ', 'expiry_date' => '31/12/2027',
            'supplier' => 'ACME', 'received_date' => '2026-12-01', 'landed_cost' => '1,250.50', 'quantity' => '1,000',
        ]);

        $this->assertNull($error);
        $lot = Batch::sole();
        $this->assertSame(
            ['LOT-1', 1000, '2027-12-31', '2026-12-01', '1250.50', 'ACME', $this->user->id],
            [$lot->lot_number, $lot->quantity, $lot->expiry_date->toDateString(), $lot->received_date->toDateString(), $lot->landed_cost, $lot->supplier, $lot->created_by],
        );
        $this->assertSame(1010, $this->product->fresh()->quantity);

        $m = StockMovement::where('batch_id', $lot->id)->sole();
        $this->assertSame(['addition', 10, 1010, $this->user->id], [$m->type, $m->quantity_before, $m->quantity_after, $m->user_id]);
        $this->assertStringContainsString('lots.csv', $m->note);
        $this->assertStockInvariant($this->product);
    }

    public function test_already_counted_mode_does_not_change_the_total_and_is_limited_to_unbatched_stock(): void
    {
        $this->assertNull($this->import(['product_name' => 'Dialyzer F8', 'lot_number' => 'A', 'quantity' => '6'], StockMovementService::BATCH_ALREADY_COUNTED));
        $this->assertSame([10, 4, ['A' => 6]], $this->stockState($this->product));

        $error = $this->import(['product_name' => 'Dialyzer F8', 'lot_number' => 'B', 'quantity' => '5'], StockMovementService::BATCH_ALREADY_COUNTED);
        $this->assertNotNull($error);
        $this->assertSame([10, 4, ['A' => 6]], $this->stockState($this->product));
    }

    public function test_unknown_deleted_and_ambiguous_products_fail_the_row(): void
    {
        $this->assertStringContainsString('No product named', $this->import(['product_name' => 'Nope', 'lot_number' => 'A', 'quantity' => '5']));

        Product::factory()->create(['product_name' => 'Gone'])->delete();
        $this->assertStringContainsString('deleted', $this->import(['product_name' => 'Gone', 'lot_number' => 'A', 'quantity' => '5']));

        Product::factory()->count(2)->create(['product_name' => 'Twin']);
        $this->assertStringContainsString('2 products are named', $this->import(['product_name' => 'Twin', 'lot_number' => 'A', 'quantity' => '5']));

        $this->assertSame(0, Batch::count());
        $this->assertSame(1, StockMovement::count()); // only the fixture's 'initial' row
    }

    public function test_an_existing_lot_is_never_overwritten_or_topped_up(): void
    {
        $this->assertNull($this->import(['product_name' => 'Dialyzer F8', 'lot_number' => 'A', 'quantity' => '5', 'supplier' => 'First']));

        $error = $this->import(['product_name' => 'Dialyzer F8', 'lot_number' => 'A', 'quantity' => '500', 'supplier' => 'Second']);

        $this->assertStringContainsString('already exists', $error);
        $this->assertSame([5, 'First'], [Batch::sole()->quantity, Batch::sole()->supplier]);
        $this->assertSame(15, $this->product->fresh()->quantity);
    }

    public function test_bad_values_fail_the_row_without_creating_anything(): void
    {
        $bad = [
            'negative quantity'  => ['quantity' => '-5'],
            'decimal quantity'   => ['quantity' => '1.5'],
            'text quantity'      => ['quantity' => 'ten'],
            'empty quantity'     => ['quantity' => ''],
            'huge quantity'      => ['quantity' => '3000000000'],
            'us style date'      => ['quantity' => '1', 'expiry_date' => '12/31/2027'],
            'impossible date'    => ['quantity' => '1', 'expiry_date' => '2027-02-30'],
            'negative cost'      => ['quantity' => '1', 'landed_cost' => '-1'],
            'empty lot'          => ['quantity' => '1', 'lot_number' => ' '],
        ];

        foreach ($bad as $label => $row) {
            $this->assertNotNull($this->import($row + ['product_name' => 'Dialyzer F8', 'lot_number' => 'A']), "{$label} was accepted");
        }

        $this->assertSame(0, Batch::withTrashed()->count());
        $this->assertSame(10, $this->product->fresh()->quantity);
    }

    public function test_import_runs_inside_the_request_because_there_is_no_queue_worker(): void
    {
        $import = Import::create(['file_name' => 'x', 'file_path' => 'x', 'importer' => BatchImporter::class, 'total_rows' => 0, 'user_id' => $this->user->id]);

        $this->assertSame('sync', (new BatchImporter($import, [], []))->getJobConnection());
    }
}
