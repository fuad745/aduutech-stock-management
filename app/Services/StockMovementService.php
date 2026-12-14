<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Single write path for stock quantities.
 *
 * Model: `products.quantity` is the total on hand. Batches are a breakdown of
 * it, so sum(batch.quantity) <= product.quantity and the difference is
 * "unbatched" stock. Every change runs in a transaction, locks the product row
 * first and then its batches (by id), and writes one stock_movements row whose
 * quantity_before / quantity_after are PRODUCT totals.
 */
class StockMovementService
{
    /** Batch created from a new delivery: product total goes up. */
    public const BATCH_NEW_STOCK = 'new_stock';

    /** Batch that labels stock already included in the product total. */
    public const BATCH_ALREADY_COUNTED = 'already_counted';

    /** Signed INT columns (products.quantity, batches.quantity, stock_movements.quantity_*). */
    public const MAX_QUANTITY = 2147483647;

    /** stock_movements.unit_price / total_price are DECIMAL(12,2). */
    public const MAX_MONEY = 9999999999.99;

    /**
     * Record a movement and return the LAST row written (its quantity_after is
     * the product's new total). A removal without a batch may be split over
     * several lots; use recordMovements() to get every row.
     */
    public function recordMovement(
        Product $product,
        string $movementType,
        int $quantity,
        ?int $batchId = null,
        ?int $customerId = null,
        ?float $unitPrice = null,
        ?string $note = null,
        ?int $userId = null,
    ): StockMovement {
        return $this->recordMovements(
            $product,
            $movementType,
            $quantity,
            $batchId,
            $customerId,
            $unitPrice,
            $note,
            $userId,
        )->last();
    }

    /**
     * @param  string  $movementType  'removal' | 'addition' | 'set'
     * @return Collection<int, StockMovement> one row per slice, in the order written
     */
    public function recordMovements(
        Product $product,
        string $movementType,
        int $quantity,
        ?int $batchId = null,
        ?int $customerId = null,
        ?float $unitPrice = null,
        ?string $note = null,
        ?int $userId = null,
    ): Collection {
        if (! in_array($movementType, ['removal', 'addition', 'set'], true)) {
            throw ValidationException::withMessages([
                'movement_type' => 'Invalid movement type.',
            ]);
        }

        if ($quantity > self::MAX_QUANTITY) {
            throw ValidationException::withMessages([
                'quantity' => 'Quantity is too large (maximum ' . number_format(self::MAX_QUANTITY) . ').',
            ]);
        }

        if ($movementType === 'set' ? $quantity < 0 : $quantity < 1) {
            throw ValidationException::withMessages([
                'quantity' => $movementType === 'set'
                    ? 'Quantity cannot be negative.'
                    : 'Quantity must be at least 1.',
            ]);
        }

        if ($unitPrice !== null && ($unitPrice < 0 || $unitPrice > self::MAX_MONEY)) {
            throw ValidationException::withMessages([
                'unit_price' => 'Unit price must be between 0 and ' . number_format(self::MAX_MONEY, 2) . '.',
            ]);
        }

        $note = $this->cleanNote($note);
        $userId ??= Auth::id() ?: null;

        return DB::transaction(function () use (
            $product,
            $movementType,
            $quantity,
            $batchId,
            $customerId,
            $unitPrice,
            $note,
            $userId,
        ): Collection {
            $lockedProduct = Product::lockForUpdate()->findOrFail($product->getKey());
            $batches = $this->lockBatches($lockedProduct->id);

            $chosenBatch = null;
            if ($batchId && $movementType !== 'set') {
                $chosenBatch = $batches->firstWhere('id', $batchId);

                if (! $chosenBatch) {
                    throw ValidationException::withMessages([
                        'batch_id' => 'Selected batch does not belong to this product.',
                    ]);
                }
            }

            return match ($movementType) {
                'addition' => collect([$this->applyAddition($lockedProduct, $chosenBatch, $quantity, $note, $userId)]),
                'set'      => collect([$this->applySet($lockedProduct, $batches, $quantity, $note, $userId)]),
                'removal'  => $this->applyRemoval($lockedProduct, $batches, $chosenBatch, $quantity, $customerId, $unitPrice, $note, $userId),
            };
        });
    }

