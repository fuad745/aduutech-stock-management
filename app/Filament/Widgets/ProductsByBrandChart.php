<?php

namespace App\Filament\Widgets;

use App\Models\Product;
use Filament\Widgets\ChartWidget;

class ProductsByBrandChart extends ChartWidget
{
    protected static ?int $sort = 4;

    protected ?string $heading = 'Products by brand';

    protected ?string $description = 'Number of products for the largest brands.';

    protected ?string $maxHeight = '260px';

    protected int | string | array $columnSpan = 'full';

    public static function canView(): bool
    {
        // Any signed-in, active user (admin, storekeeper or viewer).
        return auth()->user()?->isActive() ?? false;
    }

    protected function getData(): array
    {
        $data = Product::query()
            ->selectRaw('brand, COUNT(*) as total')
            ->groupBy('brand')
            ->orderByDesc('total')
            ->limit(8)
            ->get();

        return [
            'datasets' => [
                [
                    'label' => 'Products',
                    'data' => $data->pluck('total')->all(),
                    // Amber 500, the panel's primary colour.
                    'backgroundColor' => '#f59e0b',
                    'borderWidth' => 0,
                    'borderRadius' => 4,
                    'maxBarThickness' => 24,
                ],
            ],
            'labels' => $data
                ->map(fn ($row): string => filled($row->brand) ? (string) $row->brand : 'No brand')
                ->all(),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    /**
     * Horizontal bars: brand names stay readable on a phone and counts are
     * compared on a common baseline.
     */
    protected function getOptions(): array
    {
        return [
            'indexAxis' => 'y',
            'maintainAspectRatio' => false,
            'plugins' => [
                'legend' => ['display' => false],
            ],
            'scales' => [
                'x' => [
                    'beginAtZero' => true,
                    'ticks' => ['precision' => 0],
                ],
                'y' => [
                    'grid' => ['display' => false],
                ],
            ],
        ];
    }
}
