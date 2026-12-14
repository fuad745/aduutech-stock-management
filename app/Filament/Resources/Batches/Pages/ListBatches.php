<?php

namespace App\Filament\Resources\Batches\Pages;

use App\Filament\Imports\BatchImporter;
use App\Filament\Resources\Batches\BatchResource;
use Filament\Actions\CreateAction;
use Filament\Actions\ImportAction;
use Filament\Resources\Pages\ListRecords;

class ListBatches extends ListRecords
{
    protected static string $resource = BatchResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            ImportAction::make()
                ->importer(BatchImporter::class)
                ->label('Import CSV')
                // Hidden actions cannot be mounted or called.
                ->visible(fn (): bool => (bool) auth()->user()?->canManageStock())
                // Rows are imported during the request (see
                // BatchImporter::getJobConnection), so keep files modest.
                ->maxRows(1000)
                ->chunkSize(100),
        ];
    }
}
