<?php

namespace App\Filament\Resources\Products\Tables;

use App\Filament\Actions\AdjustStockAction;
use App\Filament\Support\PhoneDetail;
use App\Models\Product;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;

class ProductsTable
{
    /** Same threshold as the dashboard (InventoryStats::LOW_STOCK_THRESHOLD). */
    public const LOW_STOCK_THRESHOLD = 5;

    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                // Phones (below md) show Product + In stock; brand and model
                // sit under the name, with the price added on phones.
                TextColumn::make('product_name')
                    ->label('Product')
                    ->searchable(['product_name', 'brand', 'model'])
                    ->sortable()
                    ->weight('medium')
                    ->wrap()
                    ->description(fn (Product $record) => PhoneDetail::make(
                        always: [$record->brand, $record->model],
                        phone: [number_format((float) $record->price, 2) . ' ETB'],
                    )),
                TextColumn::make('type')
                    ->label('Type')
                    ->searchable()
                    ->placeholder('—')
                    ->visibleFrom('xl'),
                TextColumn::make('quantity')
                    ->label('In stock')
                    ->numeric()
                    ->sortable()
                    ->alignEnd()
                    ->badge()
                    ->color(fn ($state): string => match (true) {
                        (int) $state <= 0 => 'danger',
                        (int) $state <= self::LOW_STOCK_THRESHOLD => 'warning',
                        default => 'gray',
                    })
                    ->icon(fn ($state): ?string => match (true) {
                        (int) $state <= 0 => 'heroicon-m-no-symbol',
                        (int) $state <= self::LOW_STOCK_THRESHOLD => 'heroicon-m-exclamation-triangle',
                        default => null,
                    })
                    ->tooltip(fn ($state): ?string => match (true) {
                        (int) $state <= 0 => 'Out of stock',
                        (int) $state <= self::LOW_STOCK_THRESHOLD => 'Low stock',
                        default => null,
                    }),
                TextColumn::make('price')
                    ->label('Price')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 2) . ' ETB')
                    ->sortable()
                    ->alignEnd()
                    ->visibleFrom('md'),
                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visibleFrom('md'),
                TextColumn::make('updated_at')
                    ->label('Updated')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visibleFrom('md'),
            ])
            ->filters([
            SelectFilter::make('brand')
                ->options(fn () => \App\Models\Product::query()->select('brand')->distinct()->pluck('brand', 'brand')->all()),
            SelectFilter::make('type')
                ->options([
                    'Dialysis consumables' => 'Dialysis consumables',
                    'Medical devices' => 'Medical devices',
                    'Reagents' => 'Reagents',

                ]),
            TernaryFilter::make('has_image')
                ->label('Has image')
                ->trueLabel('With image')
                ->falseLabel('Without image')
                ->queries(
                    true: fn (Builder $query) => $query->whereNotNull('image')->where('image', '!=', ''),
                    false: fn (Builder $query) => $query->whereNull('image')->orWhere('image', ''),
                    blank: fn (Builder $query) => $query,
                ),
            SelectFilter::make('stock')
                ->label('Stock status')
                ->options([
                    'out' => 'Out of stock',
                    'low' => 'Low stock (≤ 5)',
                    'in' => 'In stock (> 5)',
                ])
                ->query(function (Builder $query, array $data): Builder {
                    return match ($data['value'] ?? null) {
                        // <= 0, like the dashboard's "Out of stock" stat that links here.
                        'out' => $query->where('quantity', '<=', 0),
                        'low' => $query->whereBetween('quantity', [1, 5]),
                        'in' => $query->where('quantity', '>', 5),
                        default => $query,
                    };
                }),
            ])
            ->recordActions([
                // Icon-only on phones, labelled from md up.
                AdjustStockAction::make()
                    ->button()
                    ->outlined()
                    ->size('sm')
                    ->labeledFrom('md'),
                ActionGroup::make([
                    ViewAction::make(),
                    EditAction::make(),
                ])->tooltip('More actions'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateIcon('heroicon-o-cube')
            ->emptyStateHeading('No products yet')
            ->emptyStateDescription('Add a product to start tracking its stock.');
    }
}
