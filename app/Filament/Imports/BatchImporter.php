<?php

namespace App\Filament\Imports;

use App\Filament\Support\FormattedNumberInput;
use App\Models\Batch;
use App\Models\Product;
use App\Services\StockMovementService;
use Carbon\Carbon;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Filament\Forms\Components\Radio;
use Illuminate\Validation\ValidationException;

/**
 * Imports lots from CSV. Every row goes through
 * StockMovementService::createBatch() — the same path as the batch form — so
 * the product total and the movement ledger stay consistent.
 *
 * A row fails (with a readable reason in the failed-rows CSV) when the product
 * is unknown, deleted or ambiguous, or when the lot already exists for that
 * product. Existing lots are never overwritten.
 */
class BatchImporter extends Importer
{
    protected static ?string $model = Batch::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('product_name')
                ->label('Product Name')
                ->requiredMapping()
                ->rules(['required', 'string', 'max:255'])
                ->example('Dialyzer F8')
                // The product is resolved (and checked) in resolveRecord().
                ->fillRecordUsing(fn () => null),
            ImportColumn::make('lot_number')
                ->requiredMapping()
                ->rules(['required', 'string', 'max:255'])
                ->example('LOT-2026-001'),
            ImportColumn::make('expiry_date')
                ->castStateUsing(fn ($state) => static::castDate($state))
                ->rules(['nullable', 'date_format:Y-m-d'])
                ->example('2027-12-31'),
            ImportColumn::make('supplier')
                ->rules(['nullable', 'string', 'max:255']),
            ImportColumn::make('received_date')
                ->castStateUsing(fn ($state) => static::castDate($state))
                ->rules(['nullable', 'date_format:Y-m-d'])
                ->example('2026-12-01'),
            ImportColumn::make('landed_cost')
                ->castStateUsing(fn ($state) => blank($state) ? null : (FormattedNumberInput::parse($state, true) ?? $state))
                ->rules(['nullable', 'numeric', 'min:0', 'max:' . FormattedNumberInput::MAX_DECIMAL_10_2])
                ->example('1250.00'),
            ImportColumn::make('storage_condition')
                ->rules(['nullable', 'string', 'max:255']),
            ImportColumn::make('quantity')
                ->requiredMapping()
                ->castStateUsing(fn ($state) => blank($state) ? $state : (FormattedNumberInput::parse($state, false) ?? $state))
                ->rules(['required', 'integer', 'min:0', 'max:' . StockMovementService::MAX_QUANTITY])
                ->example('100'),
        ];
    }

    public static function getOptionsFormComponents(): array
    {
        return [
            Radio::make('stock_mode')
                ->label('How do these lots relate to the current stock?')
                ->options([
                    StockMovementService::BATCH_NEW_STOCK       => 'New stock received',
                    StockMovementService::BATCH_ALREADY_COUNTED => 'Already counted in current stock',
                ])
                ->descriptions([
                    StockMovementService::BATCH_NEW_STOCK       => 'Each product\'s stock on hand increases by the imported quantity.',
                    StockMovementService::BATCH_ALREADY_COUNTED => 'Stock on hand stays the same; rows that exceed a product\'s not-yet-assigned stock fail.',
                ])
                ->default(StockMovementService::BATCH_NEW_STOCK)
                ->required(),
        ];
    }

    public function resolveRecord(): ?Batch
    {
        $name = trim((string) ($this->data['product_name'] ?? ''));
        $lot = trim((string) ($this->data['lot_number'] ?? ''));

        if ($name === '') {
            throw new RowImportFailedException('Product name is empty.');
        }

        if ($lot === '') {
            throw new RowImportFailedException('Lot number is empty.');
        }

        $matches = Product::withTrashed()->where('product_name', $name)->get(['id', 'deleted_at']);
        $active = $matches->whereNull('deleted_at');

        if ($active->count() > 1) {
            throw new RowImportFailedException("{$active->count()} products are named \"{$name}\", so the lot cannot be matched to one of them. Rename the products or add this lot by hand.");
        }

        if ($active->isEmpty()) {
            throw new RowImportFailedException($matches->isNotEmpty()
                ? "Product \"{$name}\" has been deleted. Restore it or correct the product name."
                : "No product named \"{$name}\" exists. The name must match the product exactly.");
        }

        $productId = $active->first()->id;

        $existing = Batch::withTrashed()
            ->where('product_id', $productId)
            ->where('lot_number', $lot)
            ->first();

        if ($existing) {
            throw new RowImportFailedException("Lot {$lot} already exists for \"{$name}\"" . ($existing->trashed() ? ' (archived)' : '')
                . '. It was not changed. To add stock to it, record a Stock In movement against that lot.');
        }

        $batch = new Batch;
        $batch->product_id = $productId;

        return $batch;
    }

    public function saveRecord(): void
    {
        $attributes = $this->record->only([
            'product_id',
            'lot_number',
            'expiry_date',
            'supplier',
            'received_date',
            'landed_cost',
            'storage_condition',
            'quantity',
        ]);
        $attributes['lot_number'] = trim((string) $attributes['lot_number']);

        try {
            $this->record = app(StockMovementService::class)->createBatch(
                $attributes,
                $this->options['stock_mode'] ?? StockMovementService::BATCH_NEW_STOCK,
                note: 'CSV import: ' . $this->import->file_name,
                userId: $this->import->user_id,
            );
        } catch (ValidationException $e) {
            throw new RowImportFailedException(collect($e->errors())->flatten()->implode(' '));
        }
    }

    /**
     * No queue worker on the production host: run the import inside the
     * request. Filament then shows the result as a normal (session)
     * notification instead of a database notification.
     */
    public function getJobConnection(): ?string
    {
        return 'sync';
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        $body = 'Batch import complete. ' . number_format($import->successful_rows) . ' ' . str('row')->plural($import->successful_rows) . ' imported.';

        if ($failedRowsCount = $import->getFailedRowsCount()) {
            $body .= ' ' . number_format($failedRowsCount) . ' ' . str('row')->plural($failedRowsCount) . ' failed — download the failed rows to see why.';
        }

        return $body;
    }

    /**
     * Accepts 2027-12-31, 31/12/2027 and 31-12-2027 (day first — never the
     * ambiguous US month-first order). Anything else is left as typed so the
     * validation rule rejects the row.
     */
    protected static function castDate(mixed $state): mixed
    {
        if (blank($state)) {
            return null;
        }

        $state = trim((string) $state);

        if (! preg_match('/^(\d{4}-\d{1,2}-\d{1,2}|\d{1,2}[\/-]\d{1,2}[\/-]\d{4})$/', $state)) {
            return $state;
        }

        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $state);
            $errors = \DateTime::getLastErrors();

            if ($date && ! ($errors['warning_count'] ?? 0) && ! ($errors['error_count'] ?? 0)) {
                return Carbon::instance($date)->format('Y-m-d');
            }
        }

        return $state;
    }
}
