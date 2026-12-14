<?php

namespace App\Filament\Resources\Customers;

use App\Filament\Resources\Customers\Pages\CreateCustomer;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Support\PhoneDetail;
use App\Models\Customer;
use BackedEnum;
use UnitEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;

class CustomerResource extends Resource
{
    protected static ?string $model = Customer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $navigationLabel = 'Customers';

    protected static string|UnitEnum|null $navigationGroup = 'Inventory';

    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'name';

    /** Display labels for the stored customer types. */
    public const TYPES = [
        'hospital' => 'Hospital',
        'clinic'   => 'Clinic',
        'pharmacy' => 'Pharmacy',
        'lab'      => 'Laboratory',
        'other'    => 'Other',
    ];

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->required()
                ->maxLength(255),

            Select::make('type')
                ->required()
                ->options([
                    'hospital'  => 'Hospital',
                    'clinic'    => 'Clinic',
                    'pharmacy'  => 'Pharmacy',
                    'lab'       => 'Laboratory',
                    'other'     => 'Other',
                ]),

            TextInput::make('contact_person')
                ->label('Contact person')
                ->maxLength(255),

            TextInput::make('phone')
                ->tel()
                ->maxLength(50),

            TextInput::make('email')
                ->email()
                ->maxLength(255),

            TextInput::make('city')
                ->maxLength(255),

            Textarea::make('address')
                ->rows(2)
                ->maxLength(500)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('name')
            ->columns([
                // Phones (below md) show Name (city and phone underneath)
                // and Type.
                TextColumn::make('name')
                    ->label('Name')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->wrap()
                    ->description(fn (Customer $record) => PhoneDetail::make(phone: [$record->city, $record->phone])),

                TextColumn::make('type')
                    ->label('Type')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'hospital' => 'info',
                        'clinic'   => 'success',
                        'pharmacy' => 'warning',
                        'lab'      => 'primary',
                        default    => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => self::TYPES[$state] ?? ucfirst($state)),

                TextColumn::make('city')
                    ->label('City')
                    ->searchable()
                    ->placeholder('—')
                    ->visibleFrom('md'),

                TextColumn::make('contact_person')
                    ->label('Contact person')
                    ->placeholder('—')
                    ->visibleFrom('md'),

                TextColumn::make('phone')
                    ->label('Phone')
                    ->placeholder('—')
                    ->visibleFrom('md'),

                TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime('M j, Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visibleFrom('md'),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->options([
                        'hospital'  => 'Hospital',
                        'clinic'    => 'Clinic',
                        'pharmacy'  => 'Pharmacy',
                        'lab'       => 'Laboratory',
                        'other'     => 'Other',
                    ]),
            ])
            ->recordActions([
                ViewAction::make()->iconButton()->tooltip('View'),
                EditAction::make()->iconButton()->tooltip('Edit'),
            ])
            ->emptyStateIcon('heroicon-o-building-office-2')
            ->emptyStateHeading('No customers yet')
            ->emptyStateDescription('Add the hospitals, clinics and pharmacies you supply so sales can be traced to them.');
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListCustomers::route('/'),
            'create' => CreateCustomer::route('/create'),
            'view'   => ViewCustomer::route('/{record}'),
            'edit'   => EditCustomer::route('/{record}/edit'),
        ];
    }
}
