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
 * A CSN may be amended - its details and its amount - for 15 minutes after it is created (client, 6 Dec 2026: to
 * correct a typo); after that it is locked for everyone but a super admin.
 */
class CsnEditWindowTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_csn_is_amended_for_15_minutes_then_by_a_super_admin_only(): void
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

        // just created: the staff may amend it, and the button says how long is left
        $this->actingAs($clerk, 'web');
        Permissions::flush();
        $this->assertTrue(ConsignmentNoteResource::editWindowOpen($csn));
        $this->assertTrue(ConsignmentNoteResource::canEdit($csn));
        $this->assertSame('Edit · 15 min left', ConsignmentNoteResource::editLabel($csn));

        // the typo corrected on the Edit CSN page
        Livewire::test(EditConsignmentNote::class, ['record' => $csn->getRouteKey()])
            ->assertOk()
            ->fillForm(['consignee_name' => 'ACME RECEIVER'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('ACME RECEIVER', $csn->fresh()->consignee_name);

        // 14 minutes old: still open; 16 minutes old: locked for the staff - the page refuses them
        $csn->forceFill(['created_at' => now()->subMinutes(14)])->saveQuietly();
        $this->assertTrue(ConsignmentNoteResource::canEdit($csn->fresh()));
        $this->assertSame('Edit · 1 min left', ConsignmentNoteResource::editLabel($csn->fresh()));

        $csn->forceFill(['created_at' => now()->subMinutes(16)])->saveQuietly();
        $this->assertFalse(ConsignmentNoteResource::editWindowOpen($csn->fresh()));
        $this->assertFalse(ConsignmentNoteResource::canEdit($csn->fresh()));
        Livewire::test(EditConsignmentNote::class, ['record' => $csn->getRouteKey()])->assertForbidden();

        // a super admin still may
        $this->actingAs($admin, 'web');
        Permissions::flush();
        $this->assertTrue(ConsignmentNoteResource::canEdit($csn->fresh()));
        $this->assertSame('Edit', ConsignmentNoteResource::editLabel($csn->fresh()));
        Livewire::test(EditConsignmentNote::class, ['record' => $csn->getRouteKey()])->assertOk();
    }
}
