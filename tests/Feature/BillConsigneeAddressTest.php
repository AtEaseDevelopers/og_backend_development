<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The table of a billing document (client, 26 Dec 2026): the consignee's full address prints under its name, and the
 * From / To columns are gone so the consignee column has the room.
 */
class BillConsigneeAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_cash_bill_prints_the_consignee_address_and_has_no_from_and_to_columns(): void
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

        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [[
            'order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'service_type' => 'pickup',
            'drop_off_location' => '12, Jalan Test 1, Taman Test, 81100 Testville, Johor',
            'to_location_id' => Location::query()->firstOrFail()->id,
            'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 2, 'unit_price' => 40]],
        ]]], $admin, $kl, $company)['orders'];
        app(\App\Domains\Billing\Actions\RecordOrderCreationPayment::class)->execute($records, ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin);
        $invoice = \App\Domains\Billing\Models\Invoice::query()->where('quotation_id', $records->first()->id)->where('type', 'cash_bill')->firstOrFail();

        $document = app(\App\Support\InvoiceDocumentData::class)->fromInvoice($invoice->fresh());
        $consignees = $document['lines'][0]['consignees'];
        $this->assertCount(1, $consignees);
        $this->assertSame('ACME INDUSTRIES', $consignees[0]['name']);
        $address = implode(' ', $consignees[0]['address']);
        $this->assertStringContainsString('12, JALAN TEST 1, TAMAN TEST, 81100 TESTVILLE, JOHOR', $address);
        // each part once
        foreach (['81100', 'TESTVILLE', 'JOHOR', 'TAMAN TEST'] as $part) {
            $this->assertSame(1, substr_count($address, $part), $part);
        }

        $html = view('documents.invoice', $document)->render();
        $this->assertStringContainsString('12, JALAN TEST 1, TAMAN TEST', $html);
        $this->assertStringNotContainsString('>From<', $html);
        $this->assertStringNotContainsString('>To<', $html);
        $this->assertStringContainsString('>Consignee<', $html);
    }
}
