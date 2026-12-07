<?php

namespace App\Filament\Resources\CreditNoteResource\Pages;

use App\Filament\Concerns\HasExcelColumnFilters;
use App\Filament\Resources\CreditNoteResource;
use Filament\Resources\Pages\ListRecords;

class ListCreditNotes extends ListRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = CreditNoteResource::class;
}
