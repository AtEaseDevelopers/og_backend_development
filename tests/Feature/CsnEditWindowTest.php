<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Filament\Resources\ConsignmentNoteResource\Pages\EditConsignmentNote;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A CSN has no Edit of its own (client, 18 Dec 2026): it is changed from its order only. Before: amended for 15 minutes
 * after it was created, then by a super admin (6 Dec 2026).
 */
class CsnEditWindowTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_csn_is_not_edited_on_its_own_by_anyone(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

        // a counter clerk of the company: staff, not a super admin
        $clerk = User::factory()->create(['is_active' => true, 'is_hq' => false]);
        $clerk->assignRole('counter');
        $clerk->companies()->sync([$company->id]);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'ACME RECIEVER', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 100]]];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        app(ExpressCounterOrder::class)->execute($records, $admin);
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();

        // just created: not by the staff
        $this->actingAs($clerk, 'web');
        Permissions::flush();
        $this->assertFalse(ConsignmentNoteResource::canEdit($csn));
        Livewire::test(EditConsignmentNote::class, ['record' => $csn->getRouteKey()])->assertForbidden();

        // and not by a super admin
        $this->actingAs($admin, 'web');
        Permissions::flush();
        $this->assertFalse(ConsignmentNoteResource::canEdit($csn->fresh()));
        Livewire::test(EditConsignmentNote::class, ['record' => $csn->getRouteKey()])->assertForbidden();
    }
}
