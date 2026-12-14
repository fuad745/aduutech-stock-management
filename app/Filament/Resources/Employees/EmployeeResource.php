<?php

namespace App\Filament\Resources\Employees;

use App\Enums\UserRole;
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
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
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

    /**
     * Employee accounts and their reports are admin-only. The policy
     * (UserPolicy) already enforces this for every resource page and action;
     * this is an explicit second check for navigation and direct URL access.
     */
    public static function canAccess(): bool
    {
        return (auth()->user()?->isAdmin() ?? false) && parent::canAccess();
    }

    /**
     * True when the form is editing the account of the signed-in admin, who
     * may not demote or deactivate themself (prevents locking everyone out).
     */
    public static function isOwnAccount(?User $record): bool
    {
        return $record !== null && auth()->id() !== null && (int) $record->getKey() === (int) auth()->id();
    }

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

                    Select::make('role')
                        ->label('Role')
                        ->options(UserRole::options())
                        ->default(UserRole::Storekeeper->value)
                        ->required()
                        ->native(false)
                        ->selectablePlaceholder(false)
                        ->in(UserRole::values())
                        ->disabled(fn (?User $record): bool => static::isOwnAccount($record))
                        ->helperText(fn (?User $record): string => static::isOwnAccount($record)
                            ? 'You cannot change your own role.'
                            : 'Admin: full access. Storekeeper: manage stock, no deletes, no employee data. Viewer: read-only.'),

                    Toggle::make('is_active')
                        ->label('Active (can sign in)')
                        ->default(true)
                        ->inline(false)
                        ->disabled(fn (?User $record): bool => static::isOwnAccount($record))
                        ->helperText(fn (?User $record): string => static::isOwnAccount($record)
                            ? 'You cannot deactivate your own account.'
                            : 'Turn off to block sign-in without deleting the account or its history.'),

                    FileUpload::make('avatar')
                        ->label('Avatar')
                        ->avatar()
                        // avatar() accepts image/* (incl. SVG); narrow it to safe raster types.
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                        ->maxSize(1024)
                        ->directory('avatars')
                        ->disk('public')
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
                    // Locally generated initials (data URI) — no third-party avatar service.
                    ->defaultImageUrl(fn (User $record): string => $record->initialsAvatarDataUri())
                    ->visibleFrom('md'),

                // The email sits under the name so the list fits narrow screens.
                TextColumn::make('name')
                    ->searchable(['users.name', 'users.email'])
                    ->sortable()
                    ->weight('semibold')
                    ->wrap()
                    ->description(fn (User $record) => \App\Filament\Support\PhoneDetail::make(
                        always: [$record->email],
                        phone: [
                            \App\Filament\Support\PhoneDetail::badge(
                                UserRole::tryFrom((string) $record->role)?->label() ?? 'Unknown',
                                UserRole::tryFrom((string) $record->role)?->color() ?? 'gray',
                            ),
                            $record->is_active ? null : 'Inactive',
                        ],
                    )),

                TextColumn::make('role')
                    ->label('Role')
                    ->badge()
                    ->sortable()
                    ->formatStateUsing(fn (?string $state): string => UserRole::tryFrom((string) $state)?->label() ?? 'Unknown')
                    ->color(fn (?string $state): string => UserRole::tryFrom((string) $state)?->color() ?? 'gray')
                    ->visibleFrom('md'),

                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean()
                    ->alignCenter()
                    ->sortable()
                    ->visibleFrom('md'),

                TextColumn::make('total_movements_count')
                    ->label('Movements')
                    ->alignEnd()
                    ->sortable()
                    ->visibleFrom('xl')
                    ->formatStateUsing(fn ($state): string => number_format((int) $state)),

                TextColumn::make('total_stock_added')
                    ->label('Stock added')
                    ->alignEnd()
                    ->sortable()
                    ->visibleFrom('2xl')
                    ->color('success')
                    ->formatStateUsing(fn ($state): string => '+' . number_format((int) $state)),

                TextColumn::make('total_units_sold')
                    ->label('Units out')
                    ->alignEnd()
                    ->sortable()
                    ->visibleFrom('2xl')
                    ->color('warning')
                    ->formatStateUsing(fn ($state): string => number_format((int) $state)),

                TextColumn::make('total_sales_value')
                    ->label('Sales')
                    ->alignEnd()
                    ->sortable()
                    ->visibleFrom('xl')
                    ->weight('semibold')
                    ->color('primary')
                    ->formatStateUsing(fn ($state): string => number_format((float) $state, 2) . ' ETB'),

                TextColumn::make('last_movement_at')
                    ->label('Last activity')
                    ->dateTime('M j, Y H:i')
                    ->placeholder('No activity yet')
                    ->sortable()
                    ->visibleFrom('2xl'),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Report')
                    ->icon('heroicon-o-chart-bar')
                    ->iconButton()
                    ->tooltip('Activity report'),
                EditAction::make(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Employee Profile')
                ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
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
                    TextEntry::make('role')
                        ->label('Role')
                        ->badge()
                        ->formatStateUsing(fn (?string $state): string => UserRole::tryFrom((string) $state)?->label() ?? 'Unknown')
                        ->color(fn (?string $state): string => UserRole::tryFrom((string) $state)?->color() ?? 'gray'),
                    TextEntry::make('is_active')
                        ->label('Status')
                        ->badge()
                        ->formatStateUsing(fn ($state): string => $state ? 'Active' : 'Deactivated')
                        ->color(fn ($state): string => $state ? 'success' : 'danger'),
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
