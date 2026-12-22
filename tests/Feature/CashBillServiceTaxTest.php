<?php

namespace Tests\Feature;

use App\Domains\Billing\Actions\RecordOrderCreationPayment;
use App\Domains\Billing\Models\Invoice;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Models\User;
use App\Support\InvoiceDocumentData;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A cash bill shows its service tax (client, 1 Dec 2026: RM 15.00 + 6% printed "Transport Charges 15.90, Service Tax
 * 0.00"): the charges before tax, the tax, and their total. Dummy names only.
 */
class CashBillServiceTaxTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_cash_bill_keeps_and_prints_the_service_tax(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->forceFill(['tax_type' => 'SV-6', 'charges_sst' => true])->save();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $pair = ['order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'pickup',
            'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 15]]];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        $this->assertSame('15.90', (string) $records->first()->fresh()->total_amount);

        app(RecordOrderCreationPayment::class)->execute($records, ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin);

        // saved: charges, tax and total apart
        $bill = Invoice::query()->where('quotation_id', $records->first()->id)->where('type', 'cash_bill')->firstOrFail();
        $this->assertSame(['15.00', '0.90', '0.00', '15.90'], [(string) $bill->subtotal, (string) $bill->tax_amount, (string) $bill->rounding_amount, (string) $bill->total_amount]);

        // printed
        $printed = fn (Invoice $invoice) => array_values(array_intersect_key(app(InvoiceDocumentData::class)->fromInvoice($invoice)['totals'], array_flip(['subtotal_excl_tax', 'tax_amount', 'rounding', 'total'])));
        $this->assertSame(['15.00', '0.90', '0.00', '15.90'], $printed($bill->fresh()));

        // a cash bill saved before the fix (the tax inside the charges) prints right as well
        $bill->forceFill(['subtotal' => 15.90, 'tax_amount' => 0, 'rounding_amount' => 0])->save();
        $this->assertSame(['15.00', '0.90', '0.00', '15.90'], $printed($bill->fresh()));
    }
}
