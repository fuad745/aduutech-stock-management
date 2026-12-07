<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StockMovement extends Model
{
    protected $fillable = [
        'product_id',
        'batch_id',
        'customer_id',
        'user_id',
        'type',
        'quantity_before',
        'quantity_after',
        'quantity_change',
        'unit_price',
        'total_price',
        'note',
    ];

    protected $casts = [
        'quantity_before' => 'integer',
        'quantity_after' => 'integer',
        'quantity_change' => 'integer',
        'unit_price' => 'decimal:2',
        'total_price' => 'decimal:2',
    ];

    public function getTypeLabelAttribute(): string
    {
        return match ($this->type) {
            'removal'    => 'Sale / Stock Out',
            'addition'   => 'Stock In',
            'initial'    => 'Initial Stock',
            'adjustment' => 'Adjustment',
            default      => ucfirst($this->type),
        };
    }

    public function getEffectiveTotalAttribute(): float
    {
        if ($this->total_price !== null) {
            return (float) $this->total_price;
        }

        if ($this->type === 'removal') {
            return abs($this->quantity_change) * (float) ($this->product?->price ?? 0);
        }

        return 0.0;
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function batch()
    {
        return $this->belongsTo(Batch::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }
}
