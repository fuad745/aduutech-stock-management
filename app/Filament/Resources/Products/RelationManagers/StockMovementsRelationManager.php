<?php

namespace App\Filament\Resources\Products\RelationManagers;

use App\Filament\Support\PhoneDetail;
use App\Filament\Support\StockMovementForm;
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

    protected static ?string $title = 'Movements';

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                // Phones (below md) show Date + Change; type and the
                // before → after quantities move under the date.
                TextColumn::make('created_at')
                    ->label('Date')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->description(fn (StockMovement $record) => PhoneDetail::make(phone: [
                        PhoneDetail::badge(StockMovementForm::typeLabel($record->type), StockMovementForm::typeColor($record->type)),
                        number_format($record->quantity_before) . ' → ' . number_format($record->quantity_after),
                    ])),

                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->color(fn (string $state): string => StockMovementForm::typeColor($state))
                    ->formatStateUsing(fn (string $state): string => StockMovementForm::typeLabel($state))
                    ->visibleFrom('md'),

                TextColumn::make('quantity_change')
                    ->label('Change')
                    ->alignEnd()
                    ->weight('medium')
                    ->color(fn (int $state): string => $state > 0 ? 'success' : ($state < 0 ? 'danger' : 'gray'))
                    ->formatStateUsing(fn (int $state): string => ($state > 0 ? '+' : ($state < 0 ? '−' : '')) . number_format(abs($state))),

                TextColumn::make('quantity_before')
                    ->label('Before')
                    ->numeric()
                    ->alignEnd()
                    ->visibleFrom('md'),

                TextColumn::make('quantity_after')
                    ->label('After')
                    ->numeric()
                    ->alignEnd()
                    ->visibleFrom('md'),

                TextColumn::make('total_price')
                    ->label('Sale value')
                    ->alignEnd()
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state, StockMovement $record): string => $record->type === 'removal'
                        ? number_format($record->effective_total, 2) . ' ETB'
                        : '—')
                    ->visibleFrom('md'),

                TextColumn::make('batch.lot_number')
                    ->label('Lot')
                    ->placeholder('—')
                    ->visibleFrom('md'),

                TextColumn::make('customer.name')
                    ->label('Customer')
                    ->placeholder('—')
                    ->visibleFrom('md'),

                TextColumn::make('user.name')
                    ->label('Employee')
                    ->placeholder('System')
                    ->visibleFrom('md'),

                TextColumn::make('note')
                    ->label('Note')
                    ->placeholder('—')
                    ->wrap()
                    ->visibleFrom('md'),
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
            ->emptyStateIcon('heroicon-o-arrows-right-left')
            ->emptyStateHeading('No movements yet')
            ->emptyStateDescription('Sales, restocks and corrections for this product will appear here.')
            ->paginated([10, 25, 50]);
    }
}
