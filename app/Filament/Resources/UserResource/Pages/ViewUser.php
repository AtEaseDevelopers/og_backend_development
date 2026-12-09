<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Support\Permissions;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

/** The record on a page of its own, read-only (user, 9 Dec 2026: a page as the customer's, not a window). */
class ViewUser extends ViewRecord
{
    use \App\Filament\Concerns\MasterDataBreadcrumbs;

    protected static string $resource = UserResource::class;

    /** The role, branches and permission boxes, as the Edit page shows them. */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $user = $this->getRecord();
        $overrides = Permissions::overridesFor($user);
        $boxes = [];

        foreach (Permissions::fromRoles($user) as $permission => $fromRole) {
            $boxes[str_replace('.', '__', $permission)] = isset($overrides[$permission]) ? $overrides[$permission] === 'allow' : $fromRole;
        }

        $data['permission_effective'] = $boxes;
        $data['role_id'] = UserResource::staffRoleId($user);
        $data['branch_ids'] = $user->branches()->pluck('branches.id')->all();

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [Actions\EditAction::make()];
    }
}
