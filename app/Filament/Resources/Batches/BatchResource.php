<?php

namespace App\Filament\Resources\Batches;

use App\Filament\Resources\Batches\Pages\CreateBatch;
use App\Filament\Resources\Batches\Pages\EditBatch;
use App\Filament\Resources\Batches\Pages\ListBatches;
use App\Filament\Resources\Batches\Pages\ViewBatch;
use App\Filament\Support\FormattedNumberInput;
use App\Filament\Support\PhoneDetail;
use App\Filament\Support\StockMovementForm;
use App\Models\Batch;
use App\Services\StockMovementService;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;
use UnitEnum;

class BatchResource extends Resource
{
    protected static ?string $model = Batch::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $navigationLabel = 'Batches';

    protected static string|UnitEnum|null $navigationGroup = 'Inventory';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'lot_number';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('product_id')
                ->label('Product')
                ->relationship('product', 'product_name')
                ->searchable()
                ->preload()
                ->required()
                ->live()
                // A lot cannot be moved to another product once it exists.
                ->disabledOn('edit'),

            TextInput::make('lot_number')
                ->label('Lot number')
                ->required()
                ->maxLength(255)
                ->unique(
                    ignoreRecord: true,
                    modifyRuleUsing: fn (Unique $rule, $get) => $rule->where('product_id', $get('product_id')),
                )
                ->validationMessages([
                    'unique' => 'This lot number already exists for this product (archived lots included). To add stock to it, record a "Restock / stock in" movement against that lot.',
                ]),

            DatePicker::make('expiry_date')
                ->label('Expiry date'),

            DatePicker::make('received_date')
                ->label('Received date'),

            TextInput::make('supplier')
                ->label('Supplier')
                ->maxLength(255),

            FormattedNumberInput::make('landed_cost', allowDecimals: true, min: 0)
                ->label('Landed cost')
                ->prefix('ETB'),

            Select::make('storage_condition')
                ->label('Storage condition')
                ->options([
                    'Room Temperature' => 'Room temperature',
                    'Refrigerated 2-8°C' => 'Refrigerated 2-8°C',
                    'Frozen -20°C' => 'Frozen -20°C',
                    'Controlled' => 'Controlled',
                ]),

            FormattedNumberInput::make('quantity', allowDecimals: false, min: 0)
                ->label('Quantity')
                ->required()
                ->default(0)
                // Editable when the lot is created only. Afterwards the
                // quantity changes through movements or a stock count, so
                // every change has a ledger entry.
                ->disabledOn('edit')
                ->helperText(fn (string $operation): ?string => $operation === 'edit'
                    ? 'Locked so that every change is recorded. To change it, record a movement against this lot (Movements → Record movement) or run a stock count.'
                    : null),

            Radio::make('stock_mode')
                ->label('Is this quantity already included in the product\'s stock?')
                ->options([
                    StockMovementService::BATCH_NEW_STOCK       => 'No, this is a new delivery',
                    StockMovementService::BATCH_ALREADY_COUNTED => 'Yes, it is already on the shelf and counted',
                ])
                ->descriptions([
                    StockMovementService::BATCH_NEW_STOCK       => 'The product\'s stock increases by this quantity.',
                    StockMovementService::BATCH_ALREADY_COUNTED => 'The product\'s stock stays the same. This quantity is taken from its stock that is not in a lot yet and labelled with this lot number.',
                ])
                ->default(StockMovementService::BATCH_NEW_STOCK)
                ->required()
                ->live()
                ->visibleOn('create')
                ->helperText(function ($get): ?string {
                    $product = StockMovementForm::findProduct($get('product_id'));

                    if (! $product) {
                        return null;
                    }

                    $s = app(StockMovementService::class)->stockBreakdown($product);

                    return "{$product->product_name}: " . number_format($s['total']) . ' in stock, of which '
                        . number_format($s['unbatched']) . ' not in a lot yet.';
                })
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // FEFO: earliest expiry first, lots without an expiry date last.
            ->defaultSort(fn (Builder $query): Builder => $query->fefo())
            ->columns([
                // Phones (below md) show Product (lot underneath), Expiry
                // and In stock.
                TextColumn::make('product.product_name')
                    ->label('Product')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->wrap()
                    ->description(fn (Batch $record) => PhoneDetail::make(phone: [
                        'Lot ' . $record->lot_number,
                        PhoneDetail::badge(
                            $record->expiry_date ? ($record->isExpired() ? 'Expired ' : 'Exp. ') . $record->expiry_date->format('M j, Y') : 'No expiry',
                            match (true) {
                                $record->expiry_date === null => 'gray',
                                $record->isExpired() => 'danger',
                                $record->expiry_date->lte(\App\Support\LocalTime::today()->addDays(30)) => 'warning',
                                default => 'success',
                            },
                        ),
                    ])),

                TextColumn::make('lot_number')
                    ->label('Lot')
                    ->searchable()
                    ->visibleFrom('md'),

                TextColumn::make('expiry_date')
                    ->label('Expiry')
                    ->date('M j, Y')
                    ->placeholder('No expiry')
                    ->badge()
                    ->color(fn ($record): string => match (true) {
                        $record->expiry_date === null             => 'gray',
                        $record->isExpired()                      => 'danger',
                        $record->expiry_date->lte(\App\Support\LocalTime::today()->addDays(30)) => 'warning',
                        default                                   => 'success',
                    })
                    ->tooltip(fn ($record): ?string => match (true) {
                        $record->expiry_date === null             => null,
                        $record->isExpired()                      => 'Expired',
                        $record->expiry_date->lte(\App\Support\LocalTime::today()->addDays(30)) => 'Expires within 30 days',
                        default                                   => null,
                    })
                    ->sortable()
                    ->visibleFrom('md'),

                TextColumn::make('quantity')
                    ->label('In stock')
                    ->numeric()
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('supplier')
                    ->label('Supplier')
                    ->placeholder('—')
                    ->toggleable()
                    ->visibleFrom('2xl'),

                TextColumn::make('received_date')
                    ->label('Received')
                    ->date('M j, Y')
                    ->placeholder('—')
                    ->toggleable()
                    ->visibleFrom('2xl'),

                TextColumn::make('storage_condition')
                    ->label('Storage')
                    ->placeholder('—')
                    ->toggleable()
                    ->visibleFrom('2xl'),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('product_id')
                    ->label('Product')
                    ->relationship('product', 'product_name')
                    ->searchable()
                    ->preload(),

                TernaryFilter::make('has_stock')
                    ->label('Stock')
                    ->trueLabel('In stock')
                    ->falseLabel('Out of stock')
                    ->queries(
                        true:  fn (Builder $q) => $q->where('quantity', '>', 0),
                        false: fn (Builder $q) => $q->where('quantity', '<=', 0),
                        blank: fn (Builder $q) => $q,
                    ),

                Filter::make('expiring_soon')
                    ->label('Expiring within 90 days')
                    ->query(fn (Builder $q) => $q->expiringSoon(90)),
            ])
            ->recordActions([
                ViewAction::make()->iconButton()->tooltip('View'),
                EditAction::make()->iconButton()->tooltip('Edit'),
            ])
            ->emptyStateIcon('heroicon-o-archive-box')
            ->emptyStateHeading('No batches yet')
            ->emptyStateDescription('Add a batch to track a lot number and its expiry date.');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListBatches::route('/'),
            'create' => CreateBatch::route('/create'),
            'view'   => ViewBatch::route('/{record}'),
            'edit'   => EditBatch::route('/{record}/edit'),
        ];
    }
}
