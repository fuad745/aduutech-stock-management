<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\StockCountSession;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Full HTTP render of every panel page for each role, against a database that
 * has data in every table — so it also catches render-time errors in blades,
 * tables and widgets.
 */
class PanelPagesTest extends TestCase
{
    use RefreshDatabase;

    private const A = 'admin';
    private const S = 'storekeeper';
    private const V = 'viewer';

    /** url (with {placeholders}) => roles that get 200; every other role must get 403. */
    public static function pages(): array
    {
        $all = [self::A, self::S, self::V];
        $write = [self::A, self::S];
        $admin = [self::A];

        $pages = [
            '/admin'                         => $all,
            '/admin/profile'                 => $all,
            '/admin/stock-count'             => $all,
            '/admin/recall-query'            => $all,
            '/admin/stock-report'            => $admin,

            '/admin/products'                => $all,
            '/admin/products/create'         => $write,
            '/admin/products/{product}'      => $all,
            '/admin/products/{product}/edit' => $write,

            '/admin/batches'                 => $all,
            '/admin/batches/create'          => $write,
            '/admin/batches/{batch}'         => $all,
            '/admin/batches/{batch}/edit'    => $write,

            '/admin/customers'                 => $all,
            '/admin/customers/create'          => $write,
            '/admin/customers/{customer}'      => $all,
            '/admin/customers/{customer}/edit' => $write,

            '/admin/stock-movements'         => $all,
            '/admin/stock-movements/create'  => $write,

            '/admin/employees'                 => $admin,
            '/admin/employees/create'          => $admin,
            '/admin/employees/{employee}'      => $admin,
            '/admin/employees/{employee}/edit' => $admin,
        ];

        $cases = [];
        foreach ($pages as $url => $allowed) {
            foreach ($all as $role) {
                $cases["{$role} {$url}"] = [$role, $url, in_array($role, $allowed, true)];
            }
        }

        return $cases;
    }

    /** @return array<string, int> placeholder => id */
    private function seedData(): array
    {
        $service = app(StockMovementService::class);
        $employee = User::factory()->create(['name' => 'Seeded Employee']);
        $customer = Customer::factory()->create();

        $product = Product::factory()->create(['quantity' => 20, 'price' => 150.75, 'created_by' => $employee->id]);
        Product::factory()->create(['quantity' => 0]);           // out of stock
        Product::factory()->create(['quantity' => 3]);           // low stock
        Product::factory()->create(['quantity' => 2])->delete(); // archived

        $batch = $service->createBatch(['product_id' => $product->id, 'lot_number' => 'SMOKE-1', 'quantity' => 30,
            'expiry_date' => now()->addDays(20)->toDateString(), 'supplier' => 'ACME', 'landed_cost' => 99.5], userId: $employee->id);
        $service->createBatch(['product_id' => $product->id, 'lot_number' => 'SMOKE-EXPIRED', 'quantity' => 4,
            'expiry_date' => now()->subDays(5)->toDateString()], userId: $employee->id);
        $service->createBatch(['product_id' => $product->id, 'lot_number' => 'SMOKE-NOEXP', 'quantity' => 0]);

        $service->recordMovements($product, 'removal', 35, customerId: $customer->id, userId: $employee->id);
        $service->recordMovement($product, 'addition', 5, userId: $employee->id);
        $service->recordMovement($product, 'set', 40, note: 'recount', userId: null);

        $session = StockCountSession::create(['name' => 'Smoke count', 'status' => 'in_progress', 'active_slot' => 1]);
        $session->items()->create(['product_id' => $product->id, 'batch_id' => $batch->id, 'system_quantity' => 5, 'counted_quantity' => 4, 'discrepancy' => -1]);
        $session->items()->create(['product_id' => $product->id, 'batch_id' => null, 'system_quantity' => 5]);
        StockCountSession::create(['name' => 'Old count', 'status' => 'completed', 'completed_at' => now(), 'completed_by' => $employee->id]);

        $this->assertGreaterThan(3, StockMovement::count());

        return ['{product}' => $product->id, '{batch}' => $batch->id, '{customer}' => $customer->id, '{employee}' => $employee->id];
    }

    #[DataProvider('pages')]
    public function test_page(string $role, string $url, bool $allowed): void
    {
        $ids = $this->seedData();
        $user = User::factory()->create(['role' => $role]);

        $response = $this->actingAs($user)->get(strtr($url, $ids));

        $allowed ? $response->assertOk() : $response->assertForbidden();
    }

    #[DataProvider('pages')]
    public function test_page_renders_on_an_empty_database(string $role, string $url, bool $allowed): void
    {
        if (str_contains($url, '{')) {
            $this->expectNotToPerformAssertions();

            return;
        }

        $response = $this->actingAs(User::factory()->create(['role' => $role]))->get($url);

        $allowed ? $response->assertOk() : $response->assertForbidden();
    }

