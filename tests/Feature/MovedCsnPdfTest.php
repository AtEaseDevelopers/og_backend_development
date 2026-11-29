<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A CSN transferred to another company opens its PDF there too (user, 29 Nov 2026: Preview PDF gave 404 in JB). */
class MovedCsnPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_company_a_csn_was_transferred_to_opens_its_pdf(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $jb = Company::query()->where('code', 'JB')->firstOrFail();
        $other = Company::query()->whereNotIn('id', [$company->id, $jb->id])->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 10]]];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        app(ExpressCounterOrder::class)->execute($records, $admin);
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();

        $url = fn (Company $c) => '/admin/'.$c->code.'/consignment-notes/'.$csn->id.'/pdf';

        // its own company opens it; another company does not
        $this->get($url($company))->assertOk();
        $this->get($url($jb))->assertNotFound();

        // transferred to JB: JB opens it, its own company still does, a third company does not
        $csn->forceFill(['moved_to_company_id' => $jb->id, 'moved_at' => now(), 'moved_by' => $admin->id])->save();
        $this->get($url($jb))->assertOk();
        $this->get($url($company))->assertOk();
        $this->get($url($other))->assertNotFound();
    }
}
