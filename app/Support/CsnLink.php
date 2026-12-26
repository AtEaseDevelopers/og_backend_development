<?php

namespace App\Support;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Filament\Resources\ConsignmentNoteResource;
use Filament\Facades\Filament;

/**
 * The link from a CSN number to the CSN's page (client, 26 Dec 2026: on Job Management and the other job pages).
 * None when this user may not open CSN management, or may not open a company that holds the CSN.
 */
class CsnLink
{
    public static function url(?ConsignmentNote $csn): ?string
    {
        $user = auth()->user();

        if (! $csn || ! $user || ! Permissions::screen(ConsignmentNoteResource::class)) {
            return null;
        }

        // the company open now when the CSN is on its list (its own, or moved in); else the CSN's own company
        $tenant = Filament::getTenant();
        $company = $tenant && in_array((int) $tenant->getKey(), [(int) $csn->company_id, (int) $csn->moved_to_company_id], true)
            ? $tenant
            : $csn->company;

        if (! $company || ! $user->canAccessTenant($company)) {
            return null;
        }

        return ConsignmentNoteResource::getUrl('view', ['record' => $csn], true, null, $company);
    }
}
