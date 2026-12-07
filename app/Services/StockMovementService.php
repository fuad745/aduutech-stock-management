<?php

namespace App\Services;

use App\Models\Batch;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StockMovementService
{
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
        return DB::transaction(function () use (
            $product,
            $movementType,
            $quantity,
            $batchId,
            $customerId,
            $unitPrice,
            $note,
            $userId,
        ): StockMovement {
            $lockedProduct = Product::lockForUpdate()->findOrFail($product->id);
            $before = (int) $lockedProduct->quantity;

            if ($movementType === 'removal' && $quantity > $before) {
                throw ValidationException::withMessages([
                    'quantity' => "Insufficient stock for {$lockedProduct->product_name}. Available: " . number_format($before) . ', requested: ' . number_format($quantity) . '.',
                ]);
            }

            $lockedBatch = null;
            if ($batchId) {
                $lockedBatch = Batch::where('product_id', $lockedProduct->id)
                    ->lockForUpdate()
                    ->find($batchId);

                if (! $lockedBatch) {
                    throw ValidationException::withMessages([
                        'batch_id' => 'Selected batch does not belong to this product.',
                    ]);
                }

                if ($movementType === 'removal' && $quantity > (int) $lockedBatch->quantity) {
                    throw ValidationException::withMessages([
                        'batch_id' => "Insufficient stock in lot {$lockedBatch->lot_number}. Available: " . number_format($lockedBatch->quantity) . ', requested: ' . number_format($quantity) . '.',
                    ]);
                }
            }

            $after = match ($movementType) {
                'addition' => $before + $quantity,
                'removal'  => $before - $quantity,
                'set'      => max(0, $quantity),
                default    => throw ValidationException::withMessages([
                    'movement_type' => 'Invalid movement type.',
                ]),
            };

            $type = $movementType === 'set' ? 'adjustment' : $movementType;

            $resolvedUnitPrice = null;
            $resolvedTotalPrice = null;

            if ($type === 'removal') {
                $resolvedUnitPrice = $unitPrice !== null ? round($unitPrice, 2) : round((float) $lockedProduct->price, 2);
                $resolvedTotalPrice = round($resolvedUnitPrice * $quantity, 2);
            }

            $movement = StockMovement::create([
                'product_id'      => $lockedProduct->id,
                'batch_id'        => $lockedBatch?->id,
                'customer_id'     => $type === 'removal' ? $customerId : null,
                'user_id'         => $userId ?? (Auth::id() ?: null),
                'type'            => $type,
                'quantity_before' => $before,
                'quantity_after'  => $after,
                'quantity_change' => $after - $before,
                'unit_price'      => $resolvedUnitPrice,
                'total_price'     => $resolvedTotalPrice,
                'note'            => $note ?: null,
            ]);

            if ($lockedBatch) {
                if ($movementType === 'removal') {
                    $lockedBatch->update(['quantity' => max(0, (int) $lockedBatch->quantity - $quantity)]);
                } elseif ($movementType === 'addition') {
                    $lockedBatch->update(['quantity' => (int) $lockedBatch->quantity + $quantity]);
                }
            }

            $lockedProduct->updateQuietly(['quantity' => $after]);

            return $movement;
        });
    }

    public function deleteMovement(StockMovement $movement): void
    {
        DB::transaction(function () use ($movement): void {
            $lockedMovement = StockMovement::lockForUpdate()->find($movement->id);
            if (! $lockedMovement) {
                return;
            }

            if ($lockedMovement->product_id) {
                $lockedProduct = Product::lockForUpdate()->find($lockedMovement->product_id);
                if ($lockedProduct) {
                    $revertedQty = max(0, (int) $lockedProduct->quantity - (int) $lockedMovement->quantity_change);
                    $lockedProduct->updateQuietly(['quantity' => $revertedQty]);
                }
            }

            if ($lockedMovement->batch_id) {
                $lockedBatch = Batch::withTrashed()->lockForUpdate()->find($lockedMovement->batch_id);
                if ($lockedBatch) {
                    $revertedBatchQty = max(0, (int) $lockedBatch->quantity - (int) $lockedMovement->quantity_change);
                    $lockedBatch->update(['quantity' => $revertedBatchQty]);
                }
            }

            $lockedMovement->delete();
        });
    }

    public function deleteMovements(iterable $movements): void
    {
        DB::transaction(function () use ($movements): void {
            foreach ($movements as $movement) {
                $this->deleteMovement($movement);
            }
        });
    }
}
