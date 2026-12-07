<?php

namespace App\Filament\Pages;

use App\Models\StockMovement;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class StockReport extends Page
{
    protected static ?string $navigationLabel = 'Stock & Sales Report';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static string|UnitEnum|null $navigationGroup = 'Team & Reports';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.stock-report';

    public ?string $dateFrom = null;
    public ?string $dateTo = null;

    public function mount(): void
    {
        $this->dateFrom = now()->startOfMonth()->format('Y-m-d');
        $this->dateTo   = now()->format('Y-m-d');
    }

    public function getEmployeeStats(): \Illuminate\Support\Collection
    {
        $query = StockMovement::query()
            ->select([
                'stock_movements.user_id',
                DB::raw('COALESCE(users.name, \'System / API\') as employee_name'),
                DB::raw('COUNT(*) as total_movements'),
                DB::raw('SUM(CASE WHEN quantity_change > 0 THEN quantity_change ELSE 0 END) as total_added'),
                DB::raw('SUM(CASE WHEN quantity_change < 0 THEN ABS(quantity_change) ELSE 0 END) as total_removed'),
                DB::raw("COALESCE(SUM(CASE WHEN stock_movements.type = 'removal' THEN COALESCE(stock_movements.total_price, ABS(stock_movements.quantity_change) * COALESCE(products.price, 0)) ELSE 0 END), 0) as sales_revenue"),
                DB::raw('SUM(quantity_change) as net_change'),
                DB::raw('MAX(stock_movements.created_at) as last_movement'),
            ])
            ->leftJoin('users', 'users.id', '=', 'stock_movements.user_id')
            ->leftJoin('products', 'products.id', '=', 'stock_movements.product_id')
            ->groupBy('stock_movements.user_id', 'users.name')
            ->orderByDesc('total_movements');

        if ($this->dateFrom) {
            $query->whereDate('stock_movements.created_at', '>=', $this->dateFrom);
        }

        if ($this->dateTo) {
            $query->whereDate('stock_movements.created_at', '<=', $this->dateTo);
        }

        return $query->get();
    }

    public function getSummary(): array
    {
        $base = StockMovement::query();

        if ($this->dateFrom) {
            $base->whereDate('created_at', '>=', $this->dateFrom);
        }

        if ($this->dateTo) {
            $base->whereDate('created_at', '<=', $this->dateTo);
        }

        $totalMovements = (clone $base)->count();
        $totalAdded     = (clone $base)->where('quantity_change', '>', 0)->sum('quantity_change');
        $totalRemoved   = abs((clone $base)->where('quantity_change', '<', 0)->sum('quantity_change'));
        $salesRevenue   = (float) (clone $base)
            ->leftJoin('products', 'products.id', '=', 'stock_movements.product_id')
            ->where('stock_movements.type', 'removal')
            ->selectRaw('COALESCE(SUM(COALESCE(stock_movements.total_price, ABS(stock_movements.quantity_change) * COALESCE(products.price, 0))), 0) as total')
            ->value('total');

        return [
            'total_movements' => $totalMovements,
            'total_added'     => $totalAdded,
            'total_removed'   => $totalRemoved,
            'sales_revenue'   => $salesRevenue,
        ];
    }
}
