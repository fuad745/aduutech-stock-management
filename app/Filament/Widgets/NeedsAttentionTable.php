<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Products\ProductResource;
use App\Models\Product;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

class NeedsAttentionTable extends TableWidget
{
    protected static ?int $sort = 2;

    protected int | string | array $columnSpan = 'full';

    public static function canView(): bool
    {
        // Any signed-in, active user (admin, storekeeper or viewer).
        return auth()->user()?->isActive() ?? false;
    }

    public function table(Table $table): Table
    {
        $threshold = InventoryStats::LOW_STOCK_THRESHOLD;

        return $table
            ->heading('Needs attention')
            ->description("Products that are out of stock or have {$threshold} or fewer left.")
            ->query(
                Product::query()
                    ->where('quantity', '<=', $threshold)
                    ->orderBy('quantity')
                    ->orderBy('product_name')
            )
            ->columns([
                TextColumn::make('product_name')
                    ->label('Product')
                    ->weight('medium')
                    ->wrap(),
                TextColumn::make('brand')
                    ->label('Brand')
                    ->placeholder('—')
                    ->visibleFrom('sm'),
                TextColumn::make('quantity')
                    ->label('Quantity')
                    ->numeric()
                    ->alignEnd(),
                TextColumn::make('stock_status')
                    ->label('Status')
                    ->state(fn (Product $record): string => $record->quantity <= 0 ? 'Out of stock' : 'Low stock')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Out of stock' ? 'danger' : 'warning'),
            ])
            ->recordUrl(fn (Product $record): string => ProductResource::getUrl('view', ['record' => $record]))
            ->paginated([5, 10, 25])
            ->defaultPaginationPageOption(5)
            ->emptyStateIcon('heroicon-o-check-circle')
            ->emptyStateHeading('Nothing needs attention')
            ->emptyStateDescription("Every product has more than {$threshold} in stock.");
    }
}
