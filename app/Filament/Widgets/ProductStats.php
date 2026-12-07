<?php

namespace App\Filament\Widgets;

use App\Models\Product;
use App\Models\StockMovement;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ProductStats extends BaseWidget
{
    protected static ?int $sort = 1;

    protected function getStats(): array
    {
        $totalProducts = Product::count();
        $totalQuantity = (int) Product::sum('quantity');
        $averagePrice = (float) Product::query()
            ->whereNotNull('price')
            ->avg('price');

        $monthStart = now()->startOfMonth();
        $monthlyUnitsSold = (int) abs(
            StockMovement::query()
                ->where('type', 'removal')
                ->where('created_at', '>=', $monthStart)
                ->sum('quantity_change')
        );
        $monthlyRevenue = (float) StockMovement::query()
            ->leftJoin('products', 'products.id', '=', 'stock_movements.product_id')
            ->where('stock_movements.type', 'removal')
            ->where('stock_movements.created_at', '>=', $monthStart)
            ->selectRaw('COALESCE(SUM(COALESCE(stock_movements.total_price, ABS(stock_movements.quantity_change) * COALESCE(products.price, 0))), 0) as total')
            ->value('total');

        return [
            Stat::make('Total Products', number_format($totalProducts))
                ->icon('heroicon-o-cube'),
            Stat::make('Total Quantity', number_format($totalQuantity))
                ->icon('heroicon-o-archive-box'),
            Stat::make('Average Price', number_format($averagePrice ?? 0, 2) . ' ETB')
                ->icon('heroicon-o-banknotes'),
            Stat::make('Sales (This Month)', number_format($monthlyRevenue, 2) . ' ETB')
                ->description(number_format($monthlyUnitsSold) . ' units sold')
                ->color('success')
                ->icon('heroicon-o-shopping-bag'),
        ];
    }
}
