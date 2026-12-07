<?php

namespace App\Filament\Pages;

use App\Models\StockMovement;
use BackedEnum;
use Filament\Pages\Page;
use UnitEnum;

class RecallQuery extends Page
{
    protected static ?string $navigationLabel = 'Recall Query';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-magnifying-glass-circle';

    protected static string|UnitEnum|null $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.recall-query';

    public string $lotNumber = '';
    public bool $searched = false;

    public function search(): void
    {
        $this->validate([
            'lotNumber' => 'required|string|min:1',
        ]);

        $this->searched = true;
    }

    public function getMovements(): \Illuminate\Support\Collection
    {
        if (! $this->searched || $this->lotNumber === '') {
            return collect();
        }

        return StockMovement::query()
            ->join('batches', 'batches.id', '=', 'stock_movements.batch_id')
            ->where('batches.lot_number', $this->lotNumber)
            ->where('stock_movements.type', 'removal')
            ->with(['product', 'batch', 'customer', 'user'])
            ->select('stock_movements.*')
            ->orderBy('stock_movements.created_at', 'desc')
            ->get();
    }
}
