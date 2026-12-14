<?php

namespace Tests\Feature;

use App\Filament\Pages\RecallQuery;
use App\Filament\Resources\Batches\Pages\CreateBatch;
use App\Filament\Resources\Batches\Pages\EditBatch;
use App\Filament\Resources\Batches\Pages\ListBatches;
use App\Filament\Resources\Employees\Pages\CreateEmployee;
use App\Filament\Resources\Employees\Pages\EditEmployee;
use App\Filament\Resources\Products\Pages\CreateProduct;
use App\Filament\Resources\Products\Pages\EditProduct;
use App\Filament\Resources\Products\Pages\ListProducts;
use App\Filament\Resources\StockMovements\Pages\CreateStockMovement;
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Models\Batch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockMovementService;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Drives the real Filament pages through Livewire: form state in, database out.
 */
class PanelFormsTest extends TestCase
{
    use RefreshDatabase;

    private function product(int $unbatched = 20, float $price = 150): Product
    {
        return Product::factory()->create(['quantity' => $unbatched, 'price' => $price]);
    }

    private function lot(Product $product, string $lot, int $qty, ?string $expiry = null): Batch
    {
        return app(StockMovementService::class)->createBatch(
            ['product_id' => $product->id, 'lot_number' => $lot, 'quantity' => $qty, 'expiry_date' => $expiry]
        );
    }

    // --- Movements & Sales create page --------------------------------------

