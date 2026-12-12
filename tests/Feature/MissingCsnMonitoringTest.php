<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Actions\AssignCsnToLorry;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Enums\CsnStatus;
use App\Models\User;
use App\Support\MissingCsnMonitoringData;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Missing CSN Monitoring (client, 26 Nov 2026): the CSNs delivered over 7 days ago whose original has not come back. */
class MissingCsnMonitoringTest extends TestCase
{
    use RefreshDatabase;

    public function test_csns_past_the_return_period_are_listed_without_a_refresh(): void
    {
        $this->seed();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $staff = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);
        $lorry = Lorry::query()->where('is_active', true)->firstOrFail();

        $this->actingAs($staff, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // a Credit CSN delivered some days ago
        $delivered = function (int $daysAgo) use ($customer, $sales, $staff, $kl, $company, $lorry): ConsignmentNote {
            $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 10]]];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $staff, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $staff);
            $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
            $do = app(AssignCsnToLorry::class)->execute($csn, $lorry, now()->subDays($daysAgo)->toDateString(), null, $staff);
            $do->update(['status' => 'delivered', 'delivered_at' => now()->subDays($daysAgo)]);
            $csn->update(['status' => CsnStatus::Delivered->value, 'return_status' => 'pending_return']);

            return $csn->fresh();
        };

        $late = $delivered(10);
        $recent = $delivered(3);
        $returned = $delivered(12);
        $returned->update(['return_status' => 'returned']);

        // no Refresh and no nightly job: the overdue CSN is listed
        $data = app(MissingCsnMonitoringData::class)->for(['monitoring_date' => today()->toDateString()]);
        $this->assertSame(['unreturned' => 2, 'pending_return' => 1, 'missing' => 1], $data['stats']);
        $this->assertSame([$late->number], array_column($data['rows'], 'csn_number'));
        $this->assertSame('UNRETURNED', $data['rows'][0]['status_label']);
        $this->assertSame('3', $data['rows'][0]['days_since_due_label']);

        // 'Show all unreturned': the one still within its 7 days as well
        $all = app(MissingCsnMonitoringData::class)->for(['monitoring_date' => today()->toDateString(), 'status' => 'all']);
        $this->assertEqualsCanonicalizing([$late->number, $recent->number], array_column($all['rows'], 'csn_number'));
    }
}
