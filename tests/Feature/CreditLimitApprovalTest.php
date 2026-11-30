<?php

namespace Tests\Feature;

use App\Domains\Billing\Models\Invoice;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\EvaluateCreditEligibility;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Domains\Quotation\Models\CreditApprovalRequest;
use App\Enums\QuotationStatus;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A Credit / Term order needs the Branch Manager's credit approval only when it takes the customer over the credit
 * limit (user, 30 Nov 2026) - not for an overdue invoice, not for where its price came from. Dummy names only.
 */
class CreditLimitApprovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_an_order_over_the_credit_limit_needs_approval(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');

        $base = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer = fn (string $code, float $limit) => tap($base->replicate()->fill([
            'code' => $code, 'company_name' => 'ACME '.$code, 'is_credit' => true, 'credit_limit' => $limit, 'credit_term_days' => 30, 'default_order_type' => 'term',
        ]))->save();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // a Credit / Term order of RM $amount (no SST: an order under a new customer may add it, so the total is read back)
        $order = function (Customer $c, float $amount) use ($admin, $sales, $kl, $company) {
            $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store',
                'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => $amount]]];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $c->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $admin);

            return $records->first()->fresh();
        };
        $held = fn ($record) => $record->status === QuotationStatus::PendingApproval;

        // limit RM 1,000: the first order is under it - confirmed, its CSN created, nothing to approve
        $a = $customer('T-CR1', 1000);
        $first = $order($a, 400);
        $this->assertFalse($held($first));
        $this->assertSame(1, $first->consignmentNotes()->count());
        // it is not billed yet (Credit / Term is invoiced at the month's end) but counts as owed
        $this->assertSame((float) $first->total_amount, EvaluateCreditEligibility::outstanding($a));

        // the second stays under the limit with it; the third takes the customer over: held for approval
        $this->assertFalse($held($order($a, 400)));
        $third = $order($a, 400);
        $this->assertTrue($held($third));
        $request = CreditApprovalRequest::query()->where('quotation_id', $third->id)->firstOrFail();
        $this->assertStringContainsString('Credit limit exceeded', $request->reason);
        $this->assertSame(0, $third->consignmentNotes()->count());

        // an overdue invoice no longer holds an order that is within the limit
        $b = $customer('T-CR2', 5000);
        Invoice::query()->create(array_merge(['company_id' => $company->id, 'source_branch_id' => $kl->id], [
            'customer_id' => $b->id, 'number' => 'T-INV-OVERDUE', 'type' => 'term', 'status' => 'outstanding', 'subtotal' => 100, 'tax_amount' => 0, 'total_amount' => 100,
            'invoice_date' => today()->subDays(90)->toDateString(), 'due_date' => today()->subDays(60)->toDateString(),
        ]));
        $this->assertSame(100.0, EvaluateCreditEligibility::outstanding($b));
        $this->assertFalse($held($order($b, 400)));

        // no credit limit on the customer (0): never held
        $c = $customer('T-CR3', 0);
        $this->assertFalse($held($order($c, 9000)));
        $this->assertSame(1, CreditApprovalRequest::query()->count());
    }
}
