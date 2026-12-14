<?php

namespace App\Filament\Resources\Batches\Pages;

use App\Filament\Resources\Batches\BatchResource;
use App\Filament\Support\StockMovementForm;
use App\Services\StockMovementService;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateBatch extends CreateRecord
{
    protected static string $resource = BatchResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        abort_unless(auth()->user()?->canManageStock(), 403);

        $mode = $data['stock_mode'] ?? StockMovementService::BATCH_NEW_STOCK;
        unset($data['stock_mode']);

        try {
            // Creates the lot, adjusts the product total when it is new stock,
            // and writes the movement — all in one transaction.
            return app(StockMovementService::class)->createBatch($data, $mode);
        } catch (ValidationException $e) {
            throw StockMovementForm::forStatePath($e, 'data');
        }
    }
}
