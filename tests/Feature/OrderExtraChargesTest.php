<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\DropOffMinCharge;
use App\Domains\MasterData\Models\Location;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\UpdateOrderRecords;
use App\Filament\Pages\EditOrder;
use App\Models\User;
use App\Support\OrderMinimumCharge;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Extra charges on an order (client, 21 Dec 2026): forklift, manpower ... a name and an amount keyed on the order,
 * added on top and never counted towards the minimum charge. The client's example: a carton of RM 40 to a jetty
 * (minimum RM 80) with a forklift of RM 50 = 40 + 40 top-up + 50 = RM 130.
 */
class OrderExtraChargesTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_extra_charge_is_added_on_top_and_does_not_count_towards_the_minimum(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        DropOffMinCharge::query()->create(['branch_id' => $kl->id, 'name' => 'Jetty', 'minimum_charge' => 80, 'is_active' => true]);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $order = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [[
            'order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'drop_off_location' => 'Testville', 'service_type' => 'pickup',
            'to_location_id' => Location::query()->firstOrFail()->id, 'drop_off_type' => 'jetty',
            'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 40]],
            // a row left empty on the page is dropped
            'extra_charges' => [['name' => 'Forklift', 'amount' => 50], ['name' => '', 'amount' => null]],
        ]]], $admin, $kl, $company)['orders']->first()->fresh();

        $line = fn (string $name) => $order->lines()->where('item_name', $name)->first();

        $this->assertSame(40.0, (float) $line(OrderMinimumCharge::LINE)?->line_total, 'the delivery reaches the minimum by itself');
        $this->assertSame(50.0, (float) $line('Forklift')?->line_total);
        $this->assertSame('extra', $line('Forklift')->charge_type);
        $this->assertSame(130.0, (float) $order->subtotal);
        $this->assertSame(['Test Carton'], UpdateOrderRecords::productLines($order)->pluck('item_name')->all(), 'a charge is not a product');

        // Edit order shows it, and a second charge is added there
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])
            ->assertOk()
            ->assertSee('Extra charges')
            ->assertSet('orders.0.pairs.0.extra_charges.0.name', 'Forklift')
            ->call('inOrder', 0, 'addExtraCharge', 0)
            ->set('orders.0.pairs.0.extra_charges.1.name', 'Manpower')
            ->set('orders.0.pairs.0.extra_charges.1.amount', 30)
            ->call('save')
            ->assertHasNoErrors();

        $order->refresh();
        $this->assertSame(40.0, (float) $line(OrderMinimumCharge::LINE)?->line_total);
        $this->assertSame(30.0, (float) $line('Manpower')?->line_total);
        $this->assertSame(160.0, (float) $order->subtotal);
    }

    /** The Cash Bill of the client's example: one amount per CSN, the top-up and the forklift inside it. */
    public function test_the_cash_bill_prints_one_amount_with_the_top_up_and_the_extra_charge_inside(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        DropOffMinCharge::query()->create(['branch_id' => $kl->id, 'name' => 'Jetty', 'minimum_charge' => 80, 'is_active' => true]);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $bill = function (array $charges) use ($customer, $admin, $kl, $company) {
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [[
                'order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'drop_off_location' => 'Testville', 'service_type' => 'pickup',
                'to_location_id' => Location::query()->firstOrFail()->id, 'drop_off_type' => 'jetty',
                'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 40]],
                'extra_charges' => $charges,
            ]]], $admin, $kl, $company)['orders'];
            app(\App\Domains\Billing\Actions\RecordOrderCreationPayment::class)->execute($records, ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin);
            $invoice = \App\Domains\Billing\Models\Invoice::query()->where('quotation_id', $records->first()->id)->where('type', 'cash_bill')->firstOrFail();

            return app(\App\Support\InvoiceDocumentData::class)->fromInvoice($invoice->fresh());
        };

        // no forklift: the carton delivery prints as RM 80, one line, no top-up line
        $plain = $bill([]);
        $this->assertCount(1, $plain['lines']);
        $this->assertSame('80.00', $plain['lines'][0]['amount']);
        $this->assertSame('80.00', (string) $plain['totals']['subtotal_excl_tax']);
        $this->assertStringNotContainsString('Minimum charge', view('documents.invoice', $plain)->render());

        // forklift RM 50 (client, 21 Dec 2026: the bill separates the transportation and the extra charges): the
        // CSN's row is the transportation RM 80, the forklift has its own row (Additional charge), and the totals box shows both as one Total Charges
        $with = $bill([['name' => 'Forklift', 'amount' => 50]]);
        $this->assertCount(1, $with['lines']);
        $this->assertSame('80.00', $with['lines'][0]['amount']);
        $this->assertSame(['1 × Test Carton'], $with['lines'][0]['items']);
        $this->assertSame([['name' => 'Forklift', 'amount' => '50.00']], $with['lines'][0]['extras']);
        $this->assertSame('130.00', (string) $with['totals']['subtotal_excl_tax']);
        $html = view('documents.invoice', $with)->render();
        $this->assertStringContainsString('Additional charge: Forklift', $html);
        $this->assertStringContainsString('Total Charges (Excluding Tax)', $html);
        $this->assertStringNotContainsString('Transport Charges (Excluding Tax)', $html);
        // the lines add up to the total
        $n = fn (string $v) => (float) str_replace(',', '', $v);
        $this->assertEqualsWithDelta($n($with['totals']['total']), 80 + 50 + $n($with['totals']['tax_amount']) + $n($with['totals']['rounding']), 0.001);
        $this->assertArrayNotHasKey('subtotal_label', $plain['totals']);
    }

    /**
     * The CSN print (client via user, 24 Dec 2026): a forklift is an additional charge, not a thing that is carried.
     * It does not print as an item row with a quantity and a unit; it prints once as "Additional charges: Forklift".
     */
    public function test_the_csn_print_lists_an_extra_charge_as_an_additional_charge_not_as_an_item(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $print = function (array $charges) use ($customer, $admin, $kl, $company) {
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [[
                'order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'drop_off_location' => 'Testville', 'service_type' => 'pickup',
                'to_location_id' => Location::query()->firstOrFail()->id,
                'items' => [['item_name' => 'Test Pallet', 'uom' => 'Pallet', 'quantity' => 2, 'unit_price' => 40]],
                'extra_charges' => $charges,
            ]]], $admin, $kl, $company)['orders'];
            app(\App\Domains\Billing\Actions\RecordOrderCreationPayment::class)->execute($records, ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin);
            $csn = \App\Domains\Consignment\Models\ConsignmentNote::query()->where('quotation_id', $records->first()->id)->firstOrFail();
            $document = app(\App\Support\CsnDocumentData::class)->fromConsignmentNote($csn->fresh());

            return [$document, view('documents.consignment-note', array_merge($document, ['forPdf' => true]))->render(), $csn];
        };

        [$document, $html, $csn] = $print([['name' => 'Forklift', 'amount' => 50], ['name' => 'Manpower', 'amount' => 30]]);

        // the CSN still carries the charges (the bill prints them apart), the print's item rows do not
        $this->assertSame(['Forklift', 'Manpower'], $csn->lines->where('charge_type', 'extra')->pluck('item_name')->values()->all());
        $this->assertCount(1, $document['lines']);
        $this->assertStringContainsString('Test Pallet', $document['lines'][0]['description']);
        $this->assertSame(['Forklift', 'Manpower'], $document['additional_charges']);
        $this->assertStringContainsString('Additional charges: Forklift, Manpower', $html);
        $this->assertSame(1, substr_count($html, 'Forklift'));
        // one item row and the charges line: no row numbered 2
        $this->assertSame(1, preg_match_all('/<td class="csn-doc-no">\s*\d+\s*<\/td>/', $html));

        // an order with no extra charge prints no such line
        [$plain, $plainHtml] = $print([]);
        $this->assertSame([], $plain['additional_charges']);
        $this->assertStringNotContainsString('Additional charges', $plainHtml);
    }

    /** Create order: "+ Add extra charge" adds a row, its amount joins the total, Remove takes it off. */
    public function test_create_order_adds_and_removes_an_extra_charge_row(): void
    {
        $this->seed();
        Permissions::flush();

        $company = Company::query()->where('branch_id', Branch::query()->where('code', 'KL')->firstOrFail()->id)->firstOrFail();
        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $page = Livewire::test(\App\Filament\Pages\CreateOrder::class)
            ->assertOk()
            ->assertSee('Extra charges')
            ->assertSee('+ Add extra charge')
            ->call('inOrder', 0, 'addExtraCharge', 0)
            ->set('orders.0.pairs.0.extra_charges.0.name', 'Forklift')
            ->set('orders.0.pairs.0.extra_charges.0.amount', 50);

        $this->assertSame(50.0, (float) $page->instance()->pairTotals()['total']);

        $page->call('inOrder', 0, 'removeExtraCharge', 0, 0)->assertSet('orders.0.pairs.0.extra_charges', []);
        $this->assertSame(0.0, (float) $page->instance()->pairTotals()['total']);
    }
}