    public function test_guests_are_redirected_to_login_from_every_page(): void
    {
        foreach (array_unique(array_map(fn ($c) => $c[1], self::pages())) as $url) {
            $this->get(strtr($url, ['{product}' => 1, '{batch}' => 1, '{customer}' => 1, '{employee}' => 1]))
                ->assertRedirect('/admin/login');
        }
    }

    public static function roles(): array
    {
        return [self::A => [self::A, true], self::S => [self::S, false], self::V => [self::V, false]];
    }

    // One role per test: Filament builds the navigation once per application instance.
    #[DataProvider('roles')]
    public function test_navigation_shows_admin_only_sections_to_admins_only(string $role, bool $isAdmin): void
    {
        $response = $this->actingAs(User::factory()->create(['role' => $role]))->get('/admin/products')->assertOk();

        $response->assertSee('/admin/stock-movements"', false)->assertSee('/admin/stock-count"', false);

        foreach (['/admin/employees"', '/admin/stock-report"'] as $link) {
            $isAdmin ? $response->assertSee($link, false) : $response->assertDontSee($link, false);
        }
    }

    #[DataProvider('roles')]
    public function test_create_buttons_are_offered_only_to_roles_that_may_create(string $role): void
    {
        $this->seedData();
        $user = User::factory()->create(['role' => $role]);

        foreach (['products', 'batches', 'customers', 'stock-movements'] as $resource) {
            $response = $this->actingAs($user)->get("/admin/{$resource}")->assertOk();
            $link = "/admin/{$resource}/create\"";

            $role === self::V ? $response->assertDontSee($link, false) : $response->assertSee($link, false);
        }
    }

    /**
     * Dashboard widgets are lazy-loaded, so the page test above only renders
     * their placeholders. Render each one for real, with and without data.
     */
    #[DataProvider('roles')]
    public function test_dashboard_widgets_render(string $role, bool $isAdmin): void
    {
        $user = User::factory()->create(['role' => $role]);

        foreach ([false, true] as $withData) {
            if ($withData) {
                $this->seedData();
            }

            foreach ([
                \App\Filament\Widgets\InventoryStats::class,
                \App\Filament\Widgets\NeedsAttentionTable::class,
                \App\Filament\Widgets\ExpiryAlerts::class,
                \App\Filament\Widgets\ProductsByBrandChart::class,
            ] as $widget) {
                $this->actingAs($user);
                // ExpiryAlerts hides itself while there is nothing to report.
                if ($withData || $widget !== \App\Filament\Widgets\ExpiryAlerts::class) {
                    $this->assertTrue($widget::canView(), "{$widget} hidden from {$role}");
                }
                \Livewire\Livewire::actingAs($user)->test($widget)->assertOk();
            }
        }
    }

    #[DataProvider('roles')]
    public function test_per_employee_widget_is_admin_only(string $role, bool $isAdmin): void
    {
        $this->seedData();
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user);
        $widget = \App\Filament\Widgets\StockMovementsByEmployeeWidget::class;

        $this->assertSame($isAdmin, $widget::canView());

        if ($isAdmin) {
            \Livewire\Livewire::actingAs($user)->test($widget)->assertOk()->assertSee('Seeded Employee');
        } else {
            // Even if mounted directly (bypassing the dashboard), no data is rendered.
            \Livewire\Livewire::actingAs($user)->test($widget)->assertForbidden();
        }
    }

    public function test_inventory_stats_count_what_is_in_the_database(): void
    {
        $this->seedData();
        $user = $this->viewer();

        // 3 live products: 40 × 150.75, 0 × 100 and 3 × 100 (the archived one is
        // excluded); 35 units sold this month at 150.75; one out, one low.
        \Livewire\Livewire::actingAs($user)->test(\App\Filament\Widgets\InventoryStats::class)
            ->assertOk()
            ->assertSee('6,330')
            ->assertSee('5,276')
            ->assertSee('35 units sold');
    }

    public function test_stock_report_is_forbidden_to_non_admins_even_as_a_direct_livewire_call(): void
    {
        $this->seedData();

        \Livewire\Livewire::actingAs($this->admin())->test(\App\Filament\Pages\StockReport::class)->assertOk()->assertSee('Seeded Employee');
        \Livewire\Livewire::actingAs($this->storekeeper())->test(\App\Filament\Pages\StockReport::class)->assertForbidden();
        \Livewire\Livewire::actingAs($this->viewer())->test(\App\Filament\Pages\StockReport::class)->assertForbidden();
    }

    public function test_panel_does_not_load_avatars_from_a_third_party(): void
    {
        $this->actingAs($this->admin())->get('/admin')->assertOk()->assertDontSee('ui-avatars.com', false);
    }

    public function test_panel_stylesheet_is_linked_and_exists(): void
    {
        $this->assertFileExists(public_path('css/aduu-panel.css'));
        $this->actingAs($this->viewer())->get('/admin')->assertOk()->assertSee('css/aduu-panel.css', false);
    }
}
