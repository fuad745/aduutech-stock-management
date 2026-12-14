<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use App\Models\Batch;
use App\Models\StockMovement;

class Product extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'product_name',
        'brand',
        'model',
        'price',
        'quantity',
        'type',
        'image',
        'description',
        'created_by',
        'updated_by',
        'deleted_by',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'quantity' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'deleted_at' => 'datetime',
    ];

    protected $appends = ['image_url'];

    public function getImageUrlAttribute()
    {
        return $this->image ? asset('storage/' . $this->image) : null;
    }

    protected static function booted(): void
    {
        // Normalize nullable strings to empty strings to satisfy non-nullable DB columns
        static::saving(function (self $product) {
            $product->brand = $product->brand ?? '';
            $product->model = $product->model ?? '';
            $product->type = $product->type ?? '';
        });

        static::creating(function (self $product) {
            if (Auth::check()) {
                $product->created_by = Auth::id();
                $product->updated_by = Auth::id();
            }
        });

        static::created(function (self $product) {
            if ($product->quantity > 0) {
                StockMovement::create([
                    'product_id'      => $product->id,
                    'user_id'         => Auth::id() ?: null,
                    'type'            => 'initial',
                    'quantity_before' => 0,
                    'quantity_after'  => $product->quantity,
                    'quantity_change' => $product->quantity,
                    'note'            => 'Initial stock on product creation',
                ]);
            }
        });

        static::updating(function (self $product) {
            // Quantity only changes through StockMovementService (which uses
            // updateQuietly and writes the movement row). Any other save —
            // edit form, API, mass update of a model — keeps the stored value,
            // so no stock can appear or vanish without a ledger entry.
            if ($product->isDirty('quantity')) {
                $product->quantity = $product->getOriginal('quantity');
            }

            if (Auth::check()) {
                $product->updated_by = Auth::id();
            }
        });

        static::deleting(function (self $product) {
            if (!$product->isForceDeleting() && Auth::check()) {
                $product->deleted_by = Auth::id();
                $product->saveQuietly();
            }
        });
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function deleter()
    {
        return $this->belongsTo(User::class, 'deleted_by');
    }

    public function stockMovements()
    {
        return $this->hasMany(StockMovement::class)->latest();
    }

    public function batches()
    {
        return $this->hasMany(Batch::class)->orderBy('expiry_date');
    }

    /** Quantity recorded in (non-deleted) lots. */
    public function getBatchedQuantityAttribute(): int
    {
        return (int) $this->batches()->sum('quantity');
    }

    /** Stock on hand that is not assigned to any lot. */
    public function getUnbatchedQuantityAttribute(): int
    {
        return max(0, (int) $this->quantity - $this->batched_quantity);
    }

    /** Sellable stock: total on hand minus stock sitting in expired lots. */
    public function getAvailableQuantityAttribute(): int
    {
        $expired = (int) $this->batches()->expired()->sum('quantity');

        return max(0, (int) $this->quantity - $expired);
    }
}