    /**
     * Create a batch (lot) for a product.
     *
     * BATCH_NEW_STOCK: the product total rises by the batch quantity and an
     * 'addition' movement is written against the batch.
     * BATCH_ALREADY_COUNTED: the product total is untouched; the batch quantity
     * must fit in the current unbatched stock and a zero-change 'adjustment'
     * movement documents the allocation.
     *
     * @param  array<string, mixed>  $attributes  product_id, lot_number, quantity, expiry_date, supplier, received_date, landed_cost, storage_condition
     */
    public function createBatch(
        array $attributes,
        string $mode = self::BATCH_NEW_STOCK,
        ?string $note = null,
        ?int $userId = null,
    ): Batch {
        if (! in_array($mode, [self::BATCH_NEW_STOCK, self::BATCH_ALREADY_COUNTED], true)) {
            throw ValidationException::withMessages([
                'stock_mode' => 'Choose whether this lot is new stock or already counted.',
            ]);
        }

        $quantity = (int) ($attributes['quantity'] ?? 0);
        $lotNumber = trim((string) ($attributes['lot_number'] ?? ''));

        if ($lotNumber === '') {
            throw ValidationException::withMessages(['lot_number' => 'Lot number is required.']);
        }

        if ($quantity < 0 || $quantity > self::MAX_QUANTITY) {
            throw ValidationException::withMessages([
                'quantity' => 'Quantity must be between 0 and ' . number_format(self::MAX_QUANTITY) . '.',
            ]);
        }

        $note = $this->cleanNote($note);
        $userId ??= Auth::id() ?: null;

        return DB::transaction(function () use ($attributes, $mode, $quantity, $lotNumber, $note, $userId): Batch {
            $lockedProduct = Product::lockForUpdate()->find($attributes['product_id'] ?? null);

            if (! $lockedProduct) {
                throw ValidationException::withMessages(['product_id' => 'Product not found.']);
            }

            $batches = $this->lockBatches($lockedProduct->id);

            $existing = Batch::withTrashed()
                ->where('product_id', $lockedProduct->id)
                ->where('lot_number', $lotNumber)
                ->first();

            if ($existing) {
                throw ValidationException::withMessages([
                    'lot_number' => "Lot {$lotNumber} already exists for {$lockedProduct->product_name}"
                        . ($existing->trashed() ? ' (archived)' : '')
                        . '. To add stock to it, record a Stock In movement against that lot.',
                ]);
            }

            $before = (int) $lockedProduct->quantity;

            if ($mode === self::BATCH_ALREADY_COUNTED) {
                $unbatched = max(0, $before - (int) $batches->sum('quantity'));

                if ($quantity > $unbatched) {
                    throw ValidationException::withMessages([
                        'quantity' => "Only " . number_format($unbatched) . " unit(s) of {$lockedProduct->product_name} are not yet assigned to a lot. "
                            . 'Lower the quantity, or choose "New stock received" if this is a new delivery.',
                    ]);
                }
            } elseif ($before + $quantity > self::MAX_QUANTITY) {
                throw ValidationException::withMessages(['quantity' => 'Resulting stock total is too large.']);
            }

            $batch = new Batch([
                'product_id'        => $lockedProduct->id,
                'lot_number'        => $lotNumber,
                'expiry_date'       => $attributes['expiry_date'] ?? null,
                'supplier'          => $attributes['supplier'] ?? null,
                'received_date'     => $attributes['received_date'] ?? null,
                'landed_cost'       => $attributes['landed_cost'] ?? null,
                'storage_condition' => $attributes['storage_condition'] ?? null,
                'quantity'          => $quantity,
            ]);
            if ($userId) {
                $batch->created_by = $userId;
            }
            $batch->save();

            if ($quantity > 0) {
                if ($mode === self::BATCH_NEW_STOCK) {
                    $this->writeMovement($lockedProduct, $batch, 'addition', $before, $before + $quantity, [
                        'user_id' => $userId,
                        'note'    => $note ?? $this->cleanNote("Received lot {$lotNumber}"),
                    ]);
                    $lockedProduct->updateQuietly(['quantity' => $before + $quantity]);
                } else {
                    // Ledger stays honest: the total did not move, so the change is 0.
                    $this->writeMovement($lockedProduct, $batch, 'adjustment', $before, $before, [
                        'user_id' => $userId,
                        'note'    => $this->cleanNote(
                            'Lot ' . $lotNumber . ': ' . number_format($quantity) . ' unit(s) of existing stock assigned to this lot (no change to total)'
                            . ($note ? ' — ' . $note : '')
                        ),
                    ]);
                }
            }

            return $batch;
        });
    }

