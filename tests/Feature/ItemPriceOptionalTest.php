<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Uom;
use App\Filament\Resources\ItemProductResource\Pages\CreateItem;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Create Item (user, 19 Dec 2026): the drop-off location and the price are optional. A price row left empty is not
 * saved; a row with one of the two still asks for the other.
 */
class ItemPriceOptionalTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_item_is_saved_without_a_price_row(): void
    {
        $this->seed();
        Permissions::flush();

        $company = Company::query()->where('branch_id', Branch::query()->where('code', 'KL')->value('id'))->firstOrFail();
        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $page = Livewire::test(CreateItem::class)->assertOk();
        $key = array_key_first($page->get('data.price_rows'));

        // the empty price row is left as it is: the item saves, with no price
        $page->fillForm(['name' => 'Test Pallet', 'sub_category' => 'Test group'])->call('create')->assertHasNoFormErrors();
        $item = Uom::query()->where('name', 'Test Pallet')->firstOrFail();
        $this->assertSame(0, $item->rateTiers()->count());

        // a drop-off location without a price still asks for the price
        $page = Livewire::test(CreateItem::class);
        $key = array_key_first($page->get('data.price_rows'));
        $page->fillForm(['name' => 'Test Crate', 'sub_category' => 'Test group'])
            ->set("data.price_rows.{$key}.location_id", Location::query()->value('id'))
            ->call('create')
            ->assertHasFormErrors(["price_rows.{$key}.range_a_price"]);

        // with both, the price is saved
        $page->set("data.price_rows.{$key}.range_a_price", 12)->call('create')->assertHasNoFormErrors();
        $this->assertSame(1, Uom::query()->where('name', 'Test Crate')->firstOrFail()->rateTiers()->count());
    }
}
