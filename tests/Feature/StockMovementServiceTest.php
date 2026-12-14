<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\StockMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class StockMovementServiceTest extends TestCase
{
    use RefreshDatabase;

    private StockMovementService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = app(StockMovementService::class);
    }

    /** Product with $unbatched loose units plus the given lots [lot => [qty, expiry|null]]. */
    private function productWith(int $unbatched, array $lots = [], float $price = 100): Product
    {
        $product = Product::factory()->create(['quantity' => $unbatched, 'price' => $price]);

        foreach ($lots as $lot => [$qty, $expiry]) {
            $this->service->createBatch([
                'product_id' => $product->id, 'lot_number' => $lot, 'quantity' => $qty, 'expiry_date' => $expiry,
            ]);
        }

        return $product->fresh();
    }

    private function assertRejected(callable $fn, string $field): void
    {
        try {
            $fn();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($field, $e->errors(), 'rejected, but on another field: ' . json_encode($e->errors()));

            return;
        }

        $this->fail("Expected a validation error on [{$field}].");
    }

    // --- additions ---------------------------------------------------------

    public function test_addition_without_a_lot_increases_unbatched_stock_and_writes_the_ledger(): void
    {
        $user = $this->storekeeper();
        $product = $this->productWith(5, ['A' => [10, now()->addMonth()->toDateString()]]);

        $m = $this->service->recordMovement($product, 'addition', 7, note: '  delivery  ', userId: $user->id);

        $this->assertSame([22, 12, ['A' => 10]], $this->stockState($product));
        $this->assertSame(['addition', 15, 22, 7, null, $user->id, 'delivery'],
            [$m->type, $m->quantity_before, $m->quantity_after, $m->quantity_change, $m->batch_id, $m->user_id, $m->note]);
        $this->assertNull($m->unit_price);
        $this->assertNull($m->total_price);
        $this->assertStockInvariant($product);
    }

    public function test_addition_to_a_lot_increases_lot_and_total_together(): void
    {
        $product = $this->productWith(5, ['A' => [10, null]]);
        $lot = Batch::firstWhere('lot_number', 'A');

        $m = $this->service->recordMovement($product, 'addition', 3, batchId: $lot->id);

        $this->assertSame([18, 5, ['A' => 13]], $this->stockState($product));
        $this->assertSame($lot->id, $m->batch_id);
        $this->assertStockInvariant($product);
    }

    public function test_stale_product_instance_does_not_overwrite_newer_stock(): void
    {
        $product = $this->productWith(10);
        $stale = Product::find($product->id);

        $this->service->recordMovement($product, 'removal', 4);
        // $stale still believes the quantity is 10.
        $m = $this->service->recordMovement($stale, 'addition', 1);

        $this->assertSame(6, $m->quantity_before);
        $this->assertSame(7, $product->fresh()->quantity);
    }

    // --- removals ----------------------------------------------------------

    public function test_removal_from_a_chosen_lot(): void
    {
        $product = $this->productWith(5, ['A' => [10, now()->addMonth()->toDateString()], 'B' => [10, now()->addDay()->toDateString()]]);
        $a = Batch::firstWhere('lot_number', 'A');

        $rows = $this->service->recordMovements($product, 'removal', 4, batchId: $a->id);

        $this->assertCount(1, $rows);
        $this->assertSame([21, 5, ['A' => 6, 'B' => 10]], $this->stockState($product));
        $this->assertSame([$a->id, 25, 21, -4], [$rows[0]->batch_id, $rows[0]->quantity_before, $rows[0]->quantity_after, $rows[0]->quantity_change]);
        $this->assertStockInvariant($product);
    }

    public function test_removal_from_a_chosen_lot_cannot_exceed_that_lot_even_if_the_product_has_more(): void
    {
        $product = $this->productWith(50, ['A' => [3, null]]);
        $a = Batch::firstWhere('lot_number', 'A');
        $movements = StockMovement::count();

        $this->assertRejected(fn () => $this->service->recordMovement($product, 'removal', 4, batchId: $a->id), 'quantity');

        $this->assertSame([53, 50, ['A' => 3]], $this->stockState($product));
        $this->assertSame($movements, StockMovement::count());
    }

    public function test_fefo_takes_earliest_expiry_first_then_no_expiry_lots_then_unbatched(): void
    {
        // Created in an order that differs from expiry order on purpose.
        $product = $this->productWith(4, [
            'NOEXP' => [5, null],
            'LATE'  => [5, now()->addMonths(6)->toDateString()],
            'EARLY' => [5, now()->addDays(3)->toDateString()],
            'TODAY' => [2, now()->toDateString()], // still sellable on its expiry day
        ]);
        $ids = Batch::pluck('id', 'lot_number');

        // 2 (TODAY) + 5 (EARLY) + 5 (LATE) + 5 (NOEXP) + 1 unbatched
        $rows = $this->service->recordMovements($product, 'removal', 18);

        $this->assertSame(
            [[$ids['TODAY'], -2], [$ids['EARLY'], -5], [$ids['LATE'], -5], [$ids['NOEXP'], -5], [null, -1]],
            $rows->map(fn ($m) => [$m->batch_id, $m->quantity_change])->all(),
        );
        // Each row continues from the previous row's total.
        $this->assertSame([[21, 19], [19, 14], [14, 9], [9, 4], [4, 3]],
            $rows->map(fn ($m) => [$m->quantity_before, $m->quantity_after])->all());
        $this->assertSame([3, 3, ['NOEXP' => 0, 'LATE' => 0, 'EARLY' => 0, 'TODAY' => 0]], $this->stockState($product));
        $this->assertSame(-18, (int) $rows->sum('quantity_change'));
        $this->assertStockInvariant($product);
    }

    public function test_fefo_partial_slice_leaves_the_remainder_in_the_later_lot(): void
    {
        $product = $this->productWith(0, [
            'LATE'  => [10, now()->addYear()->toDateString()],
            'EARLY' => [10, now()->addMonth()->toDateString()],
        ]);

        $rows = $this->service->recordMovements($product, 'removal', 13);

        $this->assertCount(2, $rows);
        $this->assertSame([7, 0, ['LATE' => 7, 'EARLY' => 0]], $this->stockState($product));
    }

    public function test_fefo_ties_on_expiry_are_broken_by_lot_id(): void
    {
        $date = now()->addMonth()->toDateString();
        $product = $this->productWith(0, ['FIRST' => [5, $date], 'SECOND' => [5, $date]]);

        $this->service->recordMovement($product, 'removal', 6);

        $this->assertSame(['FIRST' => 0, 'SECOND' => 4], $this->stockState($product)[2]);
    }

    public function test_expired_lots_are_never_sold_automatically(): void
    {
        $product = $this->productWith(2, [
            'EXPIRED' => [10, now()->subDay()->toDateString()],
            'GOOD'    => [3, now()->addMonth()->toDateString()],
        ]);
        $movements = StockMovement::count();

        // Only 3 + 2 are sellable although 15 are on hand.
        $this->assertRejected(fn () => $this->service->recordMovement($product, 'removal', 6), 'quantity');
        $this->assertSame([15, 2, ['EXPIRED' => 10, 'GOOD' => 3]], $this->stockState($product));
        $this->assertSame($movements, StockMovement::count());

        $rows = $this->service->recordMovements($product, 'removal', 5);

        $this->assertSame([10, 0, ['EXPIRED' => 10, 'GOOD' => 0]], $this->stockState($product));
        $this->assertNotContains(Batch::firstWhere('lot_number', 'EXPIRED')->id, $rows->pluck('batch_id')->all());
        $this->assertStockInvariant($product);
    }

    public function test_an_expired_lot_cannot_be_sold_by_choosing_it_explicitly(): void
    {
        $product = $this->productWith(0, ['EXPIRED' => [10, now()->subDay()->toDateString()]]);
        $lot = Batch::firstWhere('lot_number', 'EXPIRED');

        $this->assertRejected(fn () => $this->service->recordMovement($product, 'removal', 1, batchId: $lot->id), 'batch_id');
        $this->assertSame(10, $lot->fresh()->quantity);
    }

    public function test_insufficient_stock_is_atomic(): void
    {
        $product = $this->productWith(1, ['A' => [2, now()->addMonth()->toDateString()], 'B' => [2, null]]);
        $before = $this->stockState($product);
        $movements = StockMovement::count();

        $this->assertRejected(fn () => $this->service->recordMovements($product, 'removal', 6), 'quantity');

        $this->assertSame($before, $this->stockState($product));
        $this->assertSame($movements, StockMovement::count());
    }

    public function test_a_failure_after_slices_were_written_rolls_everything_back(): void
    {
        $product = $this->productWith(5, ['A' => [5, now()->addMonth()->toDateString()], 'B' => [5, null]]);
        $before = $this->stockState($product);
        $movements = StockMovement::count();

        // Blow up when the third slice (the unbatched one) is written.
        $written = 0;
        StockMovement::creating(function () use (&$written) {
            if (++$written === 3) {
                throw new \RuntimeException('disk full');
            }
        });

        try {
            $this->service->recordMovements($product, 'removal', 12);
            $this->fail('expected the simulated failure');
        } catch (\RuntimeException $e) {
            $this->assertSame('disk full', $e->getMessage());
        } finally {
            StockMovement::flushEventListeners();
        }

        $this->assertSame($before, $this->stockState($product));
        $this->assertSame($movements, StockMovement::count());
    }

    public function test_a_lot_of_another_product_is_rejected_for_removal_and_addition(): void
    {
        $product = $this->productWith(10);
        $other = $this->productWith(0, ['FOREIGN' => [10, null]]);
        $foreign = Batch::firstWhere('lot_number', 'FOREIGN');

        $this->assertRejected(fn () => $this->service->recordMovement($product, 'removal', 1, batchId: $foreign->id), 'batch_id');
        $this->assertRejected(fn () => $this->service->recordMovement($product, 'addition', 1, batchId: $foreign->id), 'batch_id');

        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertSame([10, 0, ['FOREIGN' => 10]], $this->stockState($other));
    }

    public function test_invalid_quantities_and_types_are_rejected(): void
    {
        $product = $this->productWith(10);

        $this->assertRejected(fn () => $this->service->recordMovement($product, 'removal', 0), 'quantity');
        $this->assertRejected(fn () => $this->service->recordMovement($product, 'removal', -3), 'quantity');
        $this->assertRejected(fn () => $this->service->recordMovement($product, 'addition', 0), 'quantity');
        $this->assertRejected(fn () => $this->service->recordMovement($product, 'addition', -3), 'quantity');
        $this->assertRejected(fn () => $this->service->recordMovement($product, 'set', -1), 'quantity');
        $this->assertRejected(fn () => $this->service->recordMovement($product, 'addition', StockMovementService::MAX_QUANTITY), 'quantity');
        $this->assertRejected(fn () => $this->service->recordMovement($product, 'initial', 5), 'movement_type');
        $this->assertRejected(fn () => $this->service->recordMovement($product, 'adjustment', 5), 'movement_type');
        $this->assertRejected(fn () => $this->service->recordMovement($product, 'removal', 1, unitPrice: -1.0), 'unit_price');

        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertSame(1, StockMovement::count()); // only the 'initial' row
    }

    // --- set ---------------------------------------------------------------

    public function test_set_above_the_lot_sum_changes_only_unbatched_stock(): void
    {
        $product = $this->productWith(5, ['A' => [10, null]]);

        $m = $this->service->recordMovement($product, 'set', 30);

        $this->assertSame([30, 20, ['A' => 10]], $this->stockState($product));
        $this->assertSame(['adjustment', 15, 30, 15, null], [$m->type, $m->quantity_before, $m->quantity_after, $m->quantity_change, $m->batch_id]);

        // Down to exactly the lot sum is the lowest allowed value.
        $this->service->recordMovement($product, 'set', 10);
        $this->assertSame([10, 0, ['A' => 10]], $this->stockState($product));
        $this->assertStockInvariant($product);
    }

    public function test_set_below_the_lot_sum_is_rejected(): void
    {
        $product = $this->productWith(5, ['A' => [10, null]]);
        $movements = StockMovement::count();

        $this->assertRejected(fn () => $this->service->recordMovement($product, 'set', 9), 'quantity');
        $this->assertRejected(fn () => $this->service->recordMovement($product, 'set', 0), 'quantity');

        $this->assertSame([15, 5, ['A' => 10]], $this->stockState($product));
        $this->assertSame($movements, StockMovement::count());
    }

    public function test_set_to_zero_works_when_there_are_no_lots(): void
    {
        $product = $this->productWith(8);

        $m = $this->service->recordMovement($product, 'set', 0);

        $this->assertSame(0, $product->fresh()->quantity);
        $this->assertSame(-8, $m->quantity_change);
    }

    // --- createBatch -------------------------------------------------------

    public function test_create_batch_as_new_stock_raises_the_total(): void
    {
        $user = $this->storekeeper();
        $product = $this->productWith(5);

        $batch = $this->service->createBatch(
            ['product_id' => $product->id, 'lot_number' => ' L-1 ', 'quantity' => 20, 'expiry_date' => '2030-01-31', 'supplier' => 'ACME'],
            StockMovementService::BATCH_NEW_STOCK,
            userId: $user->id,
        );

        $this->assertSame('L-1', $batch->lot_number);
        $this->assertSame('2030-01-31', $batch->fresh()->expiry_date->toDateString());
        $this->assertSame($user->id, $batch->created_by);
        $this->assertSame([25, 5, ['L-1' => 20]], $this->stockState($product));

        $m = StockMovement::where('batch_id', $batch->id)->sole();
        $this->assertSame(['addition', 5, 25, 20, $user->id], [$m->type, $m->quantity_before, $m->quantity_after, $m->quantity_change, $m->user_id]);
        $this->assertStockInvariant($product);
    }

    public function test_create_batch_as_already_counted_keeps_the_total_and_uses_unbatched_stock(): void
    {
        $product = $this->productWith(12);

        $batch = $this->service->createBatch(
            ['product_id' => $product->id, 'lot_number' => 'L-1', 'quantity' => 8],
            StockMovementService::BATCH_ALREADY_COUNTED,
        );

        $this->assertSame([12, 4, ['L-1' => 8]], $this->stockState($product));

        $m = StockMovement::where('batch_id', $batch->id)->sole();
        $this->assertSame(['adjustment', 12, 12, 0], [$m->type, $m->quantity_before, $m->quantity_after, $m->quantity_change]);

        // Only 4 units are still unassigned.
        $this->assertRejected(fn () => $this->service->createBatch(
            ['product_id' => $product->id, 'lot_number' => 'L-2', 'quantity' => 5],
            StockMovementService::BATCH_ALREADY_COUNTED,
        ), 'quantity');
        $this->assertNull(Batch::firstWhere('lot_number', 'L-2'));
        $this->assertSame([12, 4, ['L-1' => 8]], $this->stockState($product));
    }

    public function test_create_batch_rejects_duplicate_lot_including_archived_and_bad_input(): void
    {
        $product = $this->productWith(0, ['DUP' => [0, null], 'ARCHIVED' => [0, null]]);
        Batch::firstWhere('lot_number', 'ARCHIVED')->delete();
        $this->assertSoftDeleted('batches', ['lot_number' => 'ARCHIVED']);

        foreach (['DUP', ' DUP ', 'ARCHIVED'] as $lot) {
            $this->assertRejected(fn () => $this->service->createBatch(['product_id' => $product->id, 'lot_number' => $lot, 'quantity' => 5]), 'lot_number');
        }
        $this->assertRejected(fn () => $this->service->createBatch(['product_id' => $product->id, 'lot_number' => '  ', 'quantity' => 5]), 'lot_number');
        $this->assertRejected(fn () => $this->service->createBatch(['product_id' => $product->id, 'lot_number' => 'N', 'quantity' => -1]), 'quantity');
        $this->assertRejected(fn () => $this->service->createBatch(['product_id' => 999999, 'lot_number' => 'N', 'quantity' => 1]), 'product_id');
        $this->assertRejected(fn () => $this->service->createBatch(['product_id' => $product->id, 'lot_number' => 'N', 'quantity' => 1], 'whatever'), 'stock_mode');

        $this->assertSame(0, $product->fresh()->quantity);
        $this->assertSame(0, StockMovement::count());

        // The same lot number on a different product is fine.
        $other = $this->productWith(0);
        $this->service->createBatch(['product_id' => $other->id, 'lot_number' => 'DUP', 'quantity' => 2]);
        $this->assertSame(2, $other->fresh()->quantity);
    }

    public function test_create_batch_refuses_a_soft_deleted_product(): void
    {
        $product = $this->productWith(3);
        $product->delete();

        $this->assertRejected(fn () => $this->service->createBatch(['product_id' => $product->id, 'lot_number' => 'N', 'quantity' => 1]), 'product_id');
    }

    // --- prices ------------------------------------------------------------

    public function test_removal_snapshots_the_product_price_and_it_stays_fixed_when_the_price_changes(): void
    {
        $product = $this->productWith(10, price: 250.50);
        $customer = Customer::factory()->create();

        $sale = $this->service->recordMovement($product, 'removal', 3, customerId: $customer->id);

        $this->assertSame(['250.50', '751.50', $customer->id], [$sale->unit_price, $sale->total_price, $sale->customer_id]);

        $product->fresh()->update(['price' => 999]);

        $sale = $sale->fresh();
        $this->assertSame('250.50', $sale->unit_price);
        $this->assertSame('751.50', $sale->total_price);
        $this->assertSame(751.5, $sale->effective_total);
    }

    public function test_an_explicit_unit_price_overrides_the_product_price_and_zero_is_a_valid_price(): void
    {
        $product = $this->productWith(10, price: 100);

        $discounted = $this->service->recordMovement($product, 'removal', 2, unitPrice: 80.0);
        $free = $this->service->recordMovement($product, 'removal', 1, unitPrice: 0.0);

        $this->assertSame(['80.00', '160.00'], [$discounted->unit_price, $discounted->total_price]);
        $this->assertSame(['0.00', '0.00'], [$free->unit_price, $free->total_price]);
        $this->assertSame(0.0, $free->fresh()->effective_total);
    }

    public function test_multi_slice_sale_totals_add_up_to_quantity_times_price(): void
    {
        $product = $this->productWith(1, ['A' => [1, now()->addMonth()->toDateString()], 'B' => [1, null]], price: 33.33);

        $rows = $this->service->recordMovements($product, 'removal', 3);

        $this->assertCount(3, $rows);
        $this->assertSame(['33.33', '33.33', '33.33'], $rows->pluck('unit_price')->all());
        $this->assertEqualsWithDelta(99.99, $rows->sum(fn ($m) => (float) $m->total_price), 0.001);
    }

    // --- delete ------------------------------------------------------------

    public function test_deleting_a_multi_slice_sale_restores_the_exact_prior_state(): void
    {
        $product = $this->productWith(4, ['A' => [5, now()->addMonth()->toDateString()], 'B' => [5, null]]);
        $before = $this->stockState($product);
        $ledger = StockMovement::count();

        $rows = $this->service->recordMovements($product, 'removal', 12);
        $this->assertNotSame($before, $this->stockState($product));

        $this->service->deleteMovements($rows);

        $this->assertSame($before, $this->stockState($product));
        $this->assertSame($ledger, StockMovement::count());
        $this->assertStockInvariant($product);
    }

    public function test_deleting_an_addition_and_a_set_restores_the_prior_state(): void
    {
        $product = $this->productWith(4, ['A' => [5, null]]);
        $a = Batch::firstWhere('lot_number', 'A');
        $before = $this->stockState($product);

        $add = $this->service->recordMovement($product, 'addition', 6, batchId: $a->id);
        $this->service->deleteMovement($add);
        $this->assertSame($before, $this->stockState($product));

        $set = $this->service->recordMovement($product, 'set', 40);
        $this->service->deleteMovement($set);
        $this->assertSame($before, $this->stockState($product));

        $this->assertDatabaseMissing('stock_movements', ['id' => $add->id]);
        $this->assertDatabaseMissing('stock_movements', ['id' => $set->id]);
    }

    public function test_deleting_the_same_movement_twice_reverts_only_once(): void
    {
        $product = $this->productWith(10);
        $sale = $this->service->recordMovement($product, 'removal', 3);
        $stale = StockMovement::find($sale->id);

        $this->service->deleteMovement($sale);
        $this->service->deleteMovement($stale);
        $this->service->deleteMovements([$stale, $sale]);

        $this->assertSame(10, $product->fresh()->quantity);
    }

    public function test_deleting_a_lot_addition_after_part_of_it_was_sold_never_destroys_unrelated_stock(): void
    {
        // 5 loose units + a lot of 10 → sell 8 from the lot → delete the receipt of the lot.
        $product = $this->productWith(5);
        $batch = $this->service->createBatch(['product_id' => $product->id, 'lot_number' => 'A', 'quantity' => 10]);
        $receipt = StockMovement::where('batch_id', $batch->id)->sole();
        $this->service->recordMovement($product, 'removal', 8, batchId: $batch->id);
        $this->assertSame([7, 5, ['A' => 2]], $this->stockState($product));

        $this->service->deleteMovement($receipt);

        // Only the 2 units still in the lot can be taken back; the 5 loose units stay.
        $this->assertSame([5, 5, ['A' => 0]], $this->stockState($product));
        $this->assertStockInvariant($product);
    }

    public function test_deleting_an_unbatched_addition_never_leaves_lots_holding_more_than_the_total(): void
    {
        $product = $this->productWith(0);
        $add = $this->service->recordMovement($product, 'addition', 10);
        // The 10 units are then labelled as a lot.
        $this->service->createBatch(['product_id' => $product->id, 'lot_number' => 'A', 'quantity' => 10], StockMovementService::BATCH_ALREADY_COUNTED);

        $this->service->deleteMovement($add);

        $this->assertStockInvariant($product);
        $this->assertDatabaseMissing('stock_movements', ['id' => $add->id]);
    }

    public function test_deleting_a_sale_from_a_lot_that_was_archived_since_returns_the_units_as_sellable_stock(): void
    {
        $product = $this->productWith(0, ['A' => [3, now()->addMonth()->toDateString()]]);
        $a = Batch::firstWhere('lot_number', 'A');
        $sale = $this->service->recordMovement($product, 'removal', 3, batchId: $a->id);
        $this->assertTrue($a->fresh()->delete()); // empty lots can be archived

        $this->service->deleteMovement($sale);

        $this->assertSame(3, $product->fresh()->quantity);
        $this->assertStockInvariant($product);
        // And they can be sold again.
        $this->service->recordMovement($product, 'removal', 3);
        $this->assertSame(0, $product->fresh()->quantity);
    }

    // --- model guards ------------------------------------------------------

    public function test_quantity_cannot_be_changed_by_saving_a_product_or_batch_directly(): void
    {
        $product = $this->productWith(5, ['A' => [10, null]]);
        $other = $this->productWith(0);
        $batch = Batch::firstWhere('lot_number', 'A');
        $ledger = StockMovement::count();

        $product->update(['quantity' => 9999, 'product_name' => 'Renamed']);
        $product->quantity = 1;
        $product->save();
        $batch->update(['quantity' => 9999, 'product_id' => $other->id, 'supplier' => 'ACME']);

        $this->assertSame('Renamed', $product->fresh()->product_name);
        $this->assertSame('ACME', $batch->fresh()->supplier);
        $this->assertSame([15, 5, ['A' => 10]], $this->stockState($product));
        $this->assertSame($product->id, $batch->fresh()->product_id);
        $this->assertSame($ledger, StockMovement::count());
    }

    public function test_a_lot_that_still_holds_stock_cannot_be_archived(): void
    {
        $product = $this->productWith(0, ['A' => [10, null]]);
        $batch = Batch::firstWhere('lot_number', 'A');

        $this->assertFalse($batch->delete());
        $this->assertNotSoftDeleted('batches', ['id' => $batch->id]);

        $this->service->recordMovement($product, 'removal', 10, batchId: $batch->id);
        // Even through an instance that still thinks it holds 10.
        $this->assertTrue($batch->delete());
        $this->assertSoftDeleted('batches', ['id' => $batch->id]);
    }

    public function test_creating_a_product_with_stock_writes_an_initial_movement(): void
    {
        $user = $this->storekeeper();
        $this->actingAs($user);

        $product = Product::factory()->create(['quantity' => 12]);
        Product::factory()->create(['quantity' => 0]);

        $m = StockMovement::sole();
        $this->assertSame([$product->id, 'initial', 0, 12, 12, $user->id],
            [$m->product_id, $m->type, $m->quantity_before, $m->quantity_after, $m->quantity_change, $m->user_id]);
    }

    public function test_stock_breakdown(): void
    {
        $product = $this->productWith(4, [
            'EXPIRED' => [6, now()->subMonth()->toDateString()],
            'GOOD'    => [5, now()->addMonth()->toDateString()],
        ]);

        $this->assertSame(
            ['total' => 15, 'batched' => 11, 'unbatched' => 4, 'expired' => 6, 'sellable' => 9],
            $this->service->stockBreakdown($product),
        );
        $this->assertSame(9, $product->available_quantity);
        $this->assertSame(4, $product->unbatched_quantity);
    }

    public function test_invariant_holds_through_a_long_mixed_sequence_and_the_ledger_reconciles(): void
    {
        $product = $this->productWith(20, [
            'A' => [15, now()->addDays(10)->toDateString()],
            'B' => [15, null],
            'X' => [5, now()->subDays(2)->toDateString()],
        ]);
        $a = Batch::firstWhere('lot_number', 'A');
        mt_srand(20261214);

        $kept = [];
        for ($i = 0; $i < 120; $i++) {
            try {
                switch (mt_rand(0, 6)) {
                    case 0: $kept[] = $this->service->recordMovement($product, 'addition', mt_rand(1, 9)); break;
                    case 1: $kept[] = $this->service->recordMovement($product, 'addition', mt_rand(1, 9), batchId: $a->id); break;
                    case 2: $kept = array_merge($kept, $this->service->recordMovements($product, 'removal', mt_rand(1, 25))->all()); break;
                    case 3: $kept[] = $this->service->recordMovement($product, 'removal', mt_rand(1, 6), batchId: $a->id); break;
                    case 4: $kept[] = $this->service->recordMovement($product, 'set', mt_rand(0, 80)); break;
                    case 5: $this->service->adjustBatchToCount($a->id, mt_rand(0, 20)); break;
                    case 6: $this->service->adjustUnbatchedToCount($product->id, mt_rand(0, 20)); break;
                }
            } catch (ValidationException) {
                // rejected operations must leave no trace — checked below
            }

            $this->assertStockInvariant($product);
            // The newest ledger row always states the current total.
            $this->assertSame($product->fresh()->quantity, (int) StockMovement::where('product_id', $product->id)->orderByDesc('id')->value('quantity_after'));
        }

        // Every row is internally consistent and the ledger sums to the stock on hand.
        foreach (StockMovement::where('product_id', $product->id)->get() as $m) {
            $this->assertSame($m->quantity_after - $m->quantity_before, $m->quantity_change);
            $this->assertGreaterThanOrEqual(0, $m->quantity_after);
        }
        $this->assertSame($product->fresh()->quantity, (int) StockMovement::where('product_id', $product->id)->sum('quantity_change'));
        $this->assertSame(5, Batch::firstWhere('lot_number', 'X')->quantity, 'the expired lot must never be drawn down automatically');
    }
}
