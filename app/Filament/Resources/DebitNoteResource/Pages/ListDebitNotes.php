<?php

namespace App\Filament\Resources\DebitNoteResource\Pages;

use App\Filament\Concerns\HasExcelColumnFilters;
use App\Filament\Resources\DebitNoteResource;
use Filament\Resources\Pages\ListRecords;

class ListDebitNotes extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = DebitNoteResource::class;
}
