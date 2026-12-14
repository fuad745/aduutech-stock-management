<?php

namespace App\Filament\Widgets;

use App\Models\StockMovement;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\DB;

class StockMovementsByEmployeeWidget extends Widget
{
    protected static ?int $sort = 5;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.stock-movements-by-employee-widget';

    public static function canView(): bool
    {
        // Per-employee activity and revenue: admins only.
        return auth()->user()?->isAdmin() ?? false;
    }

    public function getEmployeeStats(): \Illuminate\Support\Collection
    {
        abort_unless(static::canView(), 403);

        $timezone = (string) (config('app.display_timezone') ?: config('app.timezone', 'UTC'));

        return StockMovement::query()
            ->select([
                'stock_movements.user_id',
                DB::raw('COALESCE(users.name, \'System / API\') as employee_name'),
                DB::raw('COUNT(*) as total_movements'),
                DB::raw('COALESCE(SUM(CASE WHEN stock_movements.quantity_change > 0 THEN stock_movements.quantity_change ELSE 0 END), 0) as total_added'),
                DB::raw('COALESCE(SUM(CASE WHEN stock_movements.quantity_change < 0 THEN ABS(stock_movements.quantity_change) ELSE 0 END), 0) as total_removed'),
                DB::raw("COALESCE(SUM(CASE WHEN stock_movements.type = 'removal' THEN COALESCE(stock_movements.total_price, ABS(stock_movements.quantity_change) * COALESCE(products.price, 0)) ELSE 0 END), 0) as sales_revenue"),
                DB::raw('COALESCE(SUM(stock_movements.quantity_change), 0) as net_change'),
                DB::raw('MAX(stock_movements.created_at) as last_movement'),
            ])
            ->leftJoin('users', 'users.id', '=', 'stock_movements.user_id')
            ->leftJoin('products', 'products.id', '=', 'stock_movements.product_id')
            ->groupBy('stock_movements.user_id', 'users.name')
            ->orderByDesc('total_movements')
            ->get()
            // Stored in UTC; the shared table partial prints the value as-is,
            // so convert to the display timezone here (as StockReport does).
            ->each(function ($row) use ($timezone): void {
                if ($row->last_movement) {
                    $row->last_movement = CarbonImmutable::parse($row->last_movement, 'UTC')
                        ->setTimezone($timezone)
                        ->format('Y-m-d H:i:s');
                }
            });
    }
}
