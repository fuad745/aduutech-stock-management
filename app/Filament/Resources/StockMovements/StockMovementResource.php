<?php

namespace App\Filament\Resources\StockMovements;

use App\Filament\Resources\StockMovements\Pages\CreateStockMovement;
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\Support\PhoneDetail;
use App\Filament\Support\StockMovementForm;
use App\Models\StockMovement;
use App\Services\StockMovementService;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

class StockMovementResource extends Resource
{
    protected static ?string $model = StockMovement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?string $navigationLabel = 'Movements';

    protected static string|UnitEnum|null $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'movement';

    protected static ?string $pluralModelLabel = 'movements';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Movement details')
                ->columns(['default' => 1, 'md' => 2])
                ->columnSpanFull()
                ->schema(StockMovementForm::fields(withProductSelect: true)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                // Phones (below md) show Product + Change only; the type and
                // date move into the product's description line.
                TextColumn::make('created_at')
                    ->label('Date')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->visibleFrom('md'),

                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->color(fn (string $state): string => StockMovementForm::typeColor($state))
                    ->formatStateUsing(fn (string $state): string => StockMovementForm::typeLabel($state))
                    ->sortable()
                    ->visibleFrom('md'),

                TextColumn::make('product.product_name')
                    ->label('Product')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->wrap()
                    ->placeholder('Deleted product')
                    ->description(fn (StockMovement $record) => PhoneDetail::make(always: [
                        // The lot stays visible at every width: it is what a recall needs.
                        $record->batch?->lot_number ? 'Lot ' . $record->batch->lot_number : null,
                    ], phone: [
                        PhoneDetail::badge(StockMovementForm::typeLabel($record->type), StockMovementForm::typeColor($record->type)),
                        PhoneDetail::dateTime($record->created_at, 'M j, H:i'),
                    ])),

                TextColumn::make('quantity_change')
                    ->label('Change')
                    ->alignEnd()
                    ->sortable()
                    ->weight('medium')
                    ->color(fn (int $state): string => $state > 0 ? 'success' : ($state < 0 ? 'danger' : 'gray'))
                    ->formatStateUsing(fn (int $state): string => ($state > 0 ? '+' : ($state < 0 ? '−' : '')) . number_format(abs($state))),

                TextColumn::make('quantity_before')
                    ->label('Before → after')
                    ->alignEnd()
                    ->formatStateUsing(fn ($state, StockMovement $record): string => number_format($record->quantity_before) . ' → ' . number_format($record->quantity_after))
                    ->visibleFrom('2xl'),

                TextColumn::make('total_price')
                    ->label('Sale value')
                    ->alignEnd()
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state, StockMovement $record): string => $record->type === 'removal'
                        ? number_format($record->effective_total, 2) . ' ETB'
                        : '—')
                    ->visibleFrom('xl'),

                TextColumn::make('customer.name')
                    ->label('Customer')
                    ->searchable()
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable()
                    ->visibleFrom('2xl'),

                TextColumn::make('batch.lot_number')
                    ->label('Lot')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visibleFrom('2xl'),

                TextColumn::make('user.name')
                    ->label('Employee')
                    ->searchable()
                    ->placeholder('System')
                    ->sortable()
                    ->visibleFrom('xl'),

                TextColumn::make('note')
                    ->label('Note')
                    ->placeholder('—')
                    ->limit(40)
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('Movement type')
                    ->options(StockMovementForm::LEDGER_TYPES),

                SelectFilter::make('user_id')
                    ->label('Employee')
                    ->relationship('user', 'name')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('product_id')
                    ->label('Product')
                    ->relationship('product', 'product_name')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('customer_id')
                    ->label('Customer')
                    ->relationship('customer', 'name')
                    ->searchable()
                    ->preload(),

                Filter::make('date_range')
                    ->schema([
                        DatePicker::make('from')->label('From date'),
                        DatePicker::make('until')->label('To date'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->where('created_at', '>=', \App\Support\LocalTime::dayBoundsUtc($date)[0]))
                            ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->where('created_at', '<=', \App\Support\LocalTime::dayBoundsUtc($date)[1]));
                    }),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->label('Remove')
                    ->iconButton()
                    ->tooltip('Remove movement')
                    ->modalHeading('Remove movement')
                    ->modalDescription('Removing this movement reverts the product and lot quantities. This cannot be undone.')
                    ->action(function (StockMovement $record): void {
                        app(StockMovementService::class)->deleteMovement($record);

                        Notification::make()
                            ->title('Movement removed')
                            ->body('Stock quantities have been reverted.')
                            ->success()
                            ->send();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->label('Remove selected')
                        ->modalHeading('Remove selected movements')
                        ->modalDescription('Removing these movements reverts the product and lot quantities. This cannot be undone.')
                        ->action(function (Collection $records): void {
                            app(StockMovementService::class)->deleteMovements($records);

                            Notification::make()
                                ->title('Selected movements removed')
                                ->body('Stock quantities have been reverted.')
                                ->success()
                                ->send();
                        }),
                ]),
            ])
            ->emptyStateIcon('heroicon-o-arrows-right-left')
            ->emptyStateHeading('No movements yet')
            ->emptyStateDescription('Record a sale, a restock or a quantity correction and it will appear here.');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListStockMovements::route('/'),
            'create' => CreateStockMovement::route('/create'),
        ];
    }
}
