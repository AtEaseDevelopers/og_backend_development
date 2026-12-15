<?php

namespace App\Filament\Concerns;

use App\Http\Middleware\EditOnViewPage;
use Filament\Panel;

/**
 * For the edit page of a resource whose view page edits in place: the edit page is never shown, its address opens the
 * view page in edit mode (App\Http\Middleware\EditOnViewPage; client, 18 Dec 2026 - one layout to edit a record).
 */
trait EditsOnViewPage
{
    public static function getRouteMiddleware(Panel $panel): string|array
    {
        return [...(array) parent::getRouteMiddleware($panel), EditOnViewPage::class];
    }
}
