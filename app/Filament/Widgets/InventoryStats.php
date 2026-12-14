<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use App\Models\StockMovement;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class InventoryStats extends BaseWidget
{
    /** Products at or below this quantity (but above zero) count as low stock. */
    public const LOW_STOCK_THRESHOLD = 5;

    protected static ?int $sort = 1;

    /**
     * Two cards per row on phones, three on tablets, all five in one row on
     * desktop (breakpoints are Filament's grid keys, see HasColumns).
     *
     * @var int | array<string, ?int> | null
     */
    protected int | array | null $columns = [
        'default' => 2,
        'md' => 3,
        'xl' => 5,
    ];

    public static function canView(): bool
    {
        // Any signed-in, active user (admin, storekeeper or viewer).
        return auth()->user()?->isActive() ?? false;
    }

    protected function getStats(): array
    {
        $threshold = self::LOW_STOCK_THRESHOLD;

        $totalProducts = Product::count();

        $stockValue = (float) Product::query()
            ->selectRaw('COALESCE(SUM(quantity * COALESCE(price, 0)), 0) as total')
            ->value('total');

        $outOfStock = Product::query()->where('quantity', '<=', 0)->count();
        $lowStock = Product::query()->whereBetween('quantity', [1, $threshold])->count();

        // "This month" is a calendar month in the display timezone; rows are
        // stored in UTC, so the month start is converted before querying.
        $timezone = (string) (config('app.display_timezone') ?: config('app.timezone', 'UTC'));
        $monthStart = CarbonImmutable::now($timezone)
            ->startOfMonth()
            ->utc()
            ->format('Y-m-d H:i:s');

        $unitsSold = (int) abs(
            StockMovement::query()
                ->where('stock_movements.type', 'removal')
                ->where('stock_movements.created_at', '>=', $monthStart)
                ->sum('stock_movements.quantity_change')
        );

        $revenue = (float) StockMovement::query()
            ->leftJoin('products', 'products.id', '=', 'stock_movements.product_id')
            ->where('stock_movements.type', 'removal')
            ->where('stock_movements.created_at', '>=', $monthStart)
            ->selectRaw('COALESCE(SUM(COALESCE(stock_movements.total_price, ABS(stock_movements.quantity_change) * COALESCE(products.price, 0))), 0) as total')
            ->value('total');

        return [
            Stat::make('Products', number_format($totalProducts))
                ->icon('heroicon-o-cube')
                ->url(ProductResource::getUrl('index')),

            Stat::make('Stock value', number_format($stockValue))
                ->description('ETB · quantity × price')
                ->icon('heroicon-o-banknotes'),

            Stat::make('Sales this month', number_format($revenue))
                ->description('ETB · ' . number_format($unitsSold) . ' ' . ($unitsSold === 1 ? 'unit' : 'units') . ' sold')
                ->icon('heroicon-o-shopping-bag'),

            Stat::make('Out of stock', number_format($outOfStock))
                ->description('View products')
                ->descriptionColor($outOfStock > 0 ? 'danger' : 'gray')
                ->icon('heroicon-o-no-symbol')
                ->url(static::productsUrl('out')),

            Stat::make('Low stock', number_format($lowStock))
                ->description("{$threshold} or fewer left")
                ->descriptionColor($lowStock > 0 ? 'warning' : 'gray')
                ->icon('heroicon-o-exclamation-triangle')
                ->url(static::productsUrl('low')),
        ];
    }

    /**
     * Product list with the "stock" table filter (ProductsTable) pre-applied.
     * ListRecords binds its filters to the `filters` query string key.
     */
    public static function productsUrl(string $stockFilter): string
    {
        return ProductResource::getUrl('index', [
            'filters' => ['stock' => ['value' => $stockFilter]],
        ]);
    }
}
