<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

class Batch extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'product_id',
        'lot_number',
        'expiry_date',
        'supplier',
        'received_date',
        'landed_cost',
        'storage_condition',
        'quantity',
        'created_by',
    ];

    protected $casts = [
        'expiry_date'   => 'date',
        'received_date' => 'date',
        'landed_cost'   => 'decimal:2',
        'quantity'      => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $batch) {
            if (! $batch->created_by && Auth::check()) {
                $batch->created_by = Auth::id();
            }
        });

        // Stock is never changed from a model event: creating a batch goes
        // through StockMovementService::createBatch(), which writes the movement.

        // Quantity and product only change through the service (updateQuietly),
        // so a plain save can never move stock without a movement row.
        static::updating(function (self $batch) {
            foreach (['quantity', 'product_id'] as $locked) {
                if ($batch->isDirty($locked)) {
                    $batch->{$locked} = $batch->getOriginal($locked);
                }
            }
        });

        // A lot that still holds stock cannot be archived; the stock would
        // silently turn into "unbatched" stock and lose its expiry date.
        static::deleting(function (self $batch) {
            // Read the stored quantity: the instance may be stale.
            if (! $batch->isForceDeleting() && (int) static::withTrashed()->whereKey($batch->getKey())->value('quantity') > 0) {
                return false;
            }
        });
    }

    public function isExpired(): bool
    {
        return $this->expiry_date !== null && $this->expiry_date->lt(\App\Support\LocalTime::today());
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class);
    }

    public function scopeForProduct($query, int $productId)
    {
        return $query->where('product_id', $productId);
    }

    public function scopeExpiringSoon($query, int $days = 90)
    {
        return $query->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', \App\Support\LocalTime::today()->addDays($days))
            ->whereDate('expiry_date', '>=', \App\Support\LocalTime::today());
    }

    public function scopeInStock($query)
    {
        return $query->where('quantity', '>', 0);
    }

    /** Lots whose expiry date has passed (a lot is still usable on its expiry day). */
    public function scopeExpired($query)
    {
        return $query->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<', \App\Support\LocalTime::today());
    }

    public function scopeNotExpired($query)
    {
        return $query->where(function ($q) {
            $q->whereNull('expiry_date')
                ->orWhereDate('expiry_date', '>=', \App\Support\LocalTime::today());
        });
    }

    /**
     * First-expiry-first-out order, lots without an expiry date last.
     * (MySQL sorts NULL first ascending, so the NULL flag is ordered explicitly.)
     */
    public function scopeFefo($query)
    {
        return $query
            ->orderByRaw('CASE WHEN expiry_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expiry_date')
            ->orderBy('id');
    }
}
