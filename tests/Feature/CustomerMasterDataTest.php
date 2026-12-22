<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Customer;
use App\Filament\Resources\CustomerResource\Pages\CreateCustomer;
use App\Filament\Resources\CustomerResource\Pages\EditCustomer;
use App\Filament\Resources\CustomerResource\Pages\ViewCustomer;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The customer form and page follow the client's "Customer Master Data V2" (user, 16 Nov 2026): ACCOUNT, CREDIT TERM
 * and NOTES; the delivery address and the fields the document dropped are gone from the form.
 */
class CustomerMasterDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_customer_form_has_the_documents_fields_and_debtor_type_decides_credit(): void
    {
        $this->seed();
        Permissions::flush();

        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->whereNotNull('company_id')->firstOrFail();
        $customer->forceFill(['default_order_type' => 'cash', 'is_credit' => false])->save();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($customer->company);

        // the fields of the document are on the form; the ones it dropped are not
        Livewire::test(EditCustomer::class, ['record' => $customer->getRouteKey()])
            ->assertFormFieldExists('code')
            ->assertFormFieldExists('default_order_type')
            ->assertFormFieldExists('company_name')
            ->assertFormFieldExists('brn')
            ->assertFormFieldExists('address')
            ->assertFormFieldExists('postcode')
            ->assertFormFieldExists('mobile')
            ->assertFormFieldExists('email')
            ->assertFormFieldExists('gst_no')
            ->assertFormFieldExists('sst_registration_no')
            ->assertFormFieldExists('tax_type')
            ->assertFormFieldExists('tin')
            ->assertFormFieldExists('msic_code')
            ->assertFormFieldExists('msic_code_2')
            ->assertFormFieldExists('msic_code_3')
            ->assertFormFieldExists('credit_term_days')
            ->assertFormFieldExists('credit_limit')
            ->assertFormFieldExists('aging_on')
            ->assertFormFieldExists('statement_type')
            ->assertFormFieldExists('account_opening_date')
            ->assertFormFieldExists('mailing_address')
            ->assertFormFieldExists('mailing_statement_remark')
            ->assertFormFieldExists('own_note')
            ->assertFormFieldDoesNotExist('delivery_address_text')
            ->assertFormFieldDoesNotExist('delivery_postcode')
            ->assertFormFieldDoesNotExist('area')
            ->assertFormFieldDoesNotExist('control_account')
            ->assertFormFieldDoesNotExist('is_group_company')
            ->assertFormFieldDoesNotExist('display_term')
            ->assertFormFieldDoesNotExist('currency')
            // no duplicates (client, 23 Nov 2026): the e-invoice uses the account's details; the Charge SST switch is back (user, 23 Dec 2026)
            ->assertFormFieldDoesNotExist('einvoice_buyer_name')
            ->assertFormFieldDoesNotExist('einvoice_tin')
            ->assertFormFieldDoesNotExist('einvoice_address')
            ->assertFormFieldExists('charges_sst')
            ->assertFormSet(['default_order_type' => 'cash'])
            // Debtor type Credit makes it a credit customer; the new note fields are saved
            ->fillForm([
                'default_order_type' => 'term',
                'credit_limit' => 50000,
                'account_opening_date' => '2026-01-15',
                'mailing_address' => 'PO Box 12, 50000 Kuala Lumpur',
                'own_note' => 'Calls before delivery',
                'mobile' => '012-345 6789',
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $customer = $customer->fresh();
        $this->assertSame('term', $customer->default_order_type);
        $this->assertTrue((bool) $customer->is_credit);
        $this->assertSame('2026-01-15', $customer->account_opening_date->toDateString());
        $this->assertSame('PO Box 12, 50000 Kuala Lumpur', $customer->mailing_address);
        $this->assertSame('Calls before delivery', $customer->own_note);
        $this->assertSame('012-345 6789', $customer->mobile);

        // back to COD: no longer a credit customer
        Livewire::test(EditCustomer::class, ['record' => $customer->getRouteKey()])
            ->fillForm(['default_order_type' => 'cod'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertFalse((bool) $customer->fresh()->is_credit);

        // the customer page shows the same groups
        Livewire::test(ViewCustomer::class, ['record' => $customer->getRouteKey()])
            ->assertSee('Debtor account code')
            ->assertSee('Debtor type')
            ->assertSee('Billing address')
            ->assertSee('Credit term')
            ->assertSee('Account opening date')
            ->assertSee('Mailing address')
            ->assertSee('Internal office note')
            ->assertDontSee('Delivery address')
            ->assertDontSee('Control account');

        // a new customer needs only its name
        Livewire::test(CreateCustomer::class)
            ->fillForm(['company_name' => 'New Debtor Sdn Bhd', 'default_order_type' => 'term'])
            ->call('create')
            ->assertHasNoFormErrors();
        $created = Customer::query()->where('company_name', 'New Debtor Sdn Bhd')->firstOrFail();
        $this->assertNotEmpty($created->code);
        $this->assertTrue((bool) $created->is_credit);
    }

    public function test_a_new_customer_pays_sst_and_is_a_cash_customer(): void
    {
        $this->seed();
        $company = \App\Domains\MasterData\Models\Company::query()->firstOrFail();
        $this->actingAs(\App\Models\User::query()->where('is_hq', true)->firstOrFail(), 'web');
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        \Filament\Facades\Filament::setTenant($company);

        // the Create form starts as a Cash customer that pays SST (client, 23 Nov 2026)
        \Livewire\Livewire::test(\App\Filament\Resources\CustomerResource\Pages\CreateCustomer::class)
            ->assertFormSet(['tax_type' => 'SV-6', 'charges_sst' => true, 'default_order_type' => 'cash', 'credit_term_days' => 0]);

        // a customer made anywhere else (registration, import) too; the Charge SST switch decides, not the code (user, 23 Dec 2026)
        $customer = \App\Domains\MasterData\Models\Customer::query()->create(['company_id' => $company->id, 'branch_id' => $company->branch_id, 'code' => 'T-NEW1', 'company_name' => 'ACME INDUSTRIES', 'status' => 'active']);
        $this->assertSame('SV-6', $customer->tax_type);
        $this->assertTrue((bool) $customer->fresh()->charges_sst);
        $customer->update(['tax_type' => null]);
        $this->assertTrue((bool) $customer->fresh()->charges_sst);
        $customer->update(['charges_sst' => false, 'tax_type' => 'SV-6']);
        $this->assertFalse((bool) $customer->fresh()->charges_sst);
        $this->assertSame(0.0, \App\Support\QuotationMatrix::sstFor($customer->fresh(), 100));
        // made with a code and no switch (the import): follows the code
        $imported = \App\Domains\MasterData\Models\Customer::query()->create(['company_id' => $company->id, 'branch_id' => $company->branch_id, 'code' => 'T-NEW2', 'company_name' => 'BETA SUPPLIES', 'status' => 'active', 'tax_type' => null]);
        $this->assertFalse((bool) $imported->fresh()->charges_sst);
    }

    /** The Special price tab exports a PDF as well as the Excel file (user, 26 Nov 2026). */
    public function test_the_special_prices_export_as_a_pdf(): void
    {
        $this->seed();
        $company = \App\Domains\MasterData\Models\Company::query()->firstOrFail();
        $customer = \App\Domains\MasterData\Models\Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['code' => 'T-SP1', 'company_name' => 'ACME INDUSTRIES']);
        $uom = \App\Domains\MasterData\Models\Uom::query()->create(['branch_id' => $company->branch_id, 'is_active' => true, 'category' => 'measurement', 'sub_category' => 'Carton', 'code' => 'TC', 'name' => 'Test Carton']);
        $to = \App\Domains\MasterData\Models\Location::query()->firstOrCreate(['name' => 'Klang'], ['code' => 'KLANG', 'is_active' => true]);
        \App\Domains\MasterData\Models\UomRateTier::query()->create(['uom_id' => $uom->id, 'location_id' => $to->id, 'customer_code' => 'T-SP1', 'branch_id' => $company->branch_id, 'min_qty' => 1, 'price' => 15]);

        $this->actingAs(\App\Models\User::query()->where('is_hq', true)->firstOrFail(), 'web');
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        \Filament\Facades\Filament::setTenant($company);

        \Livewire\Livewire::test(\App\Filament\Resources\CustomerResource\Pages\ViewCustomer::class, ['record' => $customer->getRouteKey()])
            ->assertSee('Export special price (PDF)')
            ->assertSee('Export special price (Excel)');

        $response = \App\Support\SpecialPriceExport::downloadPdf($customer);
        ob_start();
        $response->sendContent();
        $pdf = ob_get_clean();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('.pdf', (string) $response->headers->get('Content-Disposition'));
        $text = (new \Smalot\PdfParser\Parser)->parseContent($pdf)->getText();
        $this->assertStringContainsString('SPECIAL PRICE', $text);
        $this->assertStringContainsString('ACME INDUSTRIES', $text);
        // in the layout of the quotation PDF (user, 30 Nov 2026): the product as a line, a column per drop-off location
        $this->assertStringContainsString('TEST CARTON', $text);
        $this->assertStringContainsString('KLANG', $text);
        // the quotation layout prints in capitals (user, 9 Dec 2026)
        $this->assertStringContainsString('PLEASE FIND THE TRANSPORTATION CHARGES', $text);
        $this->assertStringContainsString('15.00', $text);
    }
}
