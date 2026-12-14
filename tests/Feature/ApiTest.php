<?php

namespace Tests\Feature;

use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-key-0123456789abcdef';

    private function enable(): void
    {
        config(['services.stock_api.key' => self::KEY]);
    }

    public function test_api_is_404_when_no_key_is_configured_even_with_a_header(): void
    {
        Product::factory()->create();

        foreach ([null, '', '   '] as $configured) {
            config(['services.stock_api.key' => $configured]);

            $this->getJson('/api/products')->assertNotFound();
            $this->getJson('/api/products', ['X-Api-Key' => (string) $configured])->assertNotFound();
            $this->getJson('/api/products/1', ['X-Api-Key' => 'anything'])->assertNotFound();
        }
    }

    public function test_missing_or_wrong_key_is_401_and_leaks_no_data(): void
    {
        $this->enable();
        Product::factory()->create(['product_name' => 'Secret Dialyzer']);

        $this->getJson('/api/products')->assertUnauthorized()->assertDontSee('Secret Dialyzer');
        $this->getJson('/api/products', ['X-Api-Key' => 'wrong'])->assertUnauthorized();
        $this->getJson('/api/products', ['X-Api-Key' => self::KEY . 'x'])->assertUnauthorized();
        $this->getJson('/api/products', ['X-Api-Key' => strtoupper(self::KEY)])->assertUnauthorized();
        $this->getJson('/api/products/1', ['X-Api-Key' => ''])->assertUnauthorized();
        // An id that does not exist must not be distinguishable without the key.
        $this->getJson('/api/products/999999', ['X-Api-Key' => 'wrong'])->assertUnauthorized();
        // The key is only accepted in the header, never in the query string.
        $this->getJson('/api/products?api_key=' . self::KEY . '&X-Api-Key=' . self::KEY)->assertUnauthorized();
    }

    public function test_a_panel_login_does_not_replace_the_api_key(): void
    {
        $this->enable();

        $this->actingAs($this->admin())->getJson('/api/products')->assertUnauthorized();
    }

    public function test_index_and_show_expose_only_whitelisted_fields(): void
    {
        $this->enable();
        $user = $this->admin();
        $product = Product::factory()->create([
            'product_name' => 'Dialyzer F8',
            'quantity'     => 7,
            'price'        => 1250.5,
            'description'  => 'internal note',
            'created_by'   => $user->id,
        ]);

        $allowed = ['id', 'product_name', 'brand', 'model', 'type', 'price', 'quantity', 'image_url'];

        $index = $this->getJson('/api/products', ['X-Api-Key' => self::KEY])->assertOk();
        $this->assertEqualsCanonicalizing($allowed, array_keys($index->json('data.0')));
        $this->assertSame(1, $index->json('meta.total'));

        $show = $this->getJson("/api/products/{$product->id}", ['X-Api-Key' => self::KEY])->assertOk();
        $this->assertEqualsCanonicalizing($allowed, array_keys($show->json('data')));
        $this->assertSame('Dialyzer F8', $show->json('data.product_name'));
        $this->assertSame(7, $show->json('data.quantity'));
        $this->assertEquals(1250.5, $show->json('data.price'));
    }

    public function test_soft_deleted_products_are_not_served(): void
    {
        $this->enable();
        $product = Product::factory()->create();
        $product->delete();

        $this->getJson("/api/products/{$product->id}", ['X-Api-Key' => self::KEY])->assertNotFound();
        $this->assertSame(0, $this->getJson('/api/products', ['X-Api-Key' => self::KEY])->json('meta.total'));
    }

    public function test_search_treats_like_wildcards_literally_and_sort_is_whitelisted(): void
    {
        $this->enable();
        Product::factory()->create(['product_name' => 'Alpha 100% pure']);
        Product::factory()->create(['product_name' => 'Beta plain']);

        $h = ['X-Api-Key' => self::KEY];

        $this->assertSame(2, $this->getJson('/api/products?search=a', $h)->json('meta.total'));
        $this->assertSame(1, $this->getJson('/api/products?search=' . urlencode('%'), $h)->json('meta.total'));
        $this->assertSame(0, $this->getJson('/api/products?search=' . urlencode('B_ta'), $h)->json('meta.total'));

        // Unknown sort column / injection attempt falls back instead of erroring.
        $this->getJson('/api/products?sort_by=' . urlencode('id; drop table products') . '&sort_dir=asc', $h)->assertOk();
        $this->getJson('/api/products?sort_by=deleted_by', $h)->assertOk();
        $this->assertSame(15, $this->getJson('/api/products?per_page=100000', $h)->json('meta.per_page'));

        $sorted = $this->getJson('/api/products?sort_by=product_name&sort_dir=asc', $h)->json('data.*.product_name');
        $this->assertSame(['Alpha 100% pure', 'Beta plain'], $sorted);
    }

    public function test_there_are_no_write_routes(): void
    {
        $this->enable();
        $product = Product::factory()->create(['quantity' => 5]);
        $h = ['X-Api-Key' => self::KEY];

        $this->postJson('/api/products', ['product_name' => 'x'], $h)->assertStatus(405);
        $this->putJson("/api/products/{$product->id}", ['quantity' => 999], $h)->assertStatus(405);
        $this->patchJson("/api/products/{$product->id}", ['quantity' => 999], $h)->assertStatus(405);
        $this->deleteJson("/api/products/{$product->id}", [], $h)->assertStatus(405);

        $this->assertSame(5, $product->fresh()->quantity);
        $this->assertNotNull(Product::find($product->id));
    }

    public function test_api_is_rate_limited(): void
    {
        $this->enable();
        $h = ['X-Api-Key' => self::KEY];

        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/api/products', $h)->assertOk();
        }

        $this->getJson('/api/products', $h)->assertStatus(429);
    }

    public function test_root_redirects_to_the_panel_and_guests_are_sent_to_login(): void
    {
        $this->get('/')->assertRedirect('/admin');
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk();
    }
}