    /**
     * Stock count: set a batch to the counted quantity. Posts counted − LIVE
     * batch quantity (read under lock) to both the batch and the product total.
     *
     * @return int|null the delta posted (0 = already correct, nothing written);
     *                  null when the lot or its product no longer exists
     */
    public function adjustBatchToCount(int $batchId, int $countedQuantity, ?string $note = null, ?int $userId = null): ?int
    {
        $this->assertCountable($countedQuantity);
        $note = $this->cleanNote($note);
        $userId ??= Auth::id() ?: null;

        return DB::transaction(function () use ($batchId, $countedQuantity, $note, $userId): ?int {
            $productId = Batch::whereKey($batchId)->value('product_id');
            if (! $productId) {
                return null; // lot was deleted since the count started
            }

            $lockedProduct = Product::lockForUpdate()->find($productId);
            if (! $lockedProduct) {
                return null;
            }

            $batches = $this->lockBatches($lockedProduct->id);
            $batch = $batches->firstWhere('id', $batchId);
            if (! $batch) {
                return null;
            }

            $delta = $countedQuantity - (int) $batch->quantity;
            if ($delta === 0) {
                return 0;
            }

            $before = (int) $lockedProduct->quantity;
            // Normally before + delta. If the total was already below the lot
            // sum (legacy data), never leave it below what the lots now hold.
            $after = max($before + $delta, (int) $batches->sum('quantity') + $delta);

            if ($after > self::MAX_QUANTITY) {
                throw ValidationException::withMessages(['quantity' => 'Resulting stock total is too large.']);
            }

            $this->writeMovement($lockedProduct, $batch, 'adjustment', $before, $after, [
                'user_id' => $userId,
                'note'    => $note,
            ]);

            $batch->updateQuietly(['quantity' => $countedQuantity]);
            $lockedProduct->updateQuietly(['quantity' => $after]);

            return $delta;
        });
    }

    /**
     * Stock count: set a product's UNBATCHED stock to the counted quantity.
     * Posts counted − LIVE unbatched quantity (read under lock) to the product
     * total only; lots are untouched.
     *
     * @return int|null the delta posted (0 = nothing written); null when the
     *                  product no longer exists
     */
    public function adjustUnbatchedToCount(int $productId, int $countedQuantity, ?string $note = null, ?int $userId = null): ?int
    {
        $this->assertCountable($countedQuantity);
        $note = $this->cleanNote($note);
        $userId ??= Auth::id() ?: null;

        return DB::transaction(function () use ($productId, $countedQuantity, $note, $userId): ?int {
            $lockedProduct = Product::lockForUpdate()->find($productId);
            if (! $lockedProduct) {
                return null; // product was deleted since the count started
            }

            $batchSum = (int) $this->lockBatches($lockedProduct->id)->sum('quantity');
            $before = (int) $lockedProduct->quantity;
            $after = $batchSum + $countedQuantity;

            if ($after === $before) {
                return 0;
            }
            if ($after > self::MAX_QUANTITY) {
                throw ValidationException::withMessages(['quantity' => 'Resulting stock total is too large.']);
            }

            $this->writeMovement($lockedProduct, null, 'adjustment', $before, $after, [
                'user_id' => $userId,
                'note'    => $note,
            ]);

            $lockedProduct->updateQuietly(['quantity' => $after]);

            return $after - $before;
        });
    }

    /**
     * Live breakdown for a product (no locks): total, batched, unbatched,
     * expired (in non-deleted lots) and sellable (total − expired).
     *
     * @return array{total: int, batched: int, unbatched: int, expired: int, sellable: int}
     */
    public function stockBreakdown(Product $product): array
    {
        $total = (int) Product::whereKey($product->getKey())->value('quantity');
        $batched = (int) Batch::where('product_id', $product->getKey())->sum('quantity');
        $expired = (int) Batch::where('product_id', $product->getKey())->expired()->sum('quantity');
        $unbatched = max(0, $total - $batched);

        return [
            'total'     => $total,
            'batched'   => $batched,
            'unbatched' => $unbatched,
            'expired'   => $expired,
            'sellable'  => max(0, min($total, $batched - $expired + $unbatched)),
        ];
    }

