<?php

namespace App\Filament\Resources\Batches\Pages;

use App\Filament\Resources\Batches\BatchResource;
use App\Models\Batch;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditBatch extends EditRecord
{
    protected static string $resource = BatchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make()
                ->before(function (DeleteAction $action, Batch $record): void {
                    // Re-read: the quantity may have changed since the page loaded.
                    $quantity = (int) Batch::whereKey($record->getKey())->value('quantity');

                    if ($quantity > 0) {
                        Notification::make()
                            ->title('This lot still has stock')
                            ->body('Lot ' . $record->lot_number . ' holds ' . number_format($quantity) . ' unit(s). Sell or issue the stock, or set the lot to 0 in a Stock Count, before deleting it.')
                            ->danger()
                            ->persistent()
                            ->send();

                        $action->cancel();
                    }
                }),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // Never written from the edit form (the fields are disabled; this
        // covers tampered requests). Quantity changes go through
        // StockMovementService so they always have a movement row.
        unset($data['quantity'], $data['product_id'], $data['stock_mode']);

        return $data;
    }
}
