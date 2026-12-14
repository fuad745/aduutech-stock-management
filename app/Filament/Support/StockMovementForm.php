<?php

namespace App\Filament\Support;

use App\Models\Batch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\StockMovementService;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The one definition of the "Record movement" form, used by both the
 * Movements create page and the "Record movement" product action.
 */
class StockMovementForm
{
    public const TYPES = [
        'removal'  => 'Sale / stock out',
        'addition' => 'Restock / stock in',
        'set'      => 'Set exact quantity',
    ];

    /** Labels for the movement types stored in the ledger (tables, filters, badges). */
    public const LEDGER_TYPES = [
        'removal'    => 'Sale / stock out',
        'addition'   => 'Restock / stock in',
        'adjustment' => 'Adjustment',
        'initial'    => 'Initial stock',
    ];

    public static function typeLabel(?string $type): string
    {
        return self::LEDGER_TYPES[$type] ?? ucfirst((string) $type);
    }

    public static function typeColor(?string $type): string
    {
        return match ($type) {
            'initial'    => 'info',
            'addition'   => 'success',
            'removal'    => 'danger',
            'adjustment' => 'warning',
            default      => 'gray',
        };
    }

    /**
     * @param  bool  $withProductSelect  true on the standalone page; false when
     *                                   the form runs against a Product record.
     * @return array<int, \Filament\Schemas\Components\Component>
     */
    public static function fields(bool $withProductSelect = false): array
    {
        $product = static fn ($get, $record): ?Product => $record instanceof Product
            ? $record
            : static::findProduct($get('product_id'));

        $fillPrice = static function ($set, ?Product $p): void {
            if ($p) {
                $set('unit_price', static::formatPrice($p->price));
            }
        };

        $fields = [];

        if ($withProductSelect) {
            $fields[] = Select::make('product_id')
                ->label('Product')
                ->searchable()
                ->searchPrompt('Type a product name, brand or model…')
                // Search-driven: nothing is loaded on live re-renders except
                // the label of the selected product.
                ->getSearchResultsUsing(fn (string $search): array => static::searchProducts($search))
                ->getOptionLabelUsing(fn ($value): ?string => ($p = static::findProduct($value)) ? static::productLabel($p) : null)
                ->rule('exists:products,id,deleted_at,NULL')
                ->required()
                ->live()
                ->afterStateUpdated(function ($state, $set, $get) use ($fillPrice): void {
                    $set('batch_id', null);

                    if ($get('movement_type') === 'removal') {
                        $fillPrice($set, static::findProduct($state));
                    }
                });
        }

        return [
            ...$fields,

            Select::make('movement_type')
                ->label('Movement type')
                ->options(self::TYPES)
                ->default('removal')
                ->required()
                ->live()
                ->afterStateUpdated(function ($state, $set, $get, $record) use ($product, $fillPrice): void {
                    $set('batch_id', null);

                    if ($state === 'removal') {
                        $fillPrice($set, $product($get, $record));
                    }
                }),

            Select::make('batch_id')
                ->label('Lot')
                ->placeholder(fn ($get) => $get('movement_type') === 'removal'
                    ? 'Automatic: earliest expiry first'
                    : 'No lot (stock not in a lot)')
                ->helperText(fn ($get) => $get('movement_type') === 'removal'
                    ? 'Leave empty to take from the lots that expire first, then from stock that is not in a lot. Expired lots cannot be sold.'
                    : 'Choose a lot to add the stock to it. New deliveries with a new lot number are entered under Batches.')
                ->visible(fn ($get) => in_array($get('movement_type'), ['removal', 'addition'], true))
                ->options(fn ($get, $record) => static::batchOptions($product($get, $record), $get('movement_type'))),

            Select::make('customer_id')
                ->label('Customer')
                ->placeholder('Search for the buyer or recipient (optional)')
                ->visible(fn ($get) => $get('movement_type') === 'removal')
                ->searchable()
                ->getSearchResultsUsing(fn (string $search): array => Customer::query()
                    ->where('name', 'like', '%' . addcslashes($search, '%_\\') . '%')
                    ->orderBy('name')
                    ->limit(50)
                    ->pluck('name', 'id')
                    ->all())
                ->getOptionLabelUsing(fn ($value): ?string => Customer::whereKey($value)->value('name'))
                ->rule('exists:customers,id,deleted_at,NULL'),

            FormattedNumberInput::make('quantity', allowDecimals: false, min: 0)
                ->label(fn ($get) => $get('movement_type') === 'set' ? 'New quantity on hand' : 'Quantity')
                ->helperText(fn ($get, $record) => static::stockSummary($product($get, $record)))
                ->rule(fn ($get): Closure => function (string $attribute, $value, Closure $fail) use ($get): void {
                    $qty = FormattedNumberInput::parse($value, false);

                    if ($qty !== null && $get('movement_type') !== 'set' && $qty < 1) {
                        $fail('Quantity must be at least 1.');
                    }
                })
                ->required(),

            FormattedNumberInput::make('unit_price', allowDecimals: true, min: 0, max: FormattedNumberInput::MAX_DECIMAL_12_2)
                ->label('Unit selling price')
                ->prefix('ETB')
                ->visible(fn ($get) => $get('movement_type') === 'removal')
                ->default(fn ($record) => $record instanceof Product ? static::formatPrice($record->price) : null)
                ->helperText('Defaults to the product price. The price and total are stored with the sale.'),

            Textarea::make('note')
                ->label('Note')
                ->placeholder('Reason or reference (optional)')
                ->rows(2)
                ->maxLength(255)
                ->columnSpanFull(),
        ];
    }

