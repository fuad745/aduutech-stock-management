<?php

namespace App\Filament\Pages;

use App\Models\StockMovement;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;
use UnitEnum;

class StockReport extends Page
{
    protected static ?string $navigationLabel = 'Stock & sales report';

    protected static ?string $title = 'Stock & sales report';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chart-bar';

    protected static string|UnitEnum|null $navigationGroup = 'Team & Reports';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.stock-report';

    public ?string $dateFrom = null;
    public ?string $dateTo = null;

    /**
     * Per-employee activity and revenue: admins only. Filament uses this for
     * both the navigation item and the page's mount() authorization (403).
     */
    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function mount(): void
    {
        $today = CarbonImmutable::now($this->displayTimezone());

        $this->dateFrom = $today->startOfMonth()->format('Y-m-d');
        $this->dateTo   = $today->format('Y-m-d');
    }

    /**
     * Livewire hooks: the date inputs are bound with wire:model, so the
     * values are user-controlled. Anything that is not a real Y-m-d date is
     * discarded instead of being passed to the database.
     */
    public function updatedDateFrom(mixed $value): void
    {
        $this->dateFrom = $this->parseDate($value)?->format('Y-m-d');
    }

    public function updatedDateTo(mixed $value): void
    {
        $this->dateTo = $this->parseDate($value)?->format('Y-m-d');
    }

    public function getEmployeeStats(): \Illuminate\Support\Collection
    {
        abort_unless(static::canAccess(), 403);

        $query = StockMovement::query()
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
            ->orderByDesc('total_movements');

        $this->applyDateRange($query);

        $timezone = $this->displayTimezone();

        // Rows are stored in UTC; hand the view a value already converted to
        // the display timezone (the Blade view formats it as-is).
        return $query->get()->each(function ($row) use ($timezone): void {
            if ($row->last_movement) {
                $row->last_movement = CarbonImmutable::parse($row->last_movement, 'UTC')
                    ->setTimezone($timezone)
                    ->format('Y-m-d H:i:s');
            }
        });
    }

    public function getSummary(): array
    {
        abort_unless(static::canAccess(), 403);

        // Every column is qualified with its table: the revenue query joins
        // `products`, which also has created_at / type / deleted_at columns,
        // and an unqualified `created_at` made that query ambiguous (HTTP 500).
        $base = $this->applyDateRange(StockMovement::query());

        $totalMovements = (clone $base)->count();

        $totalAdded = (int) (clone $base)
            ->where('stock_movements.quantity_change', '>', 0)
            ->sum('stock_movements.quantity_change');

        $totalRemoved = abs((int) (clone $base)
            ->where('stock_movements.quantity_change', '<', 0)
            ->sum('stock_movements.quantity_change'));

        $salesRevenue = (float) (clone $base)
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

    /**
     * The selected dates are calendar days in the display timezone; the
     * database stores UTC, so each day boundary is converted to UTC and
     * compared against the indexed column directly.
     */
    protected function applyDateRange(Builder $query): Builder
    {
        if ($from = $this->parseDate($this->dateFrom)) {
            $query->where('stock_movements.created_at', '>=', $from->startOfDay()->utc()->format('Y-m-d H:i:s'));
        }

        if ($to = $this->parseDate($this->dateTo)) {
            $query->where('stock_movements.created_at', '<=', $to->endOfDay()->utc()->format('Y-m-d H:i:s'));
        }

        return $query;
    }

    protected function parseDate(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, $this->displayTimezone());
        } catch (Throwable) {
            return null;
        }

        // Reject overflowed dates such as 2026-02-31.
        return ($date && $date->format('Y-m-d') === $value) ? $date : null;
    }

    /**
     * Presentational only: the selected range in words, for the filter
     * section's description (e.g. "Dec 1, 2026 – Dec 14, 2026 · Africa/Addis_Ababa").
     */
    public function getRangeDescription(): string
    {
        $from = $this->parseDate($this->dateFrom);
        $to = $this->parseDate($this->dateTo);

        $range = match (true) {
            $from && $to => $from->format('M j, Y') . ' – ' . $to->format('M j, Y'),
            (bool) $from => 'From ' . $from->format('M j, Y'),
            (bool) $to => 'Up to ' . $to->format('M j, Y'),
            default => 'All dates',
        };

        return $range . ' · ' . $this->displayTimezone() . ' time';
    }

    protected function displayTimezone(): string
    {
        return (string) (config('app.display_timezone') ?: config('app.timezone', 'UTC'));
    }
}
