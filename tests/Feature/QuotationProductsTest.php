<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Uom;
use App\Filament\Pages\CreateQuotation;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Create quotation: a product quoted without its size, extra charges, the Additional charges summary, Duplicate (user, 25 Nov 2026). */
class QuotationProductsTest extends TestCase
{
    use RefreshDatabase;

    /** The L, W, H and weight of a Measurement row are optional (user, 25 Nov 2026): the price may be given first. */
    public function test_a_measurement_product_is_quoted_with_or_without_its_size(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $band = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::MEASUREMENT, 'sub_category' => 'Test Crate', 'code' => 'TC-S', 'name' => 'Test Crate · small', 'max_lwh' => 180, 'max_weight' => 300]);
        $to = \App\Domains\MasterData\Models\Location::query()->firstOrCreate(['name' => 'Klang'], ['code' => 'KLANG', 'is_active' => true])->id;
        $customer = \App\Domains\MasterData\Models\Customer::query()->where('company_id', $company->id)->firstOrFail();

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $item = 'orders.0.pairs.0.items.0';
        Livewire::test(CreateQuotation::class)
            ->set('orders.0.form.party', 'customer:'.$customer->id)
            ->set("{$item}.kind", Uom::MEASUREMENT)
            ->set("{$item}.sub_category", 'Test Crate')
            // the size dropdown of Create order is offered (client, 1 Dec 2026); the size stays optional
            ->assertSee('Choose a size')
            ->set('orders.0.pairs.0.to_location_id', (string) $to)
            ->set("{$item}.special.range_a_from", '1')
            ->set("{$item}.special.range_a_price", '55')
            ->call('save')
            ->assertHasNoErrors();

        $quote = \App\Domains\Quotation\Models\Quote::query()->latest('id')->firstOrFail();
        $saved = $quote->pairs[0]['items'][0];
        $this->assertSame('Test Crate', $saved['item_name']);
        $this->assertSame('', (string) ($saved['length'] ?? ''));
        $this->assertSame('55', (string) $saved['special']['range_a_price']);

        // a size chosen fills L, W, H with the size's range (min - max) and the weight; the choice itself is not kept
        $sized = Livewire::test(CreateQuotation::class)
            ->set("{$item}.kind", Uom::MEASUREMENT)
            ->set("{$item}.sub_category", 'Test Crate')
            ->set("{$item}.size_band", (string) $band->id)
            ->assertSet("{$item}.size_band", '');
        $this->assertEquals([60, 60, 60], [$sized->get("{$item}.length_max"), $sized->get("{$item}.width_max"), $sized->get("{$item}.height_max")]);
        $this->assertEquals(300, $sized->get("{$item}.weight"));
    }

    /** Extra charges, the Additional charges summary and Duplicate on a product (user, 25 Nov 2026). */
    public function test_extra_charges_add_to_the_pickup_minimum_and_a_product_is_duplicated(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $area = fn (string $name) => \App\Domains\MasterData\Models\Location::query()->firstOrCreate(['name' => $name], ['code' => strtoupper($name), 'is_active' => true])->id;
        [$rawang, $klang] = [$area('Rawang'), $area('Klang')];

        Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::ITEM, 'sub_category' => 'Test Bag', 'code' => 'TB-25', 'name' => 'Test Bag 25kg']);
        Uom::query()->where('category', Uom::LORRY)->delete();
        Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::LORRY, 'sub_category' => 'Test Lorry', 'code' => 'TL-10', 'name' => 'Test Lorry 10 FT']);
        $product = fn (?int $from, $minimum, $extra, string $name = 'Carton') => ['from_location_id' => $from, 'extra_charge' => $extra, 'items' => [['item_name' => $name, 'special' => ['pickup_min_charge' => $minimum]]]];

        // the pick-up minimum plus the extra charges, by pickup point; the same point and amount share a line
        $lines = \App\Support\QuoteExtraCharges::lines([$product($rawang, 100, 250), $product($rawang, 100, 250, 'Pallet'), $product($klang, 80, ''), $product(null, 100, ''), $product(null, 100, 30, 'Drum')]);
        $this->assertSame([['PICK UP POINT RAWANG', 350.0], ['PICK UP POINT KLANG', 80.0], ['DRUM', 30.0]], array_map(fn (array $line) => [$line['label'], $line['amount']], $lines));
        // one point with two amounts: each line names its product
        $this->assertSame(['PICK UP POINT RAWANG (CARTON)', 'PICK UP POINT RAWANG (PALLET)'], array_column(\App\Support\QuoteExtraCharges::lines([$product($rawang, 100, 250), $product($rawang, 100, 0, 'Pallet')]), 'label'));

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $page = Livewire::test(CreateQuotation::class)
            ->assertSee('3. Additional charges')
            ->set('orders.0.form.pickups.0.location_id', (string) $rawang)
            ->set('orders.0.pairs.0.items.0.kind', Uom::MEASUREMENT)
            ->assertSee('Extra charges (RM)')
            ->set('orders.0.pairs.0.items.0.special.pickup_min_charge', '100')
            ->set('orders.0.form.pickups.0.extra_charge', '250')
            ->assertSee('PICK UP POINT RAWANG')
            ->assertSee('350.00')
            // an Item row lists the items of its sub-category (it listed none: the option's value was a number)
            ->set('orders.0.pairs.0.items.0.kind', Uom::ITEM)
            ->assertSeeHtml('<option value="Test Bag">Test Bag</option>')
            ->set('orders.0.pairs.0.items.0.sub_category', 'Test Bag')
            ->assertSee('Test Bag 25kg')
            // a type with one sub-category only has it chosen already
            ->set('orders.0.pairs.0.items.0.kind', Uom::LORRY)
            ->assertSet('orders.0.pairs.0.items.0.sub_category', 'Test Lorry')
            ->assertSee('Test Lorry 10 FT')
            // Duplicate: the same product again under it
            ->call('inOrder', 0, 'duplicatePair', 0)
            ->assertSet('orders.0.pairs.1.from_location_id', (string) $rawang)
            ->assertSee('Product 2');
        $this->assertCount(2, $page->get('orders.0.pairs'));
    }

    /** The Quotation list has the column filters of the other lists (user, 25 Nov 2026). */
    public function test_the_quotation_list_filters_by_a_columns_values(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $quote = fn (string $type) => \App\Domains\Quotation\Models\Quote::query()->create(['company_id' => $company->id, 'branch_id' => $kl->id, 'status' => \App\Domains\Quotation\Models\Quote::PENDING, 'type' => $type, 'quote_date' => today(), 'form' => [], 'pairs' => [], 'total_amount' => 0]);
        $list = $quote(\App\Domains\Quotation\Models\Quote::TYPE_PRICE_LIST);
        $customer = $quote(\App\Domains\Quotation\Models\Quote::TYPE_CUSTOMER);

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $page = Livewire::test(\App\Filament\Resources\QuoteResource\Pages\ListQuotes::class)->assertSet('ogExcelEnabled', true);

        // the checklist of a column is what its cells show; a date column gets a date range
        $numbers = $page->instance()->ogExcelOptions('number');
        $this->assertSame('list', $numbers['type']);
        $this->assertEqualsCanonicalizing([$list->number, $customer->number], array_column($numbers['values'], 'value'));
        $this->assertSame('date', $page->instance()->ogExcelOptions('quote_date')['type']);
        // Type, PIC, Contact person, Products and Total are off the list (user, 26 Nov 2026)
        $this->assertSame(['number', 'party', 'creator.name', 'quote_date', 'status'], array_keys($page->instance()->getTable()->getColumns()));

        $page->call('ogExcelApply', 'number', ['values' => [$list->number]])
            ->assertCanSeeTableRecords([$list])
            ->assertCanNotSeeTableRecords([$customer])
            ->call('ogExcelApply', 'number', null)
            ->assertCanSeeTableRecords([$list, $customer]);
    }

    /** An accepted quotation opens its own page, read only, with the PDF at the top right (user, 26 Nov 2026). */
    public function test_an_accepted_quotation_is_viewed_not_edited(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $customer = \App\Domains\MasterData\Models\Customer::query()->where('company_id', $company->id)->firstOrFail();
        $quote = \App\Domains\Quotation\Models\Quote::query()->create([
            'company_id' => $company->id, 'branch_id' => $kl->id, 'customer_id' => $customer->id, 'type' => \App\Domains\Quotation\Models\Quote::TYPE_CUSTOMER,
            'status' => \App\Domains\Quotation\Models\Quote::PENDING, 'quote_date' => today(), 'form' => [], 'total_amount' => 0,
            'pairs' => [['extra_charge' => '250', 'items' => [['item_name' => 'Carton', 'special' => ['range_a_from' => '1', 'range_a_price' => '55']]]]],
        ]);

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // pending: the form to edit, as before
        Livewire::withQueryParams(['quote' => $quote->id])->test(CreateQuotation::class)
            ->assertSet('viewOnly', false)
            ->assertSee('Edit quotation '.$quote->number);

        $quote->forceFill(['status' => \App\Domains\Quotation\Models\Quote::ACCEPTED, 'accepted_by' => 'Ali', 'accepted_at' => now()])->save();

        // accepted: the same page, read only - its PDF, no Save, and nothing sent to it changes the quotation
        $page = Livewire::withQueryParams(['quote' => $quote->id])->test(CreateQuotation::class)
            ->assertSet('viewOnly', true)
            ->assertSee('Quotation '.$quote->number)
            ->assertSee('Accepted by Ali')
            ->assertSeeHtml(\App\Filament\Resources\QuoteResource::pdfUrl($quote))
            ->assertSee('Back to quotations')
            ->assertDontSee('Save quotation')
            // its own page (user, 26 Nov 2026): details and products laid out to read, no form fields
            ->assertViewIs('filament.pages.quotation-view')
            ->assertSee('Quotation details')
            ->assertSee('Products · 1')
            ->assertSee('RM 55.00')
            ->assertSeeHtml(e(\App\Filament\Resources\CustomerResource::specialPriceUrl($customer)))
            ->assertDontSeeHtml('<input type="text"')
            // the extra charges of the row are the pickup's now
            ->assertSet('orders.0.form.pickups.0.extra_charge', '250');
        $page->call('save')->assertForbidden();
        $this->assertSame('250', (string) $quote->fresh()->pairs[0]['extra_charge']);

        // every row of the list opens its quotation
        Livewire::test(\App\Filament\Resources\QuoteResource\Pages\ListQuotes::class)
            ->assertTableActionVisible('view', $quote)
            ->assertTableActionHidden('edit', $quote);
        $this->assertStringContainsString('quote='.$quote->id, (string) \App\Filament\Resources\QuoteResource::table(\Filament\Tables\Table::make(app(\App\Filament\Resources\QuoteResource\Pages\ListQuotes::class)))->getRecordUrl($quote));
    }

    /** A customer searched for without a quotation leads to its special prices (user, 26 Nov 2026). */
    public function test_a_customer_without_a_quotation_leads_to_its_special_prices(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $customer = \App\Domains\MasterData\Models\Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['company_name' => 'ZEBRA OLD SYSTEM SDN BHD', 'code' => 'Z-OLD1']);

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $url = \App\Filament\Resources\CustomerResource::specialPriceUrl($customer);
        $this->assertStringContainsString('tab=special-price', $url);

        Livewire::test(\App\Filament\Resources\QuoteResource\Pages\ListQuotes::class)
            ->set('search', 'zebra old')
            ->assertSee('ZEBRA OLD SYSTEM SDN BHD has no quotation')
            // the customer's row above the empty list, with the two buttons of a customer that has quotations
            ->assertSee('Z-OLD1 — ZEBRA OLD SYSTEM SDN BHD')
            ->assertSee('View special price')
            ->assertSee('Edit special price')
            ->assertDontSee('Open in new tab')
            // View special price opens the PDF of the special prices itself (user, 6 Dec 2026), not the customer's tab
            ->assertSeeHtml(e(route('filament.admin.customers.special-price.pdf', ['tenant' => $company, 'customer' => $customer->id])))
            ->assertDontSeeHtml(e($url))
            // Edit: a new quotation filled with its special prices (user, 26 Nov 2026)
            ->assertSeeHtml(e(CreateQuotation::getUrl(['from_customer' => $customer->id])))
            // a search that names no customer: the usual empty list
            ->set('search', 'nothing-like-this')
            ->assertSee('No quotations')
            ->assertDontSee('View special price');
    }

    /** "Edit" on a customer without a quotation: a new quotation filled with its special prices (user, 26 Nov 2026). */
    public function test_a_quotation_is_made_up_from_the_special_prices(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $customer = \App\Domains\MasterData\Models\Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['code' => 'Z-OLD2', 'company_name' => 'ACME INDUSTRIES']);
        $uom = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::MEASUREMENT, 'sub_category' => 'Test Crate', 'code' => 'TC-S', 'name' => 'Test Crate · small']);
        $area = fn (string $name) => \App\Domains\MasterData\Models\Location::query()->firstOrCreate(['name' => $name], ['code' => strtoupper($name), 'is_active' => true])->id;
        [$klang, $rawang] = [$area('Klang'), $area('Rawang')];
        foreach ([[1, 9, 20], [10, null, 15]] as [$from, $to, $price]) {
            \App\Domains\MasterData\Models\UomRateTier::query()->create(['uom_id' => $uom->id, 'location_id' => $klang, 'customer_code' => 'Z-OLD2', 'branch_id' => $kl->id, 'pickup_location' => 'Rawang', 'pickup_min_charge' => 100, 'min_qty' => $from, 'max_qty' => $to, 'price' => $price]);
        }

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $item = 'orders.0.pairs.0.items.0';
        Livewire::withQueryParams(['from_customer' => $customer->id])->test(CreateQuotation::class)
            ->assertSee('Prefilled from ACME INDUSTRIES')->assertSee('special prices')
            ->assertSet('orders.0.form.party', 'customer:'.$customer->id)
            ->assertSet('orders.0.pairs.0.to_location_id', (string) $klang)
            ->assertSet('orders.0.pairs.0.from_location_id', (string) $rawang)
            ->assertSet("{$item}.catalog_key", 'uom:'.$uom->id)
            ->assertSet("{$item}.special.pickup_min_charge", '100.00')
            ->assertSet("{$item}.special.range_a_price", '20.00')
            ->assertSet("{$item}.special.range_b_from", '10')
            ->assertSet("{$item}.ranges_shown", 2)
            ->call('save')
            ->assertHasNoErrors();

        $quote = \App\Domains\Quotation\Models\Quote::query()->latest('id')->firstOrFail();
        $this->assertSame($customer->id, $quote->customer_id);
        $this->assertSame('15.00', (string) $quote->pairs[0]['items'][0]['special']['range_b_price']);

        // the customer has a quotation now: "Edit special price" is a row of its own above the quotations (user,
        // 2 Dec 2026) - another new quotation from the special prices, not the row's own Edit, which opens that quotation
        $new = CreateQuotation::getUrl(['from_customer' => $customer->id]);
        $list = \App\Filament\Resources\QuoteResource\Pages\ListQuotes::class;
        Livewire::test($list)
            ->assertSee('Edit special price')
            ->assertSeeHtml('href="'.e($new).'"')
            // and a button that opens the PDF of the customer's special prices (user, 6 Dec 2026)
            ->assertSee('View special price')
            ->assertSeeHtml('href="'.e(route('filament.admin.customers.special-price.pdf', ['tenant' => $company, 'customer' => $customer->id])).'"')
            ->assertTableActionDoesNotExist('special_price_edit')
            ->assertTableActionHasUrl('edit', CreateQuotation::getUrl(['quote' => $quote->id]), $quote);
        $this->assertNotSame($new, CreateQuotation::getUrl(['quote' => $quote->id]));

        // the PDF itself: shown in the browser, the same document as Export special price (PDF)
        $pdf = $this->get(route('filament.admin.customers.special-price.pdf', ['tenant' => $company, 'customer' => $customer->id]));
        $pdf->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $this->assertStringContainsString('inline', (string) $pdf->headers->get('content-disposition'));

        // a second quotation of the customer: still one row with the button
        $second = $quote->duplicate();
        Livewire::test($list)->assertSee('Edit special price');
        $this->assertSame(1, substr_count(Livewire::test($list)->html(), 'Edit special price'));

        // a search that matches more than one customer: no button; one that matches this customer only: the button
        $other = \App\Domains\MasterData\Models\Customer::query()->create(['company_id' => $company->id, 'code' => 'Z-OLD3', 'company_name' => 'ACME TRADING']);
        $second->update(['customer_id' => $other->id]);
        Livewire::test($list)->set('search', 'ACME')->assertDontSee('Edit special price')
            ->set('search', 'ACME IND')->assertSee('Edit special price');
        $second->delete();

        // a customer without special prices: nothing to fill it with, no button
        \App\Domains\MasterData\Models\UomRateTier::query()->where('customer_code', 'Z-OLD2')->delete();
        (new \ReflectionProperty(\App\Filament\Resources\QuoteResource::class, 'ogSpecialPriced'))->setValue(null, []);
        Livewire::test($list)->assertDontSee('Edit special price');
    }
}
