<?php

namespace App\Filament\Concerns;

/**
 * A view page that edits in place opens with its boxes ready when its address says ?edit=1 (the Edit of a list;
 * client, 18 Dec 2026). A user who may not edit sees the page as usual.
 */
trait StartsEditingOnRequest
{
    public function mountStartsEditingOnRequest(): void
    {
        if (request()->boolean('edit') && static::getResource()::canEdit($this->getRecord())) {
            $this->startEditing();
        }
    }
}
