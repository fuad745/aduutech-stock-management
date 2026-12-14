<?php

namespace Database\Factories;

use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Note: creating a product with quantity > 0 writes an 'initial' movement
 * (Product::created hook); the quantity is all unbatched stock.
 *
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    public function definition(): array
    {
        return [
            'product_name' => 'Product ' . fake()->unique()->numerify('#####'),
            'brand'        => fake()->randomElement(['Fresenius', 'Nipro', 'Baxter']),
            'model'        => fake()->bothify('??-###'),
            'price'        => 100,
            'quantity'     => 0,
            'type'         => 'Dialysis consumables',
        ];
    }
}
