<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\ConsignorConsignee;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Domains\Quotation\Models\Quotation;
use App\Filament\Pages\CreateOrder;
use App\Filament\Pages\EditOrder;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Question 4 (client, 19 Dec 2026): Consignee 2, 3 ... showed a "Consignee name" box under the Consignee drop-down that
 * Consignee 1 does not have. One field now: the drop-down, which fills the name, PIC, contact number and address.
 */
class MultiConsigneeOneFieldTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_further_consignee_has_one_consignee_field_and_is_saved_with_its_name(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['default_order_type' => 'cash', 'is_credit' => false, 'tax_type' => null, 'charges_sst' => false]);
        $to = Location::query()->firstOrCreate(['name' => 'Klang'], ['code' => 'KLANG', 'is_active' => true]);
        $lorry = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::LORRY, 'sub_category' => 'Chartered Lorry', 'code' => 'TL10', 'name' => 'Test 10 FT Lorry']);
        UomRateTier::query()->create(['uom_id' => $lorry->id, 'location_id' => $to->id, 'branch_id' => $kl->id, 'min_qty' => 1, 'price' => 500]);
        $party = fn (string $name, string $address) => ConsignorConsignee::query()->create(['company_id' => $company->id, 'name' => $name, 'type' => 'consignee', 'address' => $address, 'pic_name' => 'Person A', 'phone' => '03-1111 1111', 'is_active' => true]);
        $second = $party('ACME INDUSTRIES', 'Lot 6, Jalan Contoh, 41000 Klang');
        $third = $party('BETA SUPPLIES', 'Lot 7, Jalan Contoh, 41000 Klang');

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $p = 'orders.0.pairs.0.';
        $page = Livewire::test(CreateOrder::class)
            ->set('orders.0.form.customer_id', (string) $customer->id)
            ->set('orders.0.form.salesperson_id', (string) $sales->id)
            ->set($p.'service_type', 'pickup')
            ->set($p.'consignee_name', 'ZEBRA HARDWARE')
            ->set($p.'drop_off_location', 'Lot 5, Jalan Contoh, 41000 Klang')
            ->set($p.'to_location_id', (string) $to->id)
            ->set($p.'customer_do_number', 'DO-1')
            ->set($p.'items.0.kind', Uom::LORRY)
            ->set($p.'items.0.sub_category', 'Chartered Lorry')
            ->set($p.'items.0.catalog_key', 'uom:'.$lorry->id)
            ->set($p.'items.0.quantity', 1)
            ->set($p.'multi_dropoff', true);

        // ticking Multiple consignees opens Consignee 2: one Consignee field, no name box under it
        $this->assertCount(1, $page->get($p.'dropoff_stops'));
        $page->assertSeeHtml('aria-label="Consignee 2"')->assertDontSeeHtml('placeholder="Consignee name"');

        // a saved consignee picked: its name, PIC, contact number and address fill the box
        $page->set($p.'dropoff_stops.0.party_id', (string) $second->id)->set($p.'dropoff_stops.0.do_number', 'DO-2');
        $stop = $page->get($p.'dropoff_stops.0');
        // (the postcode and town of the address show in the boxes under it)
        $this->assertSame(['ACME INDUSTRIES', 'Person A', '03-1111 1111', 'Lot 6, Jalan Contoh', '41000', 'Klang'], [$stop['name'], $stop['pic_name'], $stop['pic_phone'], $stop['location'], $stop['postcode'], $stop['city']]);

        // none picked again: no name left behind; picked again: back
        $page->set($p.'dropoff_stops.0.party_id', '')->assertSet($p.'dropoff_stops.0.name', '')
            ->set($p.'dropoff_stops.0.party_id', (string) $second->id)->assertSet($p.'dropoff_stops.0.name', 'ACME INDUSTRIES');

        // Consignee 3, then removed and added again: Consignee 2 keeps its values
        $page->call('inOrder', 0, 'addStop', 0, 'dropoff')
            ->set($p.'dropoff_stops.1.party_id', (string) $third->id)->set($p.'dropoff_stops.1.do_number', 'DO-3')
            ->assertSeeHtml('aria-label="Consignee 3"')
            ->call('inOrder', 0, 'removeStop', 0, 'dropoff', 1)
            ->assertSet($p.'dropoff_stops.0.name', 'ACME INDUSTRIES')
            ->call('inOrder', 0, 'addStop', 0, 'dropoff')
            ->set($p.'dropoff_stops.1.party_id', (string) $third->id)->set($p.'dropoff_stops.1.do_number', 'DO-3');

        // Consignee 3 goes to another area than Consignee 1 (Question 5)
        $far = Location::query()->firstOrCreate(['name' => 'Testville'], ['code' => 'TESTVILLE', 'is_active' => true]);
        $page->set($p.'dropoff_stops.1.location_id', (string) $far->id);

        // a further consignee without a DO number is refused
        $page->set($p.'dropoff_stops.1.do_number', '')->call('saveAndPrint')->assertHasErrors();
        $page->set($p.'dropoff_stops.1.do_number', 'DO-3')->call('saveAndPrint')->assertHasNoErrors();

        // saved: the three consignees with their names, DO numbers and addresses, on the order and its CSN
        $order = Quotation::query()->latest('id')->firstOrFail();
        $drops = collect($order->stops)->where('type', 'dropoff')->values();
        $this->assertSame(['ZEBRA HARDWARE', 'ACME INDUSTRIES', 'BETA SUPPLIES'], $drops->pluck('name')->all());
        $this->assertSame(['DO-1', 'DO-2', 'DO-3'], $drops->pluck('do_number')->all());
        $this->assertSame('Lot 7, Jalan Contoh, 41000 Klang', $drops[2]['location']);
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->firstOrFail();
        $this->assertSame(['ZEBRA HARDWARE', 'ACME INDUSTRIES', 'BETA SUPPLIES'], collect($csn->stops)->where('type', 'dropoff')->pluck('name')->values()->all());

        // the printed CSN: each consignee under its own To area, not Consignee 1's (Question 5)
        $printed = app(\App\Support\CsnDocumentData::class)->fromConsignmentNote($csn->fresh())['consignees'];
        $this->assertSame('Testville', $printed[2]['to_area']);
        $this->assertArrayNotHasKey('to_area', $printed[0]);
        $document = app(\App\Support\CsnDocumentData::class)->fromConsignmentNote($csn->fresh());
        $html = view('pdf.consignment-note', ['document' => $document, 'meta' => $document['meta']])->render();
        $this->assertSame(1, substr_count($html, 'To Area:</span> Testville'));
        $this->assertSame(2, substr_count($html, 'To Area:</span> Klang'));
        // the Order Form names each consignee's To area too
        $form = view('pdf.quotation', ['quotation' => $order->fresh()])->render();
        $this->assertSame(1, substr_count($form, 'To Area: Testville'));

        // Edit order: the further consignees come back, each name shown in its one Consignee field
        $edit = Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])->assertOk()
            ->assertSet($p.'multi_dropoff', true)
            ->assertSet($p.'dropoff_stops.0.name', 'ACME INDUSTRIES')
            ->assertSet($p.'dropoff_stops.1.name', 'BETA SUPPLIES')
            ->assertDontSeeHtml('placeholder="Consignee name"');
        $this->assertStringContainsString('<option value="">ACME INDUSTRIES</option>', $edit->html());
    }
}
