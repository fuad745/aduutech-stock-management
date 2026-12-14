<?php

namespace Tests;

use App\Models\Batch;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function admin(): User
    {
        return User::factory()->admin()->create();
    }

    protected function storekeeper(): User
    {
        return User::factory()->create();
    }

    protected function viewer(): User
    {
        return User::factory()->viewer()->create();
    }

    /**
     * The stock model's core invariant, read fresh from the database:
     * nothing negative, and lots never hold more than the product total
     * (total == unbatched + sum of lots, with unbatched >= 0).
     */
    protected function assertStockInvariant(Product $product): void
    {
        $total = (int) Product::withTrashed()->whereKey($product->id)->value('quantity');
        $lots = Batch::where('product_id', $product->id)->pluck('quantity');

        $this->assertGreaterThanOrEqual(0, $total, 'product quantity is negative');
        foreach ($lots as $qty) {
            $this->assertGreaterThanOrEqual(0, (int) $qty, 'a lot quantity is negative');
        }
        $this->assertLessThanOrEqual($total, (int) $lots->sum(), 'lots hold more than the product total');
    }

    /** [total, unbatched, [lot_number => qty]] read fresh. */
    protected function stockState(Product $product): array
    {
        $total = (int) Product::whereKey($product->id)->value('quantity');
        $lots = Batch::where('product_id', $product->id)->orderBy('id')->pluck('quantity', 'lot_number')
            ->map(fn ($q) => (int) $q)->all();

        return [$total, $total - array_sum($lots), $lots];
    }
}
