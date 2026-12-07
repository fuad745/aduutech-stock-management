<?php

namespace App\Filament\Resources\StockMovements;

use App\Filament\Resources\StockMovements\Pages\CreateStockMovement;
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\Support\FormattedNumberInput;
use App\Models\Batch;
use App\Models\Customer;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\StockMovementService;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

class StockMovementResource extends Resource
{
    protected static ?string $model = StockMovement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?string $navigationLabel = 'Movements & Sales';

    protected static string|UnitEnum|null $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'Movement / Sale';

    protected static ?string $pluralModelLabel = 'Movements & Sales';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Movement / Sale Details')
                ->columns(2)
                ->schema([
                    Select::make('product_id')
                        ->label('Product')
                        ->options(fn () => Product::orderBy('product_name')
                            ->get()
                            ->mapWithKeys(fn (Product $p) => [
                                $p->id => "{$p->product_name} (Stock: " . number_format((int) $p->quantity) . ' · ' . number_format((float) $p->price, 2) . ' ETB)',
                            ])
                            ->all())
                        ->searchable()
                        ->preload()
                        ->required()
                        ->live()
                        ->afterStateUpdated(function ($state, $set, $get): void {
                            $set('batch_id', null);
                            if ($state && ($get('movement_type') === 'removal')) {
                                $product = Product::find($state);
                                if ($product) {
                                    $price = (float) $product->price;
                                    $set('unit_price', $price > 0 ? number_format($price, floor($price) == $price ? 0 : 2, '.', ',') : '0');
                                }
                            }
                        }),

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
                        ->afterStateUpdated(function ($state, $set, $get): void {
                            if ($state === 'removal' && $get('product_id')) {
                                $product = Product::find($get('product_id'));
                                if ($product) {
                                    $price = (float) $product->price;
                                    $set('unit_price', $price > 0 ? number_format($price, floor($price) == $price ? 0 : 2, '.', ',') : '0');
                                }
                            }
                        }),

                    Select::make('batch_id')
                        ->label('Batch / Lot (FEFO)')
                        ->placeholder('Select batch (optional)')
                        ->visible(fn ($get) => in_array($get('movement_type'), ['removal', 'addition'], true))
                        ->searchable()
                        ->options(function ($get) {
                            $productId = $get('product_id');
                            if (! $productId) {
                                return [];
                            }

                            $query = Batch::where('product_id', $productId)->orderBy('expiry_date');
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
                        ->helperText('Defaults to the product price. Total sale value is calculated automatically.'),

                    Textarea::make('note')
                        ->label('Reason / Note')
                        ->rows(2)
                        ->maxLength(255)
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Date')
                    ->dateTime('M d, Y H:i')
                    ->sortable(),

                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'initial'    => 'info',
                        'addition'   => 'success',
                        'removal'    => 'danger',
                        'adjustment' => 'warning',
                        default      => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'removal'    => 'Sale / Out',
                        'addition'   => 'Stock In',
                        'initial'    => 'Initial',
                        'adjustment' => 'Adjustment',
                        default      => ucfirst($state),
                    })
                    ->sortable(),

                TextColumn::make('product.product_name')
                    ->label('Product')
                    ->searchable()
                    ->sortable()
                    ->weight('medium'),

                TextColumn::make('quantity_change')
                    ->label('Qty Change')
                    ->alignCenter()
                    ->sortable()
                    ->color(fn (int $state): string => $state > 0 ? 'success' : ($state < 0 ? 'danger' : 'gray'))
                    ->formatStateUsing(fn (int $state): string => ($state > 0 ? '+' : '') . number_format($state)),

                TextColumn::make('quantity_before')
                    ->label('Before → After')
                    ->alignCenter()
                    ->formatStateUsing(fn ($state, StockMovement $record): string => number_format($record->quantity_before) . ' → ' . number_format($record->quantity_after)),

                TextColumn::make('total_price')
                    ->label('Sale Value')
                    ->alignEnd()
                    ->placeholder('—')
                    ->formatStateUsing(fn ($state, StockMovement $record): string => $record->type === 'removal'
                        ? number_format($record->effective_total, 2) . ' ETB'
                        : '—'),

                TextColumn::make('customer.name')
                    ->label('Customer')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('batch.lot_number')
                    ->label('Lot')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(),

                TextColumn::make('user.name')
                    ->label('Employee')
                    ->searchable()
                    ->placeholder('System')
                    ->sortable(),

                TextColumn::make('note')
                    ->placeholder('—')
                    ->limit(40)
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('Movement Type')
                    ->options([
                        'removal'    => 'Sale / Stock Out',
                        'addition'   => 'Stock In',
                        'adjustment' => 'Adjustment',
                        'initial'    => 'Initial Stock',
                    ]),

                SelectFilter::make('user_id')
                    ->label('Employee')
                    ->relationship('user', 'name')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('product_id')
                    ->label('Product')
                    ->relationship('product', 'product_name')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('customer_id')
                    ->label('Customer')
                    ->relationship('customer', 'name')
                    ->searchable()
                    ->preload(),

                Filter::make('date_range')
                    ->schema([
                        DatePicker::make('from')->label('From Date'),
                        DatePicker::make('until')->label('Until Date'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['from'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '>=', $date))
                            ->when($data['until'] ?? null, fn (Builder $q, $date) => $q->whereDate('created_at', '<=', $date));
                    }),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->label('Remove')
                    ->modalHeading('Remove Movement / Sale')
                    ->modalDescription('Removing this record will automatically revert the product and batch stock quantities. This cannot be undone.')
                    ->action(function (StockMovement $record): void {
                        app(StockMovementService::class)->deleteMovement($record);

                        Notification::make()
                            ->title('Movement removed')
                            ->body('Stock quantities have been reverted.')
                            ->success()
                            ->send();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->label('Remove Selected')
                        ->modalHeading('Remove Selected Movements')
                        ->modalDescription('Removing selected records will automatically revert product and batch stock quantities.')
                        ->action(function (Collection $records): void {
                            app(StockMovementService::class)->deleteMovements($records);

                            Notification::make()
                                ->title('Selected movements removed')
                                ->body('Stock quantities have been reverted.')
                                ->success()
                                ->send();
                        }),
                ]),
            ])
            ->emptyStateHeading('No movements or sales recorded yet')
            ->emptyStateDescription('Record a sale, restock, or stock adjustment to track inventory history.');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListStockMovements::route('/'),
            'create' => CreateStockMovement::route('/create'),
        ];
    }
}
