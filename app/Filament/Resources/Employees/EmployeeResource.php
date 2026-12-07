<?php

namespace App\Filament\Resources\Employees;

use App\Filament\Resources\Employees\Pages\CreateEmployee;
use App\Filament\Resources\Employees\Pages\EditEmployee;
use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Filament\Resources\Employees\Pages\ViewEmployee;
use App\Filament\Resources\Employees\RelationManagers\EmployeeMovementsRelationManager;
use App\Models\StockMovement;
use App\Models\User;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Hash;
use UnitEnum;

class EmployeeResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?string $navigationLabel = 'Employees';

    protected static string|UnitEnum|null $navigationGroup = 'Team & Reports';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'Employee';

    protected static ?string $pluralModelLabel = 'Employees';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->select('users.*')
            ->selectSub(
                StockMovement::query()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('stock_movements.user_id', 'users.id'),
                'total_movements_count'
            )
            ->selectSub(
                StockMovement::query()
                    ->selectRaw('COALESCE(SUM(CASE WHEN quantity_change > 0 THEN quantity_change ELSE 0 END), 0)')
                    ->whereColumn('stock_movements.user_id', 'users.id'),
                'total_stock_added'
            )
            ->selectSub(
                StockMovement::query()
                    ->selectRaw("COALESCE(SUM(CASE WHEN type = 'removal' THEN ABS(quantity_change) ELSE 0 END), 0)")
                    ->whereColumn('stock_movements.user_id', 'users.id'),
                'total_units_sold'
            )
            ->selectSub(
                StockMovement::query()
                    ->leftJoin('products', 'products.id', '=', 'stock_movements.product_id')
                    ->selectRaw("COALESCE(SUM(CASE WHEN stock_movements.type = 'removal' THEN COALESCE(stock_movements.total_price, ABS(stock_movements.quantity_change) * COALESCE(products.price, 0)) ELSE 0 END), 0)")
                    ->whereColumn('stock_movements.user_id', 'users.id'),
                'total_sales_value'
            )
            ->selectSub(
                StockMovement::query()
                    ->selectRaw('MAX(created_at)')
                    ->whereColumn('stock_movements.user_id', 'users.id'),
                'last_movement_at'
            );
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Employee Account')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->required()
                        ->maxLength(255),

                    TextInput::make('email')
                        ->email()
                        ->required()
                        ->unique(ignoreRecord: true)
                        ->maxLength(255),

                    TextInput::make('password')
                        ->password()
                        ->revealable()
                        ->minLength(8)
                        ->dehydrateStateUsing(fn ($state) => filled($state) ? Hash::make($state) : null)
                        ->dehydrated(fn ($state) => filled($state))
                        ->required(fn (string $operation): bool => $operation === 'create')
                        ->helperText(fn (string $operation): ?string => $operation === 'edit' ? 'Leave blank to keep the current password.' : null),

                    FileUpload::make('avatar')
                        ->label('Avatar')
                        ->image()
                        ->directory('avatars')
                        ->disk('public')
                        ->avatar()
                        ->maxSize(2048)
                        ->visibility('public')
                        ->nullable(),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('users.name')
            ->columns([
                ImageColumn::make('avatar')
                    ->label('')
                    ->disk('public')
                    ->circular()
                    ->defaultImageUrl(fn (User $record): string => 'https://ui-avatars.com/api/?name=' . urlencode($record->name) . '&color=7F9CF5&background=EBF4FF'),

                TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->weight('semibold'),

                TextColumn::make('email')
                    ->searchable()
                    ->color('gray'),

                TextColumn::make('total_movements_count')
                    ->label('Movements')
                    ->alignCenter()
                    ->sortable()
                    ->formatStateUsing(fn ($state): string => number_format((int) $state)),

                TextColumn::make('total_stock_added')
                    ->label('Stock Added')
                    ->alignCenter()
                    ->sortable()
                    ->color('success')
                    ->formatStateUsing(fn ($state): string => '+' . number_format((int) $state)),

                TextColumn::make('total_units_sold')
                    ->label('Units Sold / Out')
                    ->alignCenter()
                    ->sortable()
                    ->color('warning')
                    ->formatStateUsing(fn ($state): string => number_format((int) $state)),

                TextColumn::make('total_sales_value')
                    ->label('Sales Revenue')
                    ->alignEnd()
                    ->sortable()
                    ->weight('semibold')
                    ->color('primary')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 2) . ' ETB'),

                TextColumn::make('last_movement_at')
                    ->label('Last Activity')
                    ->dateTime('M d, Y H:i')
                    ->placeholder('No activity yet')
                    ->sortable(),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Report')
                    ->icon('heroicon-o-chart-bar'),
                EditAction::make(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Employee Profile')
                ->columns(['default' => 1, 'sm' => 2, 'lg' => 4])
                ->schema([
                    ImageEntry::make('avatar_url')
                        ->label('')
                        ->circular()
                        ->height(64)
                        ->hidden(fn (?User $record): bool => empty($record?->avatar)),
                    TextEntry::make('name')
                        ->label('Name')
                        ->weight('bold'),
                    TextEntry::make('email')
                        ->label('Email'),
                    TextEntry::make('created_at')
                        ->label('Joined')
                        ->date('M d, Y'),
                ]),

            Section::make('Sales Report (All Time)')
                ->columns(['default' => 1, 'sm' => 3])
                ->schema([
                    TextEntry::make('sales_transactions')
                        ->label('Sales Transactions')
                        ->state(fn (User $record): string => number_format(
                            StockMovement::where('user_id', $record->id)->where('type', 'removal')->count()
                        ))
                        ->weight('bold'),

                    TextEntry::make('units_sold')
                        ->label('Total Units Sold / Out')
                        ->state(fn (User $record): string => number_format((int) abs(
                            StockMovement::where('user_id', $record->id)->where('type', 'removal')->sum('quantity_change')
                        )))
                        ->color('warning')
                        ->weight('bold'),

                    TextEntry::make('sales_revenue')
                        ->label('Total Sales Revenue')
                        ->state(function (User $record): string {
                            $total = (float) StockMovement::query()
                                ->leftJoin('products', 'products.id', '=', 'stock_movements.product_id')
                                ->where('stock_movements.user_id', $record->id)
                                ->where('stock_movements.type', 'removal')
                                ->selectRaw('COALESCE(SUM(COALESCE(stock_movements.total_price, ABS(stock_movements.quantity_change) * COALESCE(products.price, 0))), 0) as total')
                                ->value('total');

                            return number_format($total, 2) . ' ETB';
                        })
                        ->color('primary')
                        ->weight('bold'),
                ]),

            Section::make('Stock Report (All Time)')
                ->columns(['default' => 1, 'sm' => 3])
                ->schema([
                    TextEntry::make('stock_added')
                        ->label('Total Units Added')
                        ->state(fn (User $record): string => '+' . number_format((int)
                            StockMovement::where('user_id', $record->id)->where('quantity_change', '>', 0)->sum('quantity_change')
                        ))
                        ->color('success')
                        ->weight('bold'),

                    TextEntry::make('adjustments_count')
                        ->label('Stock Adjustments')
                        ->state(fn (User $record): string => number_format(
                            StockMovement::where('user_id', $record->id)->where('type', 'adjustment')->count()
                        ))
                        ->weight('bold'),

                    TextEntry::make('net_stock_change')
                        ->label('Net Stock Change')
                        ->state(function (User $record): string {
                            $net = (int) StockMovement::where('user_id', $record->id)->sum('quantity_change');
                            return ($net > 0 ? '+' : '') . number_format($net);
                        })
                        ->weight('bold'),
                ]),
        ]);
    }

    public static function getRelations(): array
    {
        return [
            EmployeeMovementsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListEmployees::route('/'),
            'create' => CreateEmployee::route('/create'),
            'view'   => ViewEmployee::route('/{record}'),
            'edit'   => EditEmployee::route('/{record}/edit'),
        ];
    }
}
