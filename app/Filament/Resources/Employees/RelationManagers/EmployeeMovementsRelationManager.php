<?php

namespace App\Filament\Resources\Employees\RelationManagers;

use App\Models\StockMovement;
use App\Services\StockMovementService;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class EmployeeMovementsRelationManager extends RelationManager
{
    protected static string $relationship = 'stockMovements';

    protected static ?string $title = 'Sales & Stock Movements';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Date')
                    ->dateTime('M d, Y H:i')
                    ->sortable(),

                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'initial'    => 'info',
                        'addition'   => 'success',
                        'removal'    => 'danger',
                        'adjustment' => 'warning',
                        default      => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'removal'    => 'Sale / Out',
                        'addition'   => 'Stock In',
                        'initial'    => 'Initial',
                        'adjustment' => 'Adjustment',
                        default      => ucfirst($state),
                    }),

                TextColumn::make('product.product_name')
                    ->label('Product')
                    ->searchable()
                    ->sortable()
                    ->weight('medium'),

                TextColumn::make('quantity_change')
                    ->label('Qty Change')
                    ->alignCenter()
                    ->color(fn (int $state): string => $state > 0 ? 'success' : ($state < 0 ? 'danger' : 'gray'))
                    ->formatStateUsing(fn (int $state): string => ($state > 0 ? '+' : '') . number_format($state)),

                TextColumn::make('quantity_before')
                    ->label('Before → After')
                    ->alignCenter()
                    ->formatStateUsing(fn ($state, StockMovement $record): string => number_format($record->quantity_before) . ' → ' . number_format($record->quantity_after)),

                TextColumn::make('total_price')
                    ->label('Sale Value')
                    ->alignEnd()
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state, StockMovement $record): string => $record->type === 'removal'
                        ? number_format($record->effective_total, 2) . ' ETB'
                        : '—'),

                TextColumn::make('customer.name')
                    ->label('Customer')
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('batch.lot_number')
                    ->label('Lot')
                    ->placeholder('—'),

                TextColumn::make('note')
                    ->placeholder('—')
                    ->limit(35)
                    ->wrap(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('Report Type')
                    ->options([
                        'removal'    => 'Sales / Stock Out',
                        'addition'   => 'Stock In',
                        'adjustment' => 'Adjustments',
                        'initial'    => 'Initial Stock',
                    ]),

                Filter::make('date_range')
                    ->schema([
                        DatePicker::make('from')->label('From Date'),
                        DatePicker::make('until')->label('Until Date'),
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
                    ->modalHeading('Remove Movement / Sale')
                    ->modalDescription('Removing this record will revert the product and batch stock quantities. Continue?')
                    ->action(function (StockMovement $record): void {
                        app(StockMovementService::class)->deleteMovement($record);

                        Notification::make()
                            ->title('Movement removed & stock reverted')
                            ->success()
                            ->send();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->label('Remove Selected')
                        ->action(function (Collection $records): void {
                            app(StockMovementService::class)->deleteMovements($records);

                            Notification::make()
                                ->title('Selected movements removed & stock reverted')
                                ->success()
                                ->send();
                        }),
                ]),
            ])
            ->paginated([10, 25, 50]);
    }
}
