<?php

namespace App\Filament\Pages;

use App\Models\Batch;
use App\Models\Product;
use App\Models\StockCountItem;
use App\Models\StockCountSession;
use App\Services\StockMovementService;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Physical stock count.
 *
 * A session has one line per lot that holds stock, plus one line per product
 * for its stock that is not in any lot ("unbatched"; batch_id = null) — so
 * products without lots are counted too.
 *
 * `system_quantity` / `discrepancy` on a line are a snapshot for display while
 * counting. Completing a session posts `counted − LIVE quantity` at that
 * moment through StockMovementService and then stores what was actually
 * posted on the line. Lines left blank are not adjusted.
 */
class StockCount extends Page
{
    protected static ?string $navigationLabel = 'Stock count';

    protected static ?string $title = 'Stock count';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static string|UnitEnum|null $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.stock-count';

    public string $newSessionName = '';
    public bool $showNewSessionForm = false;
    public ?int $activeSessionId = null;

    /** Any signed-in user may view counts; changing them needs canManage(). */
    public static function canAccess(): bool
    {
        return Auth::check();
    }

    /** Whether the current user may start, fill in, complete or cancel a count. */
    public function canManage(): bool
    {
        return (bool) Auth::user()?->canManageStock();
    }

    /** The session currently in progress, if any (there is at most one). */
    public function getInProgressSession(): ?StockCountSession
    {
        return StockCountSession::where('status', StockCountSession::STATUS_IN_PROGRESS)
            ->orderByDesc('id')
            ->first();
    }

