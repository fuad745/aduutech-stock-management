<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Models\StockMovement;
use App\Services\StockMovementService;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class StockMovementsRelationManager extends RelationManager
{
    protected static string $relationship = 'stockMovements';

    protected static ?string $title = 'Stock & Sales History';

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

                TextColumn::make('quantity_before')
                    ->label('Before')
                    ->numeric()
                    ->alignCenter(),

                TextColumn::make('quantity_after')
                    ->label('After')
                    ->numeric()
                    ->alignCenter(),

                TextColumn::make('quantity_change')
                    ->label('Change')
                    ->alignCenter()
                    ->color(fn (int $state): string => $state > 0 ? 'success' : ($state < 0 ? 'danger' : 'gray'))
                    ->formatStateUsing(fn (int $state): string => ($state > 0 ? '+' : '') . number_format($state)),

                TextColumn::make('total_price')
                    ->label('Sale Total')
                    ->alignEnd()
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state, StockMovement $record): string => $record->type === 'removal'
                        ? number_format($record->effective_total, 2) . ' ETB'
                        : '—'),

                TextColumn::make('batch.lot_number')
                    ->label('Lot')
                    ->placeholder('—'),

                TextColumn::make('customer.name')
                    ->label('Customer')
                    ->placeholder('—'),

                TextColumn::make('user.name')
                    ->label('Employee')
                    ->placeholder('—'),

                TextColumn::make('note')
                    ->placeholder('—')
                    ->wrap(),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->label('Remove')
                    ->modalHeading('Remove Movement')
                    ->modalDescription('Removing this movement will revert the product and batch stock quantities. Are you sure?')
                    ->action(function (StockMovement $record): void {
                        app(StockMovementService::class)->deleteMovement($record);

                        Notification::make()
                            ->title('Movement removed & stock reverted')
                            ->success()
                            ->send();
                    }),
            ])
            ->paginated([10, 25, 50]);
    }
}
