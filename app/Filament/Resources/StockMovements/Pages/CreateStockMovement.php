<?php

namespace App\Filament\Resources\StockMovements\Pages;

use App\Filament\Resources\StockMovements\StockMovementResource;
use App\Filament\Support\FormattedNumberInput;
use App\Models\Product;
use App\Services\StockMovementService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateStockMovement extends CreateRecord
{
    protected static string $resource = StockMovementResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $product = Product::findOrFail($data['product_id']);
        $qty = (int) FormattedNumberInput::parse($data['quantity'] ?? 0, false);
        $unitPrice = isset($data['unit_price'])
            ? FormattedNumberInput::parse($data['unit_price'], true)
            : null;

        try {
            return app(StockMovementService::class)->recordMovement(
                product: $product,
                movementType: $data['movement_type'],
                quantity: $qty,
                batchId: ! empty($data['batch_id']) ? (int) $data['batch_id'] : null,
                customerId: ! empty($data['customer_id']) ? (int) $data['customer_id'] : null,
                unitPrice: $unitPrice !== null ? (float) $unitPrice : null,
                note: $data['note'] ?? null,
            );
        } catch (ValidationException $e) {
            $firstError = collect($e->errors())->flatten()->first() ?? 'Could not record stock movement.';
            Notification::make()
                ->title('Movement blocked')
                ->body($firstError)
                ->danger()
                ->send();

            throw $e;
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