    public function test_storekeeper_records_a_sale_through_the_create_page(): void
    {
        $user = $this->storekeeper();
        $product = $this->product(20, 150);
        $customer = Customer::factory()->create();

        Livewire::actingAs($user)->test(CreateStockMovement::class)
            ->fillForm([
                'product_id'    => $product->id,
                'movement_type' => 'removal',
                'customer_id'   => $customer->id,
                'quantity'      => '1,5',   // malformed on purpose first
            ])
            ->call('create')
            ->assertHasFormErrors(['quantity']);
        $this->assertSame(20, $product->fresh()->quantity);

        Livewire::actingAs($user)->test(CreateStockMovement::class)
            ->fillForm([
                'product_id'    => $product->id,
                'movement_type' => 'removal',
                'customer_id'   => $customer->id,
                'quantity'      => '5',
                'unit_price'    => '1,200.50',
                'note'          => 'Invoice 42',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $sale = StockMovement::where('type', 'removal')->sole();
        $this->assertSame(15, $product->fresh()->quantity);
        $this->assertSame(
            [$product->id, $user->id, $customer->id, 20, 15, -5, '1200.50', '6002.50', 'Invoice 42'],
            [$sale->product_id, $sale->user_id, $sale->customer_id, $sale->quantity_before, $sale->quantity_after,
                $sale->quantity_change, $sale->unit_price, $sale->total_price, $sale->note],
        );
    }

    public function test_a_sale_without_a_typed_price_uses_the_product_price_and_fefo(): void
    {
        $product = $this->product(0, 80);
        $late = $this->lot($product, 'LATE', 5, now()->addYear()->toDateString());
        $early = $this->lot($product, 'EARLY', 5, now()->addMonth()->toDateString());

        Livewire::actingAs($this->storekeeper())->test(CreateStockMovement::class)
            ->fillForm(['product_id' => $product->id, 'movement_type' => 'removal', 'quantity' => '7', 'unit_price' => null])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame([3, 0], [$late->fresh()->quantity, $early->fresh()->quantity]);
        $rows = StockMovement::where('type', 'removal')->orderBy('id')->get();
        $this->assertSame([[$early->id, -5, '400.00'], [$late->id, -2, '160.00']],
            $rows->map(fn ($m) => [$m->batch_id, $m->quantity_change, $m->total_price])->all());
    }

    public function test_overselling_shows_an_error_on_the_form_and_changes_nothing(): void
    {
        $product = $this->product(3);
        $ledger = StockMovement::count();

        Livewire::actingAs($this->storekeeper())->test(CreateStockMovement::class)
            ->fillForm(['product_id' => $product->id, 'movement_type' => 'removal', 'quantity' => '4'])
            ->call('create')
            ->assertHasFormErrors(['quantity']);

        $this->assertSame(3, $product->fresh()->quantity);
        $this->assertSame($ledger, StockMovement::count());
    }

    public function test_restock_and_set_through_the_create_page(): void
    {
        $user = $this->admin();
        $product = $this->product(10);
        $lot = $this->lot($product, 'A', 5);

        Livewire::actingAs($user)->test(CreateStockMovement::class)
            ->fillForm(['product_id' => $product->id, 'movement_type' => 'addition', 'batch_id' => $lot->id, 'quantity' => '1,000'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame([1015, 1005], [$product->fresh()->quantity, $lot->fresh()->quantity]);

        Livewire::actingAs($user)->test(CreateStockMovement::class)
            ->fillForm(['product_id' => $product->id, 'movement_type' => 'set', 'quantity' => '1,004'])
            ->call('create')->assertHasFormErrors(['quantity']);   // below what the lot holds
        $this->assertSame(1015, $product->fresh()->quantity);

        Livewire::actingAs($user)->test(CreateStockMovement::class)
            ->fillForm(['product_id' => $product->id, 'movement_type' => 'set', 'quantity' => '1,005'])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame(1005, $product->fresh()->quantity);

        // An addition is never stored with a price or a customer.
        $this->assertSame(0, StockMovement::where('type', '!=', 'removal')->where(fn ($q) => $q->whereNotNull('unit_price')->orWhereNotNull('customer_id'))->count());
    }

    public function test_a_lot_of_another_product_cannot_be_submitted(): void
    {
        $product = $this->product(10);
        $foreign = $this->lot($this->product(0), 'FOREIGN', 9);

        Livewire::actingAs($this->storekeeper())->test(CreateStockMovement::class)
            ->fillForm(['product_id' => $product->id, 'movement_type' => 'removal', 'quantity' => '1'])
            ->set('data.batch_id', $foreign->id)
            ->call('create')
            ->assertHasFormErrors(['batch_id']);

        $this->assertSame([10, 9], [$product->fresh()->quantity, $foreign->fresh()->quantity]);
    }

    public function test_viewer_cannot_open_the_movement_create_page(): void
    {
        Livewire::actingAs($this->viewer())->test(CreateStockMovement::class)->assertForbidden();
    }

    // --- Product row action -------------------------------------------------

    public function test_storekeeper_sells_through_the_product_row_action(): void
    {
        $user = $this->storekeeper();
        $product = $this->product(20, 150);

        Livewire::actingAs($user)->test(ListProducts::class)
            ->assertTableActionVisible('adjust_stock', $product)
            ->callTableAction('adjust_stock', $product, data: ['movement_type' => 'removal', 'quantity' => '21'])
            ->assertHasTableActionErrors(['quantity']);
        $this->assertSame(20, $product->fresh()->quantity);

        Livewire::actingAs($user)->test(ListProducts::class)
            ->callTableAction('adjust_stock', $product, data: ['movement_type' => 'removal', 'quantity' => '4', 'unit_price' => '100'])
            ->assertHasNoTableActionErrors();

        $sale = StockMovement::where('type', 'removal')->sole();
        $this->assertSame(16, $product->fresh()->quantity);
        $this->assertSame([$user->id, -4, '100.00', '400.00'], [$sale->user_id, $sale->quantity_change, $sale->unit_price, $sale->total_price]);
    }

    public function test_row_action_defaults_the_price_to_the_product_price(): void
    {
        $product = $this->product(20, 1250.5);

        Livewire::actingAs($this->storekeeper())->test(ListProducts::class)
            ->callTableAction('adjust_stock', $product, data: ['movement_type' => 'removal', 'quantity' => '2'])
            ->assertHasNoTableActionErrors();

        $sale = StockMovement::where('type', 'removal')->sole();
        $this->assertSame(['1250.50', '2501.00'], [$sale->unit_price, $sale->total_price]);
    }

    public function test_viewer_has_no_stock_action_edit_or_delete_on_products(): void
    {
        $product = $this->product(20);

        Livewire::actingAs($this->viewer())->test(ListProducts::class)
            ->assertTableActionHidden('adjust_stock', $product)
            ->assertTableActionHidden('edit', $product)
            ->assertTableBulkActionHidden('delete');

        $this->assertSame(20, $product->fresh()->quantity);
    }

    // --- Products -----------------------------------------------------------

    public function test_creating_a_product_records_the_opening_quantity_and_editing_cannot_change_it(): void
    {
        $user = $this->storekeeper();

        Livewire::actingAs($user)->test(CreateProduct::class)
            ->fillForm(['product_name' => 'Dialyzer F8', 'type' => 'Dialysis consumables', 'quantity' => '1,250', 'price' => '2,499.99'])
            ->call('create')
            ->assertHasNoFormErrors();

        $product = Product::sole();
        $this->assertSame([1250, '2499.99', '', $user->id], [$product->quantity, $product->price, $product->brand, $product->created_by]);
        $this->assertSame(['initial', 1250], [StockMovement::sole()->type, StockMovement::sole()->quantity_change]);

        // Edit: quantity is locked, even when the request is tampered with.
        Livewire::actingAs($user)->test(EditProduct::class, ['record' => $product->id])
            ->fillForm(['product_name' => 'Dialyzer F8 HPS', 'price' => '2,600'])
            ->set('data.quantity', '9')
            ->call('save')
            ->assertHasNoFormErrors();

        $product->refresh();
        $this->assertSame(['Dialyzer F8 HPS', '2600.00', 1250], [$product->product_name, $product->price, $product->quantity]);
        $this->assertSame(1, StockMovement::count());
    }

    public function test_only_admin_can_delete_products(): void
    {
        $product = $this->product(0);

        Livewire::actingAs($this->storekeeper())->test(EditProduct::class, ['record' => $product->id])
            ->assertActionHidden(DeleteAction::class);
        Livewire::actingAs($this->storekeeper())->test(ListProducts::class)
            ->assertTableBulkActionHidden('delete');

        Livewire::actingAs($this->admin())->test(EditProduct::class, ['record' => $product->id])
            ->callAction(DeleteAction::class);
        $this->assertSoftDeleted($product);
    }

    // --- Batches ------------------------------------------------------------

    public function test_creating_a_batch_as_new_stock_and_as_already_counted(): void
    {
        $user = $this->storekeeper();
        $product = $this->product(10);

        Livewire::actingAs($user)->test(CreateBatch::class)
            ->fillForm(['product_id' => $product->id, 'lot_number' => 'NEW-1', 'quantity' => '1,000', 'landed_cost' => '12.5',
                'expiry_date' => '2030-06-30', 'stock_mode' => StockMovementService::BATCH_NEW_STOCK])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame([1010, 10, ['NEW-1' => 1000]], $this->stockState($product));
        $this->assertSame($user->id, Batch::firstWhere('lot_number', 'NEW-1')->created_by);

        Livewire::actingAs($user)->test(CreateBatch::class)
            ->fillForm(['product_id' => $product->id, 'lot_number' => 'OLD-1', 'quantity' => '11', 'stock_mode' => StockMovementService::BATCH_ALREADY_COUNTED])
            ->call('create')->assertHasFormErrors(['quantity']);   // only 10 are unassigned
        $this->assertNull(Batch::firstWhere('lot_number', 'OLD-1'));

        Livewire::actingAs($user)->test(CreateBatch::class)
            ->fillForm(['product_id' => $product->id, 'lot_number' => 'OLD-1', 'quantity' => '10', 'stock_mode' => StockMovementService::BATCH_ALREADY_COUNTED])
            ->call('create')->assertHasNoFormErrors();
        $this->assertSame([1010, 0, ['NEW-1' => 1000, 'OLD-1' => 10]], $this->stockState($product));

        Livewire::actingAs($user)->test(CreateBatch::class)
            ->fillForm(['product_id' => $product->id, 'lot_number' => 'NEW-1', 'quantity' => '5', 'stock_mode' => StockMovementService::BATCH_NEW_STOCK])
            ->call('create')->assertHasFormErrors(['lot_number']);
        $this->assertSame(1010, $product->fresh()->quantity);
    }

    public function test_editing_a_batch_cannot_change_its_quantity_or_product(): void
    {
        $product = $this->product(0);
        $other = $this->product(0);
        $lot = $this->lot($product, 'A', 10);

        Livewire::actingAs($this->storekeeper())->test(EditBatch::class, ['record' => $lot->id])
            ->fillForm(['supplier' => 'ACME'])
            ->set('data.quantity', '999')
            ->set('data.product_id', $other->id)
            ->call('save')
            ->assertHasNoFormErrors();

        $lot->refresh();
        $this->assertSame(['ACME', 10, $product->id], [$lot->supplier, $lot->quantity, $lot->product_id]);
        $this->assertSame(10, $product->fresh()->quantity);
    }

    public function test_a_lot_with_stock_cannot_be_deleted_and_only_admin_may_delete_an_empty_one(): void
    {
        $product = $this->product(0);
        $lot = $this->lot($product, 'A', 10);

        Livewire::actingAs($this->storekeeper())->test(EditBatch::class, ['record' => $lot->id])
            ->assertActionHidden(DeleteAction::class);

        Livewire::actingAs($this->admin())->test(EditBatch::class, ['record' => $lot->id])
            ->callAction(DeleteAction::class);
        $this->assertNotSoftDeleted($lot);
        $this->assertSame(10, $product->fresh()->quantity);

        app(StockMovementService::class)->recordMovement($product, 'removal', 10, batchId: $lot->id);
        Livewire::actingAs($this->admin())->test(EditBatch::class, ['record' => $lot->id])
            ->callAction(DeleteAction::class);
        $this->assertSoftDeleted($lot);
    }

    public function test_csv_import_is_offered_to_stock_managers_only(): void
    {
        Livewire::actingAs($this->storekeeper())->test(ListBatches::class)->assertActionVisible('import');
        Livewire::actingAs($this->viewer())->test(ListBatches::class)->assertActionHidden('import')->assertActionHidden('create');
    }

    // --- Movements list -----------------------------------------------------

    public function test_only_admin_can_remove_a_movement_and_removing_reverts_stock(): void
    {
        $product = $this->product(20);
        $sale = app(StockMovementService::class)->recordMovement($product, 'removal', 5);

        foreach ([$this->storekeeper(), $this->viewer()] as $user) {
            Livewire::actingAs($user)->test(ListStockMovements::class)
                ->assertTableActionHidden('delete', $sale)
                ->assertTableBulkActionHidden('delete');
        }
        $this->assertSame(15, $product->fresh()->quantity);

        Livewire::actingAs($this->admin())->test(ListStockMovements::class)
            ->callTableAction('delete', $sale);

        $this->assertDatabaseMissing('stock_movements', ['id' => $sale->id]);
        $this->assertSame(20, $product->fresh()->quantity);
    }

    public function test_admin_bulk_remove_reverts_every_selected_movement(): void
    {
        $product = $this->product(5);
        $lot = $this->lot($product, 'A', 5, now()->addMonth()->toDateString());
        $rows = app(StockMovementService::class)->recordMovements($product, 'removal', 8);

        Livewire::actingAs($this->admin())->test(ListStockMovements::class)
            ->callTableBulkAction('delete', $rows);

        $this->assertSame([10, 5, ['A' => 5]], $this->stockState($product));
        $this->assertSame(0, StockMovement::where('type', 'removal')->count());
    }

    // --- Employees ----------------------------------------------------------

    public function test_admin_creates_an_employee_with_a_role(): void
    {
        Livewire::actingAs($this->admin())->test(CreateEmployee::class)
            ->fillForm(['name' => 'New Viewer', 'email' => 'viewer@example.com', 'password' => 'a-long-password', 'role' => 'viewer', 'is_active' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $user = User::firstWhere('email', 'viewer@example.com');
        $this->assertSame(['viewer', true], [$user->role, $user->is_active]);
        $this->assertTrue(Hash::check('a-long-password', $user->password));

        Livewire::actingAs($this->admin())->test(CreateEmployee::class)
            ->fillForm(['name' => 'X', 'email' => 'x@example.com', 'password' => 'a-long-password', 'role' => 'owner'])
            ->call('create')
            ->assertHasFormErrors(['role']);
        $this->assertNull(User::firstWhere('email', 'x@example.com'));
    }

    public function test_admin_changes_role_and_deactivates_another_user_without_touching_the_password(): void
    {
        $target = User::factory()->create(['password' => 'original-password']);
        $hash = $target->password;

        Livewire::actingAs($this->admin())->test(EditEmployee::class, ['record' => $target->id])
            ->fillForm(['role' => 'viewer', 'is_active' => false, 'password' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $target->refresh();
        $this->assertSame(['viewer', false, $hash], [$target->role, $target->is_active, $target->password]);
    }

    public function test_admin_cannot_demote_or_deactivate_themself(): void
    {
        $admin = $this->admin();

        Livewire::actingAs($admin)->test(EditEmployee::class, ['record' => $admin->id])
            ->fillForm(['name' => 'Renamed Admin'])
            ->set('data.role', 'viewer')
            ->set('data.is_active', false)
            ->call('save')
            ->assertHasNoFormErrors();

        $admin->refresh();
        $this->assertSame(['Renamed Admin', 'admin', true], [$admin->name, $admin->role, $admin->is_active]);
    }

    public function test_non_admins_cannot_reach_employee_pages_through_livewire(): void
    {
        $target = User::factory()->create();

        foreach ([$this->storekeeper(), $this->viewer()] as $user) {
            Livewire::actingAs($user)->test(CreateEmployee::class)->assertForbidden();
            Livewire::actingAs($user)->test(EditEmployee::class, ['record' => $target->id])->assertForbidden();
            // Not even their own account (that is what /admin/profile is for).
            Livewire::actingAs($user)->test(EditEmployee::class, ['record' => $user->id])->assertForbidden();
        }
    }

    public function test_profile_page_cannot_be_used_to_change_role(): void
    {
        $viewer = $this->viewer();

        Livewire::actingAs($viewer)->test(\Filament\Auth\Pages\EditProfile::class)
            ->fillForm(['name' => 'Still A Viewer'])
            ->set('data.role', 'admin')
            ->set('data.is_active', true)
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['Still A Viewer', 'viewer'], [$viewer->fresh()->name, $viewer->fresh()->role]);
    }

    // --- Recall -------------------------------------------------------------

    public function test_recall_query_lists_who_received_a_lot_per_product(): void
    {
        $service = app(StockMovementService::class);
        $hospital = Customer::factory()->create(['name' => 'Black Lion Hospital']);
        $clinic = Customer::factory()->create(['name' => 'Bole Clinic']);
        $bystander = Customer::factory()->create(['name' => 'Unrelated Pharmacy']);

        $product = Product::factory()->create(['product_name' => 'Recalled Dialyzer']);
        $lot = $this->lot($product, 'RC-77', 50);
        $otherLot = $this->lot($product, 'SAFE-1', 50);
        // Same lot number on a different product must be reported separately.
        $twin = Product::factory()->create(['product_name' => 'Twin Product']);
        $this->lot($twin, 'RC-77', 5);

        $service->recordMovement($product, 'removal', 10, batchId: $lot->id, customerId: $hospital->id);
        $service->recordMovement($product, 'removal', 4, batchId: $lot->id, customerId: $hospital->id);
        $service->recordMovement($product, 'removal', 6, batchId: $lot->id, customerId: $clinic->id);
        $service->recordMovement($product, 'removal', 7, batchId: $otherLot->id, customerId: $bystander->id);
        $service->recordMovement($product, 'addition', 3, batchId: $lot->id);
        $hospital->delete(); // an archived customer must still be named in a recall

        $page = Livewire::actingAs($this->viewer())->test(RecallQuery::class)
            ->set('lotNumber', '  RC-77 ')
            ->call('search')
            ->assertHasNoErrors()
            ->assertSee('Recalled Dialyzer')
            ->assertSee('Twin Product')
            ->assertSee('Black Lion Hospital')
            ->assertSee('Bole Clinic')
            ->assertDontSee('Unrelated Pharmacy');

        $results = $page->instance()->getResults();
        $main = $results->first(fn ($r) => $r['batch']->id === $lot->id);

        $this->assertCount(2, $results);
        $this->assertSame([20, 3, 33], [$main['total_dispatched'], $main['movement_count'], $main['quantity_remaining']]);
        $this->assertSame(
            ['Black Lion Hospital' => 14, 'Bole Clinic' => 6],
            $main['recipients']->mapWithKeys(fn ($r) => [$r['customer']->name => $r['quantity']])->all(),
        );
        $this->assertSame(0, $results->first(fn ($r) => $r['product']->id === $twin->id)['total_dispatched']);
    }

    public function test_recall_query_requires_a_lot_number_and_handles_unknown_lots(): void
    {
        Livewire::actingAs($this->viewer())->test(RecallQuery::class)
            ->set('lotNumber', '   ')->call('search')->assertHasErrors('lotNumber');

        $page = Livewire::actingAs($this->viewer())->test(RecallQuery::class)
            ->set('lotNumber', "nope' OR 1=1 --")->call('search')->assertOk();
        $this->assertCount(0, $page->instance()->getResults());
    }
}