    /**
     * Hard delete that reverts stock (owner decision — semantics unchanged).
     * The revert is clamped so the invariant survives: quantities never go
     * negative and the lots never hold more than the product total.
     */
    public function deleteMovement(StockMovement $movement): void
    {
        DB::transaction(function () use ($movement): void {
            // Lock order everywhere is product → batch; read the ids first so
            // we do not take the movement lock before the product lock.
            $ids = StockMovement::whereKey($movement->getKey())->first(['id', 'product_id', 'batch_id']);
            if (! $ids) {
                return;
            }

            $lockedProduct = $ids->product_id
                ? Product::lockForUpdate()->find($ids->product_id)
                : null;

            $lockedBatch = $ids->batch_id
                ? Batch::withTrashed()->lockForUpdate()->find($ids->batch_id)
                : null;

            $lockedMovement = StockMovement::lockForUpdate()->find($ids->id);
            if (! $lockedMovement) {
                return; // deleted concurrently — nothing to revert twice
            }

            $change = (int) $lockedMovement->quantity_change;

            // What is actually taken back from / returned to the product total.
            $productChange = $change;

            if ($lockedBatch && ! $lockedBatch->trashed()) {
                $batchBefore = (int) $lockedBatch->quantity;
                $batchAfter = max(0, $batchBefore - $change);
                $lockedBatch->updateQuietly(['quantity' => $batchAfter]);

                // The lot can only give back what it still holds (the rest was
                // sold or counted away since). Take exactly that from the
                // total, so stock outside this lot is never destroyed.
                $productChange = $batchBefore - $batchAfter;
            }
            // An archived lot is left untouched: units returned by deleting one
            // of its sales come back as unbatched stock.

            if ($lockedProduct) {
                $revertedQty = max(0, (int) $lockedProduct->quantity - $productChange);

                // Never leave the total below what the lots hold (e.g. an
                // unbatched receipt that was later assigned to a lot).
                $lotSum = (int) Batch::where('product_id', $lockedProduct->id)->lockForUpdate()->sum('quantity');
                $revertedQty = max($revertedQty, $lotSum);

                $lockedProduct->updateQuietly(['quantity' => $revertedQty]);
            }

            $lockedMovement->delete();
        });
    }

    public function deleteMovements(iterable $movements): void
    {
        // Stable product order so two bulk deletes cannot deadlock each other.
        $sorted = collect($movements)
            ->sortBy(fn (StockMovement $m) => [(int) $m->product_id, (int) $m->id])
            ->values();

        DB::transaction(function () use ($sorted): void {
            foreach ($sorted as $movement) {
                $this->deleteMovement($movement);
            }
        });
    }

    // ------------------------------------------------------------------

