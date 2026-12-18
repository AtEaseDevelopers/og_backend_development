<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Support\Permissions;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

/** The record on a page of its own, read-only (user, 9 Dec 2026: a page as the customer's, not a window). */
class ViewUser extends ViewRecord
{
    // the cards of the record, one Edit at the top that edits them all on this page, as the customer's (user, 12 Dec
    // 2026: Edit opened the edit page)
    use \App\Filament\Concerns\EditsCardsInPlace;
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
        $data['also_salesperson'] = UserResource::alsoSalesperson($user);
        $data['branch_ids'] = $user->branches()->pluck('branches.id')->all();

        return $data;
    }

    /** Saved as the edit page saves (EditUser): the password copy, then the role, branches and permission boxes. */
    protected function saveCards(array $data): void
    {
        if (($this->data['change_password'] ?? false) && filled($this->data['password'] ?? null) && isset($data['password'])) {
            $data['password_readable'] = (string) $this->data['password'];
        }

        $user = $this->getRecord();
        $user->update($data);
        $this->form->model($user)->saveRelationships();

        UserResource::syncStaffRole($user, $this->data['role_id'] ?? null, (bool) ($this->data['also_salesperson'] ?? false));
        UserResource::syncBranches($user, (array) ($this->data['branch_ids'] ?? []));

        // an admin who changes their own password stays signed in
        if (auth()->id() === $user->getKey() && $user->wasChanged('password') && request()->hasSession()) {
            request()->session()->put('password_hash_'.auth()->getDefaultDriver(), $user->getAuthPassword());
        }

        if (! Permissions::allows('settings.roles') || $user->isSuperadmin() || $user->hasAnyRole(['customer', 'driver'])) {
            return;
        }

        $boxes = (array) ($this->data['permission_effective'] ?? []);

        if ($boxes === []) {
            return;
        }

        Permissions::flush();
        $chosen = [];

        foreach (Permissions::fromRoles($user->fresh()) as $permission => $fromRole) {
            $key = str_replace('.', '__', $permission);

            if (array_key_exists($key, $boxes) && (bool) $boxes[$key] !== $fromRole) {
                $chosen[$permission] = $boxes[$key] ? 'allow' : 'deny';
            }
        }

        Permissions::setOverrides($user, $chosen);
    }
}
