<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Actions\CreateSubsheet;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\TransferCode;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Filament\Resources\FleetVehicleResource;
use App\Models\User;
use App\Support\Permissions;
use App\Support\TransferCodeAccess;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Transfer codes per company; a user given code A sees code A's CSNs and lorries only (user, 26 Nov 2026). */
class TransferCodeAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_code_staff_sees_their_codes_documents_and_lorries(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $other = Company::query()->where('id', '!=', $company->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // each company its own codes: the same letter in two companies, each listing only its own
        $codeA = TransferCode::query()->create(['code' => 'ZA', 'name' => 'Test A', 'type' => 'transfer', 'is_active' => true]);
        $codeB = TransferCode::query()->create(['code' => 'ZB', 'name' => 'Test B', 'type' => 'transfer', 'is_active' => true]);
        $this->assertSame($company->id, $codeA->company_id);
        TransferCode::query()->withoutGlobalScopes()->create(['company_id' => $other->id, 'code' => 'ZA', 'name' => 'Other A', 'type' => 'transfer', 'is_active' => true]);
        $this->assertSame(1, TransferCode::query()->where('code', 'ZA')->count());

        // one code a lorry
        [$lorryA, $lorryB] = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->take(2)->get()->all();
        $lorryA->update(['transfer_code_id' => $codeA->id]);
        $lorryB->update(['transfer_code_id' => $codeB->id]);

        // three CSNs: one with a code A subsheet, one with code B, one with no code
        $csn = function () use ($customer, $sales, $admin, $kl, $company) {
            $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 10]]];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $admin);

            return ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
        };
        [$withA, $withB, $none] = [$csn(), $csn(), $csn()];
        app(CreateSubsheet::class)->forCsn($withA, ['transfer_code' => 'ZA', 'task_type' => 'transfer']);
        app(CreateSubsheet::class)->forCsn($withB, ['transfer_code' => 'ZB', 'task_type' => 'transfer']);

        // the admin (no code) sees everything
        $this->assertNull(TransferCodeAccess::codes());
        $this->assertEqualsCanonicalizing([$withA->id, $withB->id, $none->id], ConsignmentNoteResource::getEloquentQuery()->whereIn('id', [$withA->id, $withB->id, $none->id])->pluck('id')->all());

        // a staff of code A: only code A's CSN; only code A's lorry
        $staff = User::factory()->create(['is_active' => true]);
        $staff->assignRole('counter');
        $staff->companies()->sync([$company->id]);
        $codeA->staff()->attach($staff->id);
        $this->actingAs($staff, 'web');
        TransferCodeAccess::flush();

        $this->assertSame(['ZA'], TransferCodeAccess::codes());
        $this->assertEqualsCanonicalizing([$withA->id], ConsignmentNoteResource::getEloquentQuery()->whereIn('id', [$withA->id, $withB->id, $none->id])->pluck('id')->all());
        $this->assertSame([$lorryA->id], FleetVehicleResource::getEloquentQuery()->pluck('id')->all());
        $this->assertSame([$lorryA->id], array_keys(ConsignmentNoteResource::lorryOptions()));
    }
}
