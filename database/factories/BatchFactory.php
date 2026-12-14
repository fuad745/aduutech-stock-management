<?php

namespace Database\Factories;

use App\Models\Batch;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Inserts a lot row directly. It does NOT touch the product total or write a
 * movement (that is StockMovementService::createBatch()); use it only to set
 * up a known starting state.
 *
 * @extends Factory<Batch>
 */
class BatchFactory extends Factory
{
    protected $model = Batch::class;

    public function definition(): array
    {
        return [
            'product_id'  => Product::factory(),
            'lot_number'  => 'LOT-' . fake()->unique()->numerify('######'),
            'expiry_date' => now()->addYear()->toDateString(),
            'quantity'    => 0,
        ];
    }

    public function expired(): static
    {
        return $this->state(fn () => ['expiry_date' => now()->subDay()->toDateString()]);
    }

    public function noExpiry(): static
    {
        return $this->state(fn () => ['expiry_date' => null]);
    }
}