    /**
     * Validate permissions, parse the submitted data and write the movement(s)
     * through the service. Service errors are re-keyed to the form's state
     * path so they show under the field and the form / modal stays open.
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, StockMovement>
     */
    public static function submit(array $data, Product $product, string $statePath = 'data'): Collection
    {
        abort_unless(auth()->user()?->canManageStock(), 403);

        $type = (string) ($data['movement_type'] ?? '');
        $unitPrice = $type === 'removal' && filled($data['unit_price'] ?? null)
            ? FormattedNumberInput::parse($data['unit_price'], true)
            : null;

        try {
            return app(StockMovementService::class)->recordMovements(
                product: $product,
                movementType: $type,
                quantity: (int) (FormattedNumberInput::parse($data['quantity'] ?? null, false) ?? -1),
                batchId: filled($data['batch_id'] ?? null) ? (int) $data['batch_id'] : null,
                customerId: filled($data['customer_id'] ?? null) ? (int) $data['customer_id'] : null,
                unitPrice: $unitPrice !== null ? (float) $unitPrice : null,
                note: $data['note'] ?? null,
            );
        } catch (ValidationException $e) {
            throw static::forStatePath($e, $statePath);
        }
    }

    /** Re-key a service ValidationException onto a Filament form state path. */
    public static function forStatePath(ValidationException $e, string $statePath): ValidationException
    {
        $messages = [];

        foreach ($e->errors() as $key => $errors) {
            $messages[$statePath === '' ? $key : "{$statePath}.{$key}"] = $errors;
        }

        return ValidationException::withMessages($messages);
    }

    /**
     * @param  Collection<int, StockMovement>  $movements
     */
    public static function summary(Product $product, Collection $movements): string
    {
        $change = (int) $movements->sum('quantity_change');
        $after = (int) $movements->last()->quantity_after;
        $lots = $movements->whereNotNull('batch_id')->count();

        return "{$product->product_name}: " . ($change > 0 ? '+' : '') . number_format($change) . ' units'
            . ($movements->count() > 1 ? " across {$movements->count()} entries ({$lots} lot(s), earliest expiry first)" : '')
            . ' · now in stock: ' . number_format($after);
    }

    public static function productLabel(Product $p): string
    {
        return "{$p->product_name} (in stock: " . number_format((int) $p->quantity) . ' · ' . number_format((float) $p->price, 2) . ' ETB)';
    }

    public static function formatPrice(mixed $price): string
    {
        $price = (float) $price;

        return $price > 0
            ? number_format($price, floor($price) == $price ? 0 : 2, '.', ',')
            : '0';
    }

    /**
     * Lots for the dropdown, FEFO order (no-expiry lots last). For removals
     * only in-stock, non-expired lots are offered.
     *
     * @return array<int, string>
     */
    public static function batchOptions(?Product $product, ?string $movementType): array
    {
        if (! $product) {
            return [];
        }

        $query = Batch::where('product_id', $product->id)->fefo();

        if ($movementType === 'removal') {
            $query->inStock()->notExpired();
        }

        return $query->limit(200)->get()
            ->mapWithKeys(fn (Batch $b) => [
                $b->id => $b->lot_number
                    . ($b->expiry_date ? ' (exp: ' . $b->expiry_date->format('d/m/Y') . ($b->isExpired() ? ', EXPIRED' : '') . ')' : '')
                    . ' — qty: ' . number_format((int) $b->quantity),
            ])
            ->all();
    }

    public static function stockSummary(?Product $product): ?string
    {
        if (! $product) {
            return null;
        }

        $s = app(StockMovementService::class)->stockBreakdown($product);

        $summary = 'In stock: ' . number_format($s['total']);

        if ($s['batched'] === 0) {
            return $summary . '.';
        }

        if ($s['expired'] > 0) {
            $summary .= ' · available to sell: ' . number_format($s['sellable'])
                . ' · expired: ' . number_format($s['expired']);
        }

        return $summary
            . ' · in lots: ' . number_format($s['batched'])
            . ' · not in a lot: ' . number_format($s['unbatched']) . '.';
    }

    /**
     * @return array<int, string>
     */
    public static function searchProducts(string $search): array
    {
        $like = '%' . addcslashes(trim($search), '%_\\') . '%';

        return Product::query()
            ->where(fn ($q) => $q
                ->where('product_name', 'like', $like)
                ->orWhere('brand', 'like', $like)
                ->orWhere('model', 'like', $like))
            ->orderBy('product_name')
            ->limit(50)
            ->get(['id', 'product_name', 'quantity', 'price'])
            ->mapWithKeys(fn (Product $p) => [$p->id => static::productLabel($p)])
            ->all();
    }

    /** One lookup per product per request, however many closures ask. */
    public static function findProduct(mixed $id): ?Product
    {
        if (blank($id) || ! is_numeric($id)) {
            return null;
        }

        $id = (int) $id;
        $cache = request()->attributes->get('stock_form.products', []);

        if (! array_key_exists($id, $cache)) {
            $cache[$id] = Product::find($id);
            request()->attributes->set('stock_form.products', $cache);
        }

        return $cache[$id];
    }
}
