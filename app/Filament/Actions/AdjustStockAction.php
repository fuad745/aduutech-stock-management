<?php

namespace App\Filament\Actions;

use App\Filament\Support\FormattedNumberInput;
use App\Models\Batch;
use App\Models\Customer;
use App\Models\Product;
use App\Services\StockMovementService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

class AdjustStockAction
{
    public static function make(?callable $afterCallback = null): Action
    {
        return Action::make('adjust_stock')
            ->label('Move / Sell Stock')
            ->icon('heroicon-o-arrows-right-left')
            ->color('warning')
            ->modalHeading(fn ($record) => $record ? "Stock Movement — {$record->product_name}" : 'Stock Movement')
            ->modalDescription(fn ($record) => $record ? 'Current stock: ' . number_format((int) $record->quantity) . ' units · Unit price: ' . number_format((float) $record->price, 2) . ' ETB' : null)
            ->schema([
                Select::make('movement_type')
                    ->label('Movement Type')
                    ->options([
                        'removal'  => 'Sale / Stock Out (Remove)',
                        'addition' => 'Restock / Stock In (Add)',
                        'set'      => 'Set Exact Quantity (Adjustment)',
                    ])
                    ->default('removal')
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state, $set, $record): void {
                        if ($state === 'removal' && $record) {
                            $price = (float) $record->price;
                            $set('unit_price', $price > 0 ? number_format($price, floor($price) == $price ? 0 : 2, '.', ',') : '0');
                        }
                    }),

                Select::make('batch_id')
                    ->label('Batch / Lot (FEFO)')
                    ->placeholder('Select batch (optional)')
                    ->visible(fn ($get) => in_array($get('movement_type'), ['removal', 'addition'], true))
                    ->searchable()
                    ->options(function ($get, $record) {
                        if (! $record instanceof Product) {
                            return [];
                        }

                        $query = Batch::where('product_id', $record->id)->orderBy('expiry_date');
                        if ($get('movement_type') === 'removal') {
                            $query->inStock();
                        }

                        return $query->get()
                            ->mapWithKeys(fn (Batch $b) => [
                                $b->id => $b->lot_number
                                    . ($b->expiry_date ? ' (exp: ' . $b->expiry_date->format('d/m/Y') . ')' : '')
                                    . ' — qty: ' . number_format((int) $b->quantity),
                            ])
                            ->all();
                    }),

                Select::make('customer_id')
                    ->label('Customer / Facility')
                    ->placeholder('Select buyer / recipient (optional)')
                    ->visible(fn ($get) => $get('movement_type') === 'removal')
                    ->searchable()
                    ->options(fn () => Customer::orderBy('name')->pluck('name', 'id')->all()),

                FormattedNumberInput::make('quantity', allowDecimals: false, min: 0)
                    ->label(fn ($get) => $get('movement_type') === 'set' ? 'New Exact Quantity' : 'Quantity')
                    ->rule(fn ($get) => function (string $attribute, $value, \Closure $fail) use ($get): void {
                        $qty = FormattedNumberInput::parse($value, false);
                        if ($qty !== null && $get('movement_type') !== 'set' && $qty < 1) {
                            $fail('Quantity must be at least 1.');
                        }
                    })
                    ->required(),

                FormattedNumberInput::make('unit_price', allowDecimals: true, min: 0)
                    ->label('Unit Selling Price (ETB)')
                    ->prefix('ETB')
                    ->visible(fn ($get) => $get('movement_type') === 'removal')
                    ->default(fn ($record) => $record ? number_format((float) $record->price, floor((float) $record->price) == (float) $record->price ? 0 : 2, '.', ',') : null)
                    ->helperText('Defaults to the product price. Total is calculated automatically.'),

                Textarea::make('note')
                    ->label('Reason / Note')
                    ->rows(2)
                    ->maxLength(255),
            ])
            ->action(function (array $data, Product $record) use ($afterCallback): void {
                $qty = (int) FormattedNumberInput::parse($data['quantity'] ?? 0, false);
                $unitPrice = isset($data['unit_price'])
                    ? FormattedNumberInput::parse($data['unit_price'], true)
                    : null;

                try {
                    $movement = app(StockMovementService::class)->recordMovement(
                        product: $record,
                        movementType: $data['movement_type'],
                        quantity: $qty,
                        batchId: ! empty($data['batch_id']) ? (int) $data['batch_id'] : null,
                        customerId: ! empty($data['customer_id']) ? (int) $data['customer_id'] : null,
                        unitPrice: $unitPrice !== null ? (float) $unitPrice : null,
                        note: $data['note'] ?? null,
                    );

                    Notification::make()
                        ->title('Stock movement recorded')
                        ->body("{$record->product_name}: " . ($movement->quantity_change > 0 ? '+' : '') . number_format($movement->quantity_change) . ' units (New stock: ' . number_format($movement->quantity_after) . ')')
                        ->success()
                        ->send();

                    if ($afterCallback) {
                        $afterCallback($movement);
                    }
                } catch (ValidationException $e) {
                    $firstError = collect($e->errors())->flatten()->first() ?? 'Could not record stock movement.';
                    Notification::make()
                        ->title('Movement blocked')
                        ->body($firstError)
                        ->danger()
                        ->send();
                }
            });
    }
}
