<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Company;
use App\Filament\Resources\ConsignmentNoteResource\RelationManagers\SubsheetsRelationManager;
use App\Filament\Resources\SubsheetResource\Pages\ListSubsheets;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** A subsheet is deleted on its CSN's Subsheets tab only, not on the Subsheets list (user, 19 Dec 2026). */
class DeleteSubsheetPlaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_subsheets_list_has_no_delete_and_the_csn_tab_has_it(): void
    {
        $this->seed();
        $this->actingAs(User::query()->role('super_admin')->firstOrFail(), 'web');
        Filament::setTenant(Company::query()->where('code', 'KL')->firstOrFail());

        Livewire::test(ListSubsheets::class)
            ->assertTableActionDoesNotExist('deleteSubsheet')
            ->assertTableActionExists('view');

        $csn = \App\Domains\Consignment\Models\ConsignmentNote::query()->withoutGlobalScopes()->firstOrFail();
        Livewire::test(SubsheetsRelationManager::class, ['ownerRecord' => $csn, 'pageClass' => \App\Filament\Resources\ConsignmentNoteResource\Pages\ViewConsignmentNote::class])
            ->assertTableActionExists('deleteSubsheet');
    }
}
