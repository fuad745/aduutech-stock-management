<?php

namespace App\Filament\Resources\Products\Schemas;

use App\Filament\Support\FormattedNumberInput;
use Filament\Forms\Components\FileUpload;
use Filament\Schemas\Components\Section;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class ProductForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Details')
                    ->columns(2)
                    ->schema([
                        TextInput::make('product_name')
                            ->label('Product name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('brand')
                            ->maxLength(255),
                        TextInput::make('model')
                            ->maxLength(255),
                        TextInput::make('type')
                            ->required()
                            ->maxLength(255),
                    ]),

                Section::make('Stock and price')
                    ->columns(2)
                    ->schema([
                        FormattedNumberInput::make('quantity', allowDecimals: false, min: 0)
                            ->label(fn (string $operation): string => $operation === 'create' ? 'Opening quantity' : 'Quantity on hand')
                            ->default(0)
                            ->required()
                            // Set once, when the product is created (recorded as
                            // the "initial" movement). Afterwards stock changes
                            // only through movements, lots or a stock count.
                            ->disabledOn('edit')
                            ->helperText(fn (string $operation): ?string => $operation === 'edit'
                                ? 'Locked so that every change is recorded. To change it, use "Record movement" or a stock count.'
                                : 'Stock already on the shelf today. Lots can be added afterwards under Batches.'),
                        FormattedNumberInput::make('price', allowDecimals: true, min: 0)
                            ->label('Unit price')
                            ->prefix('ETB')
                            ->required(),
                    ]),

                Section::make('Image and description')
                    ->columns(1)
                    ->schema([
                        FileUpload::make('image')
                            ->label('Product image')
                            ->imageEditor()
                            ->directory('products')
                            ->disk('public')
                            ->visibility('public')
                            ->imageResizeMode('cover')
                            ->imageCropAspectRatio('16:9')
                            ->imageResizeTargetWidth('800')
                            ->imageResizeTargetHeight('600')
                            // Raster images only (no SVG / HTML), checked by
                            // content type on the server, 2 MB at most. Files
                            // are stored under a random name: the uploader's
                            // filename is never used as a path.
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
                            ->rule('mimes:jpg,jpeg,png,webp')
                            ->maxSize(2048)
                            ->helperText('JPEG, PNG or WebP, up to 2 MB.')
                            ->nullable()
                            ->downloadable()
                            ->openable(),
                        Textarea::make('description')
                            ->rows(6)
                            ->placeholder('Describe the product...')
                            ->columnSpanFull()
                            ->nullable(),
                    ]),
            ]);
    }
}
