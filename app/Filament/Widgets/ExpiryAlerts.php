<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Batches\BatchResource;
use App\Models\Batch;
use Carbon\CarbonImmutable;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Builder;

/**
 * Expiry alerts for lots that still hold stock. The widget is not rendered at
 * all while there is nothing to report, and only non-empty buckets are shown.
 */
class ExpiryAlerts extends BaseWidget
{
    protected static ?int $sort = 3;

    protected ?string $heading = 'Expiry alerts';

    protected ?string $description = 'Batches in stock that have expired or expire within 90 days.';

    protected int | string | array $columnSpan = 'full';

    /**
     * @var int | array<string, ?int> | null
     */
    protected int | array | null $columns = [
        'default' => 2,
        'lg' => 4,
    ];

    public static function canView(): bool
    {
        // Any signed-in, active user (admin, storekeeper or viewer) ...
        if (! (auth()->user()?->isActive() ?? false)) {
            return false;
        }

        // ... and only when at least one bucket would be non-zero.
        return static::bucket(null, 90)->exists();
    }

    protected function getStats(): array
    {
        $url = BatchResource::getUrl('index');

        $buckets = [
            ['Expired', static::bucket(null, -1)->count(), 'Still in stock', 'danger', 'heroicon-o-x-circle'],
            ['Within 30 days', static::bucket(0, 30)->count(), 'Use or sell first', 'danger', 'heroicon-o-exclamation-circle'],
            ['31–60 days', static::bucket(31, 60)->count(), 'Plan ahead', 'warning', 'heroicon-o-clock'],
            ['61–90 days', static::bucket(61, 90)->count(), 'Keep an eye on', 'gray', 'heroicon-o-calendar-days'],
        ];

        $stats = [];

        foreach ($buckets as [$label, $count, $description, $color, $icon]) {
            if ($count < 1) {
                continue;
            }

            $stats[] = Stat::make($label, number_format($count) . ' ' . ($count === 1 ? 'batch' : 'batches'))
                ->description($description)
                ->descriptionColor($color)
                ->icon($icon)
                ->url($url);
        }

        return $stats;
    }

    /**
     * In-stock lots whose expiry date falls between today + $fromDays and
     * today + $toDays (inclusive; null = open start). "Today" is the calendar
     * day in the display timezone; expiry_date is a plain DATE column.
     */
    protected static function bucket(?int $fromDays, int $toDays): Builder
    {
        $timezone = (string) (config('app.display_timezone') ?: config('app.timezone', 'UTC'));
        $today = CarbonImmutable::now($timezone)->startOfDay();

        $query = Batch::query()
            ->where('quantity', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', $today->addDays($toDays)->format('Y-m-d'));

        if ($fromDays !== null) {
            $query->whereDate('expiry_date', '>=', $today->addDays($fromDays)->format('Y-m-d'));
        }

        return $query;
    }
}
