<?php

namespace App\Filament\Resources\StockMovements\Pages;

use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Filament\Support\StockMovementForm;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateStockMovement extends CreateRecord
{
    protected static string $resource = StockMovementResource::class;

    protected static ?string $title = 'Record movement';

    protected static ?string $breadcrumb = 'Record movement';

    protected ?string $movementSummary = null;

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Record movement');
    }

    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()->label('Record and add another');
    }

    protected function handleRecordCreation(array $data): Model
    {
        $product = Product::find($data['product_id'] ?? null);

        if (! $product) {
            throw ValidationException::withMessages([
                'data.product_id' => 'Product not found.',
            ]);
        }

        // Errors from the service are re-keyed to "data.<field>" and rethrown,
        // so the page stays on the form with the message under the field.
        $movements = StockMovementForm::submit($data, $product, 'data');

        $this->movementSummary = StockMovementForm::summary($product, $movements);

        // A sale without a chosen lot can be split over several lots (FEFO);
        // the last row carries the product's new total.
        return $movements->last();
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()
            ->success()
            ->title('Movement recorded')
            ->body($this->movementSummary);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