    /**
     * Lock every non-deleted batch of the product, in id order.
     *
     * @return Collection<int, Batch>
     */
    protected function lockBatches(int $productId): Collection
    {
        return Batch::where('product_id', $productId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    protected function applyAddition(Product $product, ?Batch $batch, int $quantity, ?string $note, ?int $userId): StockMovement
    {
        $before = (int) $product->quantity;
        $after = $before + $quantity;

        if ($after > self::MAX_QUANTITY) {
            throw ValidationException::withMessages(['quantity' => 'Resulting stock total is too large.']);
        }

        $movement = $this->writeMovement($product, $batch, 'addition', $before, $after, [
            'user_id' => $userId,
            'note'    => $note,
        ]);

        $batch?->updateQuietly(['quantity' => (int) $batch->quantity + $quantity]);
        $product->updateQuietly(['quantity' => $after]);

        return $movement;
    }

    /**
     * @param  Collection<int, Batch>  $batches
     */
    protected function applySet(Product $product, Collection $batches, int $newTotal, ?string $note, ?int $userId): StockMovement
    {
        $before = (int) $product->quantity;
        $batchSum = (int) $batches->sum('quantity');

        if ($newTotal < $batchSum) {
            throw ValidationException::withMessages([
                'quantity' => number_format($batchSum) . " unit(s) of {$product->product_name} are recorded in lots, so the total cannot be set to "
                    . number_format($newTotal) . '. Adjust the lots via Stock Count instead.',
            ]);
        }

        $movement = $this->writeMovement($product, null, 'adjustment', $before, $newTotal, [
            'user_id' => $userId,
            'note'    => $note,
        ]);

        $product->updateQuietly(['quantity' => $newTotal]);

        return $movement;
    }

    /**
     * @param  Collection<int, Batch>  $batches
     * @return Collection<int, StockMovement>
     */
    protected function applyRemoval(
        Product $product,
        Collection $batches,
        ?Batch $chosenBatch,
        int $quantity,
        ?int $customerId,
        ?float $unitPrice,
        ?string $note,
        ?int $userId,
    ): Collection {
        $total = (int) $product->quantity;

        if ($chosenBatch) {
            if ($chosenBatch->isExpired()) {
                throw ValidationException::withMessages([
                    'batch_id' => "Lot {$chosenBatch->lot_number} expired on {$chosenBatch->expiry_date->format('d/m/Y')} and cannot be sold or issued.",
                ]);
            }

            if ($quantity > (int) $chosenBatch->quantity) {
                throw ValidationException::withMessages([
                    'quantity' => "Insufficient stock in lot {$chosenBatch->lot_number}. Available: " . number_format((int) $chosenBatch->quantity) . ', requested: ' . number_format($quantity) . '.',
                ]);
            }

            if ($quantity > $total) {
                throw ValidationException::withMessages([
                    'quantity' => "Insufficient stock for {$product->product_name}. Available: " . number_format($total) . ', requested: ' . number_format($quantity) . '.',
                ]);
            }

            $slices = [[$chosenBatch, $quantity]];
        } else {
            $batchSum = (int) $batches->sum('quantity');
            $unbatched = max(0, $total - $batchSum);

            // FEFO: earliest expiry first, lots without an expiry date last.
            $eligible = $batches
                ->filter(fn (Batch $b) => (int) $b->quantity > 0 && ! $b->isExpired())
                ->sort(function (Batch $a, Batch $b): int {
                    if (($a->expiry_date === null) !== ($b->expiry_date === null)) {
                        return $a->expiry_date === null ? 1 : -1;
                    }

                    return [$a->expiry_date?->getTimestamp(), $a->id] <=> [$b->expiry_date?->getTimestamp(), $b->id];
                })
                ->values();

            $available = min($total, (int) $eligible->sum('quantity') + $unbatched);

            if ($quantity > $available) {
                $expired = (int) $batches->filter(fn (Batch $b) => $b->isExpired())->sum('quantity');

                throw ValidationException::withMessages([
                    'quantity' => "Insufficient stock for {$product->product_name}. Available: " . number_format($available)
                        . ', requested: ' . number_format($quantity) . '.'
                        . ($expired > 0 ? ' (' . number_format($expired) . ' unit(s) in expired lots are not available.)' : ''),
                ]);
            }

            $slices = [];
            $remaining = $quantity;

            foreach ($eligible as $batch) {
                if ($remaining <= 0) {
                    break;
                }

                $take = min($remaining, (int) $batch->quantity);
                $slices[] = [$batch, $take];
                $remaining -= $take;
            }

            if ($remaining > 0) {
                $slices[] = [null, $remaining]; // unbatched stock
            }
        }

        $resolvedUnitPrice = round($unitPrice ?? (float) $product->price, 2);

        if ($resolvedUnitPrice * $quantity > self::MAX_MONEY) {
            throw ValidationException::withMessages([
                'unit_price' => 'Sale total is too large to record.',
            ]);
        }

        $movements = collect();
        $running = $total;

        foreach ($slices as [$batch, $take]) {
            $movements->push($this->writeMovement($product, $batch, 'removal', $running, $running - $take, [
                'customer_id' => $customerId,
                'user_id'     => $userId,
                'unit_price'  => $resolvedUnitPrice,
                'total_price' => round($resolvedUnitPrice * $take, 2),
                'note'        => $note,
            ]));

            $batch?->updateQuietly(['quantity' => (int) $batch->quantity - $take]);
            $running -= $take;
        }

        $product->updateQuietly(['quantity' => $running]);

        return $movements;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    protected function writeMovement(Product $product, ?Batch $batch, string $type, int $before, int $after, array $extra = []): StockMovement
    {
        return StockMovement::create([
            'product_id'      => $product->id,
            'batch_id'        => $batch?->id,
            'customer_id'     => $type === 'removal' ? ($extra['customer_id'] ?? null) : null,
            'user_id'         => $extra['user_id'] ?? null,
            'type'            => $type,
            'quantity_before' => $before,
            'quantity_after'  => $after,
            'quantity_change' => $after - $before,
            'unit_price'      => $type === 'removal' ? ($extra['unit_price'] ?? null) : null,
            'total_price'     => $type === 'removal' ? ($extra['total_price'] ?? null) : null,
            'note'            => $extra['note'] ?? null,
        ]);
    }

    protected function assertCountable(int $countedQuantity): void
    {
        if ($countedQuantity < 0 || $countedQuantity > self::MAX_QUANTITY) {
            throw ValidationException::withMessages([
                'quantity' => 'Counted quantity must be between 0 and ' . number_format(self::MAX_QUANTITY) . '.',
            ]);
        }
    }

    /** stock_movements.note is VARCHAR(255). */
    protected function cleanNote(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : mb_substr($note, 0, 255);
    }
}