    public function getSessions(): Collection
    {
        return StockCountSession::with(['creator', 'completer'])
            ->withCount([
                'items',
                'items as counted_items_count' => fn ($q) => $q->whereNotNull('counted_quantity'),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get();
    }

    public function getActiveSession(): ?StockCountSession
    {
        if (! $this->activeSessionId) {
            return null;
        }

        $session = StockCountSession::with([
            'items' => fn ($q) => $q->orderBy('id'),
            'items.product',
            'items.batch',
        ])->find($this->activeSessionId);

        if (! $session) {
            return null;
        }

        // Live quantities, so the sheet can show what completing would post.
        $productIds = $session->items->pluck('product_id')->filter()->unique()->values();

        $batchSums = Batch::whereIn('product_id', $productIds)
            ->selectRaw('product_id, SUM(quantity) as qty')
            ->groupBy('product_id')
            ->pluck('qty', 'product_id');

        foreach ($session->items as $item) {
            $live = null;

            if ($session->isInProgress()) {
                if ($item->batch_id) {
                    $live = $item->batch && ! $item->batch->trashed() ? (int) $item->batch->quantity : null;
                } elseif ($item->product && ! $item->product->trashed()) {
                    $live = max(0, (int) $item->product->quantity - (int) ($batchSums[$item->product_id] ?? 0));
                }
            }

            // Not persisted: display-only values.
            $item->live_quantity = $live;
            $item->live_discrepancy = ($live !== null && $item->counted_quantity !== null)
                ? $item->counted_quantity - $live
                : null;
        }

        // Product A–Z; within a product its lots first (FEFO), then the
        // unbatched line.
        $session->setRelation('items', $session->items
            ->sortBy(fn (StockCountItem $i) => [
                mb_strtolower((string) $i->product?->product_name),
                (int) $i->product_id,
                $i->batch_id === null ? 1 : 0,
                $i->batch?->expiry_date === null ? 1 : 0,
                (string) $i->batch?->expiry_date?->toDateString(),
                $i->id,
            ])
            ->values());

        return $session;
    }

    public function startNewSession(): void
    {
        $this->authorizeManage();

        $this->validate(['newSessionName' => 'required|string|min:2|max:255']);

        try {
            $sessionId = DB::transaction(function (): int {
                // active_slot is UNIQUE: a second in-progress session fails
                // here even when two people click at the same moment.
                $session = StockCountSession::create([
                    'name'        => trim($this->newSessionName),
                    'status'      => StockCountSession::STATUS_IN_PROGRESS,
                    'active_slot' => 1,
                ]);

                $now = now();
                $rows = [];
                $batchSums = [];

                Batch::query()
                    ->whereHas('product')
                    ->orderBy('product_id')
                    ->fefo()
                    ->get(['id', 'product_id', 'quantity'])
                    ->each(function (Batch $batch) use (&$rows, &$batchSums, $session, $now): void {
                        $batchSums[$batch->product_id] = ($batchSums[$batch->product_id] ?? 0) + (int) $batch->quantity;

                        if ((int) $batch->quantity > 0) {
                            $rows[] = [
                                'session_id'      => $session->id,
                                'product_id'      => $batch->product_id,
                                'batch_id'        => $batch->id,
                                'system_quantity' => (int) $batch->quantity,
                                'created_at'      => $now,
                                'updated_at'      => $now,
                            ];
                        }
                    });

                // One line per product for the stock that is not in a lot.
                Product::query()
                    ->orderBy('product_name')
                    ->get(['id', 'quantity'])
                    ->each(function (Product $product) use (&$rows, $batchSums, $session, $now): void {
                        $rows[] = [
                            'session_id'      => $session->id,
                            'product_id'      => $product->id,
                            'batch_id'        => null,
                            'system_quantity' => max(0, (int) $product->quantity - ($batchSums[$product->id] ?? 0)),
                            'created_at'      => $now,
                            'updated_at'      => $now,
                        ];
                    });

                foreach (array_chunk($rows, 500) as $chunk) {
                    StockCountItem::insert($chunk);
                }

                return $session->id;
            });
        } catch (UniqueConstraintViolationException) {
            $open = $this->getInProgressSession();

            throw ValidationException::withMessages([
                'newSessionName' => 'A stock count is already in progress'
                    . ($open ? " (\"{$open->name}\")" : '')
                    . '. Complete or cancel it before starting a new one.',
            ]);
        }

        $this->activeSessionId    = $sessionId;
        $this->newSessionName     = '';
        $this->showNewSessionForm = false;
    }

    /**
     * Save one line. $countedQty null/'' clears the count for that line.
     * Validation errors are keyed "count.{itemId}" and "note.{itemId}".
     */
    public function saveCount(int $itemId, mixed $countedQty = null, mixed $note = null): void
    {
        $this->authorizeManage();

        if (is_string($countedQty)) {
            $countedQty = str_replace(',', '', trim($countedQty));
        }
        if ($countedQty === '') {
            $countedQty = null;
        }
        if (is_string($note) && trim($note) === '') {
            $note = null;
        }

        $validator = Validator::make(
            ['count' => [$itemId => $countedQty], 'note' => [$itemId => $note]],
            [
                "count.{$itemId}" => ['nullable', 'integer', 'min:0', 'max:' . StockMovementService::MAX_QUANTITY],
                "note.{$itemId}"  => ['nullable', 'string', 'max:255'],
            ],
            [],
            ["count.{$itemId}" => 'counted quantity', "note.{$itemId}" => 'note'],
        );

        if ($validator->fails()) {
            Notification::make()
                ->title('Count not saved')
                ->body($validator->errors()->first())
                ->danger()
                ->send();

            throw new ValidationException($validator);
        }

        $saved = DB::transaction(function () use ($itemId, $countedQty, $note): bool {
            $item = StockCountItem::find($itemId);
            if (! $item) {
                return false;
            }

            // Lock the session so a line cannot be changed while (or after)
            // the count is being completed or cancelled.
            $session = StockCountSession::lockForUpdate()->find($item->session_id);
            if (! $session || ! $session->isInProgress()) {
                return false;
            }

            $counted = $countedQty === null ? null : (int) $countedQty;

            $item->update([
                'counted_quantity' => $counted,
                'discrepancy'      => $counted === null ? null : $counted - (int) $item->system_quantity,
                'note'             => $note === null ? null : trim((string) $note),
            ]);

            return true;
        });

        if (! $saved) {
            Notification::make()
                ->title('Count not saved')
                ->body('This stock count is no longer in progress.')
                ->warning()
                ->send();
        }
    }

    public function completeSession(int $sessionId): void
    {
        $this->authorizeManage();

        $service = app(StockMovementService::class);

        $posted = DB::transaction(function () use ($sessionId, $service): ?int {
            // Lock + re-check inside the transaction: a double click or a
            // second user gets null here and posts nothing.
            $session = StockCountSession::lockForUpdate()->find($sessionId);
            if (! $session || ! $session->isInProgress()) {
                return null;
            }

            $items = StockCountItem::where('session_id', $session->id)
                ->whereNotNull('counted_quantity')
                ->orderBy('product_id')   // stable lock order across products
                ->orderBy('id')
                ->get();

            $posted = 0;

            foreach ($items as $item) {
                $note = 'Stock count — ' . $session->name . ($item->note ? ': ' . $item->note : '');

                // counted − LIVE quantity, computed under lock in the service.
                $delta = $item->batch_id
                    ? $service->adjustBatchToCount($item->batch_id, (int) $item->counted_quantity, $note)
                    : ($item->product_id
                        ? $service->adjustUnbatchedToCount($item->product_id, (int) $item->counted_quantity, $note)
                        : null);

                if ($delta === null) {
                    continue; // lot / product no longer exists: nothing posted
                }

                // Record what was actually posted.
                $item->update([
                    'system_quantity' => (int) $item->counted_quantity - $delta,
                    'discrepancy'     => $delta,
                ]);

                if ($delta !== 0) {
                    $posted++;
                }
            }

            $session->update([
                'status'       => StockCountSession::STATUS_COMPLETED,
                'active_slot'  => null,
                'completed_at' => now(),
                'completed_by' => Auth::id() ?: null,
            ]);

            return $posted;
        });

        if ($posted === null) {
            Notification::make()
                ->title('Nothing was posted')
                ->body('This stock count was already completed or cancelled.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('Stock count completed')
            ->body($posted === 0
                ? 'No differences were found; stock was not changed.'
                : $posted . ' adjustment(s) were posted to stock.')
            ->success()
            ->send();

        $this->activeSessionId = null;
    }

    /** Abandon a count in progress. Nothing is posted to stock. */
    public function cancelSession(int $sessionId): void
    {
        $this->authorizeManage();

        $cancelled = DB::transaction(function () use ($sessionId): bool {
            $session = StockCountSession::lockForUpdate()->find($sessionId);
            if (! $session || ! $session->isInProgress()) {
                return false;
            }

            $session->update([
                'status'      => StockCountSession::STATUS_CANCELLED,
                'active_slot' => null,
            ]);

            return true;
        });

        Notification::make()
            ->title($cancelled ? 'Stock count cancelled' : 'Nothing to cancel')
            ->body($cancelled ? 'No stock was changed.' : 'This stock count was already completed or cancelled.')
            ->{$cancelled ? 'success' : 'warning'}()
            ->send();

        if ($this->activeSessionId === $sessionId) {
            $this->activeSessionId = null;
        }
    }

    public function openSession(int $sessionId): void
    {
        $this->activeSessionId = StockCountSession::whereKey($sessionId)->exists() ? $sessionId : null;
    }

    protected function authorizeManage(): void
    {
        abort_unless($this->canManage(), 403);
    }
}
