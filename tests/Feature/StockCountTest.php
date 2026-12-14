<?php

namespace Tests\Feature;

use App\Filament\Pages\StockCount;
use App\Models\Batch;
use App\Models\Product;
use App\Models\StockCountItem;
use App\Models\StockCountSession;
use App\Models\StockMovement;
use App\Services\StockMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StockCountTest extends TestCase
{
    use RefreshDatabase;

    private Product $lotted;   // 4 unbatched + lot A 10 + lot EMPTY 0
    private Product $loose;    // 7, no lots
    private Batch $lotA;

    protected function setUp(): void
    {
        parent::setUp();

        $service = app(StockMovementService::class);
        $this->lotted = Product::factory()->create(['product_name' => 'Lotted', 'quantity' => 4]);
        $this->loose = Product::factory()->create(['product_name' => 'Loose', 'quantity' => 7]);
        $this->lotA = $service->createBatch(['product_id' => $this->lotted->id, 'lot_number' => 'A', 'quantity' => 10, 'expiry_date' => now()->addYear()->toDateString()]);
        $service->createBatch(['product_id' => $this->lotted->id, 'lot_number' => 'EMPTY', 'quantity' => 0]);
    }

    private function start(?\App\Models\User $user = null, string $name = 'December count')
    {
        return Livewire::actingAs($user ?? $this->storekeeper())
            ->test(StockCount::class)
            ->set('newSessionName', $name)
            ->call('startNewSession');
    }

    private function item(?int $batchId, int $productId): StockCountItem
    {
        return StockCountItem::where('product_id', $productId)
            ->when($batchId, fn ($q) => $q->where('batch_id', $batchId), fn ($q) => $q->whereNull('batch_id'))
            ->sole();
    }

    public function test_starting_a_count_creates_a_line_per_stocked_lot_and_an_unbatched_line_per_product(): void
    {
        $deleted = Product::factory()->create(['quantity' => 3]);
        $deleted->delete();
        $user = $this->storekeeper();

        $page = $this->start($user)->assertHasNoErrors();

        $session = StockCountSession::sole();
        $this->assertSame(['December count', 'in_progress', $user->id], [$session->name, $session->status, $session->created_by]);
        $page->assertSet('activeSessionId', $session->id);

        $lines = StockCountItem::orderBy('id')->get()
            ->map(fn ($i) => [$i->product_id, $i->batch_id, $i->system_quantity, $i->counted_quantity])
            ->all();

        $this->assertEqualsCanonicalizing([
            [$this->lotted->id, $this->lotA->id, 10, null],
            [$this->lotted->id, null, 4, null],   // unbatched part of a product that has lots
            [$this->loose->id, null, 7, null],    // product with no lots at all
        ], $lines, 'empty lots and deleted products get no line');
    }

    public function test_a_second_count_cannot_be_started_while_one_is_in_progress(): void
    {
        $this->start();

        $this->start($this->admin(), 'Second')->assertHasErrors('newSessionName');

        $this->assertSame(1, StockCountSession::count());
        $this->assertSame(3, StockCountItem::count());
    }

    public function test_a_new_count_can_be_started_after_the_previous_one_is_cancelled_or_completed(): void
    {
        $page = $this->start();
        $page->call('cancelSession', StockCountSession::sole()->id);

        $this->start(name: 'Second')->assertHasNoErrors();
        $second = StockCountSession::where('name', 'Second')->sole();
        Livewire::actingAs($this->storekeeper())->test(StockCount::class)->call('completeSession', $second->id);

        $this->start(name: 'Third')->assertHasNoErrors();
        $this->assertSame(['cancelled', 'completed', 'in_progress'], StockCountSession::orderBy('id')->pluck('status')->all());
    }

    public function test_session_name_is_required(): void
    {
        $this->start(name: ' ')->assertHasErrors('newSessionName');
        $this->assertSame(0, StockCountSession::count());
    }

    public function test_save_count_stores_the_count_and_validates_input(): void
    {
        $page = $this->start();
        $line = $this->item($this->lotA->id, $this->lotted->id);

        $page->call('saveCount', $line->id, '1,008', '  two boxes damaged ')->assertHasNoErrors();
        $line->refresh();
        $this->assertSame([1008, 998, 'two boxes damaged'], [$line->counted_quantity, $line->discrepancy, $line->note]);
        $this->assertSame('over', $line->status);

        foreach (['-1', '1.5', 'abc', '1e3', (string) (StockMovementService::MAX_QUANTITY + 1)] as $bad) {
            $page->call('saveCount', $line->id, $bad)->assertHasErrors("count.{$line->id}");
            $this->assertSame(1008, $line->fresh()->counted_quantity, "[{$bad}] must not overwrite the saved count");
        }
        $page->call('saveCount', $line->id, '5', str_repeat('x', 256))->assertHasErrors("note.{$line->id}");

        // Zero is a real count; blank clears it.
        $page->call('saveCount', $line->id, '0')->assertHasNoErrors();
        $this->assertSame([0, -10, 'short'], [$line->fresh()->counted_quantity, $line->fresh()->discrepancy, $line->fresh()->status]);
        $page->call('saveCount', $line->id, '')->assertHasNoErrors();
        $this->assertNull($line->fresh()->counted_quantity);
        $this->assertSame('uncounted', $line->fresh()->status);

        // Saving counts never moves stock.
        $this->assertSame(14, $this->lotted->fresh()->quantity);
    }

    public function test_completing_posts_the_differences_and_leaves_uncounted_lines_alone(): void
    {
        $user = $this->storekeeper();
        $page = $this->start($user);
        $session = StockCountSession::sole();
        $ledger = StockMovement::count();

        $page->call('saveCount', $this->item($this->lotA->id, $this->lotted->id)->id, 8)        // lot short by 2
            ->call('saveCount', $this->item(null, $this->lotted->id)->id, 5, 'found one')      // unbatched over by 1
            ->call('completeSession', $session->id);                                             // Loose left blank

        $this->assertSame([13, 5, ['A' => 8, 'EMPTY' => 0]], $this->stockState($this->lotted));
        $this->assertSame(7, $this->loose->fresh()->quantity);
        $this->assertStockInvariant($this->lotted);

        $posted = StockMovement::where('id', '>', StockMovement::orderBy('id')->skip($ledger - 1)->value('id'))->orderBy('id')->get();
        $this->assertCount(2, $posted);
        $this->assertEqualsCanonicalizing([[$this->lotA->id, -2], [null, 1]], $posted->map(fn ($m) => [$m->batch_id, $m->quantity_change])->all());
        $this->assertSame(['adjustment'], $posted->pluck('type')->unique()->all());
        $this->assertSame([$user->id], $posted->pluck('user_id')->unique()->all());
        $this->assertStringContainsString('December count', $posted[0]->note);
        $this->assertStringContainsString('found one', $posted->firstWhere('batch_id', null)->note);

        $session->refresh();
        $this->assertSame(['completed', null, $user->id], [$session->status, $session->active_slot, $session->completed_by]);
        $this->assertNotNull($session->completed_at);
    }

    public function test_a_sale_between_snapshot_and_completion_is_not_undone_by_the_count(): void
    {
        $page = $this->start();
        $session = StockCountSession::sole();
        $service = app(StockMovementService::class);

        // After the snapshot (lot A = 10, loose = 7): 3 are sold from lot A and 2 loose units.
        $service->recordMovement($this->lotted, 'removal', 3, batchId: $this->lotA->id);
        $service->recordMovement($this->loose, 'removal', 2);

        // The counter then counts what is physically there: 7 in lot A (correct), 4 loose (1 missing).
        $lotLine = $this->item($this->lotA->id, $this->lotted->id);
        $looseLine = $this->item(null, $this->loose->id);
        $page->call('saveCount', $lotLine->id, 7)
            ->call('saveCount', $looseLine->id, 4)
            ->call('completeSession', $session->id);

        // Final stock equals what was counted — not counted minus the stale snapshot difference.
        $this->assertSame([11, 4, ['A' => 7, 'EMPTY' => 0]], $this->stockState($this->lotted));
        $this->assertSame(4, $this->loose->fresh()->quantity);

        // Lot A matched the live quantity: no adjustment row. Loose: exactly −1.
        $this->assertSame(0, StockMovement::where('batch_id', $this->lotA->id)->where('type', 'adjustment')->count());
        $this->assertSame([-1], StockMovement::where('product_id', $this->loose->id)->where('type', 'adjustment')->pluck('quantity_change')->all());

        // The line records what was actually posted.
        $this->assertSame([7, 0], [$lotLine->fresh()->system_quantity, $lotLine->fresh()->discrepancy]);
        $this->assertSame([5, -1], [$looseLine->fresh()->system_quantity, $looseLine->fresh()->discrepancy]);
    }

    public function test_completing_twice_posts_only_once(): void
    {
        $page = $this->start();
        $session = StockCountSession::sole();
        $page->call('saveCount', $this->item(null, $this->loose->id)->id, 10)
            ->call('completeSession', $session->id);
        $this->assertSame(10, $this->loose->fresh()->quantity);
        $ledger = StockMovement::count();

        // Stock moves afterwards; a repeated "complete" (double click, second tab,
        // another user) must not re-apply the old count.
        app(StockMovementService::class)->recordMovement($this->loose, 'removal', 4);
        $page->call('completeSession', $session->id);
        Livewire::actingAs($this->admin())->test(StockCount::class)->call('completeSession', $session->id);

        $this->assertSame(6, $this->loose->fresh()->quantity);
        $this->assertSame($ledger + 1, StockMovement::count());
    }

    public function test_cancel_has_no_stock_effect_and_closes_the_session_for_good(): void
    {
        $page = $this->start();
        $session = StockCountSession::sole();
        $line = $this->item(null, $this->loose->id);
        $page->call('saveCount', $line->id, 0);
        $ledger = StockMovement::count();

        $page->call('cancelSession', $session->id)->assertSet('activeSessionId', null);

        $this->assertSame(['cancelled', null], [$session->fresh()->status, $session->fresh()->active_slot]);

        // A cancelled count can be neither completed nor edited.
        $page->call('completeSession', $session->id)
            ->call('saveCount', $line->id, 99);

        $this->assertSame('cancelled', $session->fresh()->status);
        $this->assertSame(0, $line->fresh()->counted_quantity);
        $this->assertSame(7, $this->loose->fresh()->quantity);
        $this->assertSame($ledger, StockMovement::count());
    }

    public function test_a_lot_or_product_removed_during_the_count_is_skipped_without_failing_the_rest(): void
    {
        $page = $this->start();
        $session = StockCountSession::sole();
        $service = app(StockMovementService::class);

        $page->call('saveCount', $this->item($this->lotA->id, $this->lotted->id)->id, 10)
            ->call('saveCount', $this->item(null, $this->loose->id)->id, 3);

        // Lot A is sold out and archived mid-count.
        $service->recordMovement($this->lotted, 'removal', 10, batchId: $this->lotA->id);
        $this->lotA->fresh()->delete();

        $page->call('completeSession', $session->id);

        $this->assertSame('completed', $session->fresh()->status);
        $this->assertSame(3, $this->loose->fresh()->quantity);
        $this->assertSame(4, $this->lotted->fresh()->quantity, 'the archived lot must not be resurrected by the count');
        $this->assertSame(0, Batch::withTrashed()->find($this->lotA->id)->quantity);
    }

    public function test_viewer_can_open_the_page_but_cannot_start_count_complete_or_cancel(): void
    {
        $viewer = $this->viewer();

        Livewire::actingAs($viewer)->test(StockCount::class)
            ->assertOk()
            ->set('newSessionName', 'Sneaky')
            ->call('startNewSession')
            ->assertForbidden();
        $this->assertSame(0, StockCountSession::count());

        $this->start();
        $session = StockCountSession::sole();
        $line = $this->item(null, $this->loose->id);
        $line->update(['counted_quantity' => 0, 'discrepancy' => -7]);

        Livewire::actingAs($viewer)->test(StockCount::class)->call('saveCount', $line->id, 5)->assertForbidden();
        Livewire::actingAs($viewer)->test(StockCount::class)->call('completeSession', $session->id)->assertForbidden();
        Livewire::actingAs($viewer)->test(StockCount::class)->call('cancelSession', $session->id)->assertForbidden();

        $this->assertSame('in_progress', $session->fresh()->status);
        $this->assertSame(0, $line->fresh()->counted_quantity);
        $this->assertSame(7, $this->loose->fresh()->quantity);

        // Read-only: opening the sheet renders for a viewer.
        Livewire::actingAs($viewer)->test(StockCount::class)->call('openSession', $session->id)->assertOk()->assertSee('Lotted');
    }

    public function test_a_deactivated_storekeeper_cannot_change_a_count(): void
    {
        $user = $this->storekeeper();
        $this->start($user);
        $user->forceFill(['is_active' => false])->save();

        Livewire::actingAs($user->fresh())->test(StockCount::class)
            ->call('cancelSession', StockCountSession::sole()->id)
            ->assertForbidden();

        $this->assertSame('in_progress', StockCountSession::sole()->status);
    }

    public function test_the_open_sheet_renders_with_lines_and_after_completion(): void
    {
        $page = $this->start();
        $session = StockCountSession::sole();

        $page->assertOk()->assertSee('Lotted')->assertSee('Loose')->assertSee('December count');

        $page->call('saveCount', $this->item(null, $this->loose->id)->id, 9)
            ->call('completeSession', $session->id)
            ->call('openSession', $session->id)
            ->assertOk()
            ->assertSee('Loose');
    }
}
