<?php

namespace Tests\Feature;

use App\Domains\Billing\Actions\RecordOrderCreationPayment;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Models\User;
use App\Support\CashRounding;
use App\Support\InvoiceDocumentData;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The company's rounding (client, 9 Dec 2026), for Cash Bill and COD only: 1 to 7 sen down, 8 and 9 sen up -
 * RM 20.05 and RM 20.07 are RM 20.00, RM 20.08 is RM 20.10 - with the difference on the Rounding Adj. line. A Term
 * amount is never rounded. Dummy names only.
 */
class CashRoundingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_rule(): void
    {
        $this->assertSame([20.0, 20.0, 20.0, 20.1, 20.1, 20.1, 20.1, 0.0, 0.1], array_map(
            fn (float $amount) => CashRounding::round($amount),
            [20.00, 20.05, 20.07, 20.08, 20.09, 20.10, 20.17, 0.07, 0.08],
        ));
        $this->assertTrue(CashRounding::appliesTo('cash'));
        $this->assertTrue(CashRounding::appliesTo('cod'));
        $this->assertFalse(CashRounding::appliesTo('term'));
    }

    public function test_a_cash_order_is_rounded_and_its_cash_bill_prints_the_rounding(): void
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

        $order = function (float $price, string $type = 'cash') use ($customer, $admin, $kl, $company) {
            $pair = ['order_type' => $type, 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'pickup',
                'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => $price]]];

            return app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        };
        $printed = fn (Invoice $invoice) => array_values(array_intersect_key(app(InvoiceDocumentData::class)->fromInvoice($invoice)['totals'], array_flip(['subtotal_excl_tax', 'tax_amount', 'rounding', 'total'])));

        $amounts = fn ($model) => array_map('strval', array_values($model->fresh()->only(['subtotal', 'tax_amount', 'rounding_amount', 'total_amount'])));

        // 18.93 + 6% (1.14) = 20.07: down to 20.00
        $down = $order(18.93);
        $this->assertSame(['18.93', '1.14', '-0.07', '20.00'], $amounts($down->first()));
        // 18.94 + 6% (1.14) = 20.08: up to 20.10
        $up = $order(18.94);
        $this->assertSame(['18.94', '1.14', '0.02', '20.10'], $amounts($up->first()));

        // paid: the cash bill is the rounded amount, the rounding its own line; the CSN follows
        foreach ([[$down, ['18.93', '1.14', '-0.07', '20.00']], [$up, ['18.94', '1.14', '0.02', '20.10']]] as [$records, $expected]) {
            app(RecordOrderCreationPayment::class)->execute($records, ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin);
            $bill = Invoice::query()->where('quotation_id', $records->first()->id)->where('type', 'cash_bill')->firstOrFail();
            $this->assertSame($expected, $amounts($bill));
            $this->assertSame($expected, $printed($bill->fresh()));

            $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->first();

            if ($csn) {
                $this->assertSame([$expected[2], $expected[3]], [(string) $csn->rounding_amount, (string) $csn->total_amount]);
                $this->assertSame((float) $expected[0], $csn->amountBeforeTax());
            }
        }

        // without service tax (20.05 = 20.00): the cash bill still keeps the charges and the rounding apart
        $customer->forceFill(['tax_type' => null, 'charges_sst' => false])->save();
        $plain = $order(20.05);
        $this->assertSame(['20.05', '0.00', '-0.05', '20.00'], $amounts($plain->first()));
        app(RecordOrderCreationPayment::class)->execute($plain, ['method' => 'cash', 'payment_date' => now()->toDateString()], $admin);
        $plainBill = Invoice::query()->where('quotation_id', $plain->first()->id)->where('type', 'cash_bill')->firstOrFail();
        $this->assertSame(['20.05', '0.00', '-0.05', '20.00'], $amounts($plainBill));
        $this->assertSame(['20.05', '0.00', '-0.05', '20.00'], $printed($plainBill->fresh()));
        $customer->forceFill(['tax_type' => 'SV-6', 'charges_sst' => true])->save();

        // an order made before the rule keeps its amount
        config(['og.rounding.from' => now()->addDay()->toDateString()]);
        $this->assertSame(['18.93', '1.14', '0.00', '20.07'], $amounts($order(18.93)->first()));
    }
}
