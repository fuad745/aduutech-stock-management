<?php

namespace App\Filament\Actions;

use App\Filament\Support\StockMovementForm;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;

class AdjustStockAction
{
    public static function make(?callable $afterCallback = null): Action
    {
        return Action::make('adjust_stock')
            ->label('Record movement')
            ->icon('heroicon-o-arrows-right-left')
            ->color('warning')
            // Hidden actions cannot be mounted or called, so this is the gate;
            // StockMovementForm::submit() re-checks before writing.
            ->visible(fn (): bool => (bool) auth()->user()?->canManageStock())
            ->modalHeading(fn ($record) => $record ? "Record movement: {$record->product_name}" : 'Record movement')
            ->modalDescription(fn ($record) => $record ? 'In stock: ' . number_format((int) $record->quantity) . ' · Unit price: ' . number_format((float) $record->price, 2) . ' ETB' : null)
            ->modalSubmitActionLabel('Record movement')
            ->schema(StockMovementForm::fields(withProductSelect: false))
            ->action(function (array $data, Product $record, Schema $schema) use ($afterCallback): void {
                // A ValidationException from the service is re-keyed to the
                // modal's fields and rethrown: Filament rolls back, keeps the
                // modal open and shows the message under the field.
                $movements = StockMovementForm::submit($data, $record, $schema->getStatePath());

                Notification::make()
                    ->title('Movement recorded')
                    ->body(StockMovementForm::summary($record, $movements))
                    ->success()
                    ->send();

                if ($afterCallback) {
                    $afterCallback($movements->last());
                }
            });
    }
}
