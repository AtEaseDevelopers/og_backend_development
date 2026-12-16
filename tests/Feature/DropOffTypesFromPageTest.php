<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Uom;
use App\Filament\Pages\CreateQuotation;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Livewire\Livewire;
use App\Domains\MasterData\Models\DropOffMinCharge;
use App\Support\DropOffTypes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Drop-off types are the rows of Drop-off Minimum Charges (client, 17 Dec 2026: staff add a type such as Jetty). */
class DropOffTypesFromPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_type_added_on_the_page_is_on_the_list_with_its_minimum(): void
    {
        $this->seed();
        $branchId = (int) Branch::query()->firstOrFail()->id;
        DropOffMinCharge::query()->firstOrCreate(['branch_id' => $branchId, 'drop_off_type' => 'hotel'], ['minimum_charge' => 0, 'is_active' => true]);
        DropOffTypes::flush();

        $this->assertSame('Default', array_values(DropOffTypes::options($branchId))[0]);
        $this->assertSame('Hotel', DropOffTypes::options($branchId)['hotel']);
        $this->assertArrayNotHasKey('jetty', DropOffTypes::options($branchId));

        $jetty = DropOffMinCharge::query()->create(['branch_id' => $branchId, 'name' => 'Jetty', 'minimum_charge' => 35, 'is_active' => true]);

        $this->assertSame('jetty', $jetty->drop_off_type);
        $this->assertSame('Jetty', DropOffTypes::options($branchId)['jetty']);
        $this->assertSame('Jetty', DropOffTypes::label('jetty', $branchId));
        $this->assertSame('jetty', DropOffTypes::fromLabel('JETTY', $branchId));
        $this->assertSame(35.0, DropOffMinCharge::amountFor('jetty', $branchId));

        // switched off: no longer offered, a record that has it still reads its name
        $jetty->update(['is_active' => false]);
        $this->assertArrayNotHasKey('jetty', DropOffTypes::options($branchId));
        $this->assertSame('Jetty', DropOffTypes::label('jetty', $branchId));
        $this->assertSame(0.0, DropOffMinCharge::amountFor('jetty', $branchId));

        // a built-in type keeps its value when its name is typed
        $this->assertSame('supermarket', DropOffTypes::valueForName('Shopping Centre'));
        $this->assertSame('default', DropOffTypes::value(''));
    }

    public function test_a_new_type_is_added_from_the_drop_off_type_list_of_a_quotation(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $johor = Location::query()->firstOrCreate(['name' => 'Johor Bahru'], ['code' => 'JOHOR BAHRU', 'is_active' => true])->id;
        $lorry = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::LORRY, 'sub_category' => 'Test Lorry', 'code' => 'TL-10', 'name' => 'Test Lorry 10 FT']);
        DropOffMinCharge::query()->firstOrCreate(['branch_id' => $kl->id, 'drop_off_type' => 'hotel'], ['minimum_charge' => 0, 'is_active' => true]);

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);
        DropOffTypes::flush();

        Livewire::test(CreateQuotation::class)
            ->set('orders.0.pairs.0.to_location_id', (string) $johor)
            ->set('orders.0.pairs.0.items.0.kind', Uom::LORRY)
            ->set('orders.0.pairs.0.items.0.catalog_key', 'uom:'.$lorry->id)
            ->assertSee('+ New drop-off type')
            // choosing it opens the small window; the row keeps its type until the new one is added
            ->set('orders.0.pairs.0.drop_off_type', '__new')
            ->assertSet('orders.0.pairs.0.drop_off_type', 'default')
            ->assertActionMounted('newDropOffType')
            ->setActionData(['name' => 'Jetty', 'minimum_charge' => '35'])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSet('orders.0.pairs.0.drop_off_type', 'jetty');

        $row = DropOffMinCharge::query()->withoutGlobalScopes()->where('branch_id', $kl->id)->where('drop_off_type', 'jetty')->firstOrFail();
        $this->assertSame('Jetty', $row->name);
        $this->assertSame(35.0, (float) $row->minimum_charge);
        $this->assertSame('Jetty', DropOffTypes::options($kl->id)['jetty']);
    }
}
