<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Filament\Resources\CustomerResource;
use App\Filament\Resources\LocationResource;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * One layout to edit a record (client, 18 Dec 2026): Edit on a Master Data list opened the old edit form while View,
 * then Edit, changed the record on its view page. The edit address now opens the view page with its boxes ready.
 */
class OneEditLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_edit_address_of_a_master_data_record_opens_its_view_page_in_edit_mode(): void
    {
        $this->seed();
        Permissions::flush();

        $company = Company::query()->where('code', 'KL')->firstOrFail();
        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $location = Location::query()->firstOrFail();

        foreach ([[CustomerResource::class, $customer], [LocationResource::class, $location]] as [$resource, $record]) {
            $view = $resource::getUrl('view', ['record' => $record]);

            // without ?edit=1 the page reads as usual
            Livewire::test($resource::getPages()['view']->getPage(), ['record' => $record->getRouteKey()])->assertSet('editing', false);

            $this->get($resource::getUrl('edit', ['record' => $record]))->assertRedirect($view.'?edit=1');
            $this->get($view.'?edit=1')->assertOk();

            // with it, the page opens with its boxes ready
            Livewire::withQueryParams(['edit' => 1])->test($resource::getPages()['view']->getPage(), ['record' => $record->getRouteKey()])->assertSet('editing', true);
            Livewire::withQueryParams([]);
            request()->query->remove('edit');
        }
    }
}
