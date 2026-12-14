<?php

namespace App\Filament\Pages;

use App\Models\Batch;
use App\Models\StockMovement;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

/**
 * Recall lookup: who received stock from a given lot number.
 *
 * A lot number is unique per product, not globally, so a search can match
 * several lots (one per product). Results are grouped per lot; archived lots,
 * products and customers are included because a recall must still find them.
 */
class RecallQuery extends Page
{
    /** Most lots returned for one lot number. */
    public const MAX_LOTS = 25;

    /** Dispatch rows loaded per lot per "page". */
    public const PER_LOT = 100;

    protected static ?string $navigationLabel = 'Recall lookup';

    protected static ?string $title = 'Recall lookup';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-magnifying-glass-circle';

    protected static string|UnitEnum|null $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.recall-query';

    public string $lotNumber = '';
    public bool $searched = false;

    /** How many dispatch rows to show per lot; raised by showMore(). */
    public int $perLot = self::PER_LOT;

    public static function canAccess(): bool
    {
        return Auth::check();
    }

    public function search(): void
    {
        $this->lotNumber = trim($this->lotNumber);

        $this->validate([
            'lotNumber' => 'required|string|min:1|max:255',
        ]);

        $this->perLot = self::PER_LOT;
        $this->searched = true;
    }

    public function showMore(): void
    {
        $this->perLot = min($this->perLot + self::PER_LOT, 5000);
    }

    /**
     * One entry per matching lot (i.e. per product), newest lot first.
     *
     * @return Collection<int, array{
     *     batch: Batch,
     *     product: \App\Models\Product|null,
     *     is_archived: bool,
     *     is_expired: bool,
     *     quantity_remaining: int,
     *     total_dispatched: int,
     *     movement_count: int,
     *     recipients: Collection<int, array{customer: \App\Models\Customer|null, quantity: int, movement_count: int, last_dispatched_at: \Illuminate\Support\Carbon|null}>,
     *     movements: Collection<int, StockMovement>,
     *     has_more: bool,
     * }>
     */
    public function getResults(): Collection
    {
        if (! $this->searched || trim($this->lotNumber) === '') {
            return collect();
        }

        $batches = Batch::withTrashed()
            ->with(['product' => fn ($q) => $q->withTrashed()])
            ->where('lot_number', trim($this->lotNumber))
            ->orderByDesc('id')
            ->limit(self::MAX_LOTS)
            ->get();

        return $batches->map(function (Batch $batch): array {
            $dispatches = fn () => StockMovement::query()
                ->where('batch_id', $batch->id)
                ->where('type', 'removal');

            // Totals come from the database, so they stay exact even when the
            // row list below is capped.
            $recipients = $dispatches()
                ->selectRaw('customer_id, SUM(ABS(quantity_change)) as qty, COUNT(*) as cnt, MAX(created_at) as last_at')
                ->groupBy('customer_id')
                ->with(['customer' => fn ($q) => $q->withTrashed()])
                ->orderByDesc('qty')
                ->get()
                ->map(fn (StockMovement $row): array => [
                    'customer'           => $row->customer,
                    'quantity'           => (int) $row->qty,
                    'movement_count'     => (int) $row->cnt,
                    'last_dispatched_at' => $row->last_at ? \Illuminate\Support\Carbon::parse($row->last_at) : null,
                ])
                ->values();

            $movements = $dispatches()
                ->with(['customer' => fn ($q) => $q->withTrashed(), 'user'])
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->limit($this->perLot + 1)
                ->get();

            $hasMore = $movements->count() > $this->perLot;

            $movements = $movements->take($this->perLot)->values();
            // Rows already know their lot and product: no extra queries in the view.
            $movements->each(function (StockMovement $m) use ($batch): void {
                $m->setRelation('batch', $batch);
                $m->setRelation('product', $batch->product);
            });

            return [
                'batch'              => $batch,
                'product'            => $batch->product,
                'is_archived'        => $batch->trashed(),
                'is_expired'         => $batch->isExpired(),
                'quantity_remaining' => (int) $batch->quantity,
                'total_dispatched'   => (int) $recipients->sum('quantity'),
                'movement_count'     => (int) $recipients->sum('movement_count'),
                'recipients'         => $recipients,
                'movements'          => $movements,
                'has_more'           => $hasMore,
            ];
        })->values();
    }

    /**
     * Flat list of dispatch rows across all matching lots (newest first),
     * each with batch, product, customer and user loaded. Kept for the
     * existing view; prefer getResults(), which separates products.
     *
     * @return Collection<int, StockMovement>
     */
    public function getMovements(): Collection
    {
        return $this->getResults()
            ->flatMap(fn (array $group) => $group['movements'])
            ->sortByDesc(fn (StockMovement $m) => [$m->created_at?->getTimestamp(), $m->id])
            ->values();
    }
}
