<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Actions\CreateSubsheet;
use App\Domains\Dispatch\Actions\TransferJobSheets;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\TransferCode;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A transfer job (KL0072J, the job of a subsheet with a transfer code) waits without a lorry; it may be assigned to
 * the main lorry, and its lorry can be changed afterwards (user, 2 and 3 Dec 2026: the automatic "starts on the main
 * job's lorry" of 2 Dec was taken back on 3 Dec).
 */
class TransferJobFollowsMainLorryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_transfer_job_waits_may_take_the_main_lorry_and_can_change(): void
    {
        $this->seed();
        Permissions::flush();
        // the waiting transfer jobs made before 8 Dec 2026 (a subsheet's job is now made when it is put on a lorry):
        // still picked up as before
        config(['og.dispatch.waiting_transfer_jobs' => true]);

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        TransferCode::query()->create(['code' => 'ZJ', 'name' => 'Test J', 'type' => 'transfer', 'is_active' => true]);
        [$lorryA, $lorryB] = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->take(2)->get()->all();

        $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 100]]];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        app(ExpressCounterOrder::class)->execute($records, $admin);
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();

        // the CSN on lorry A: its main job
        ConsignmentNoteResource::runAssignAndSubsheets($csn, ['lorry_id' => $lorryA->id], notify: false);
        $main = $csn->fresh()->deliveryOrder->jobSheet;

        // a subsheet with a transfer code: the transfer job "main number + code" waits without a lorry (the automatic
        // "main job's lorry and driver" of 2 Dec was taken back, user 3 Dec 2026)
        $subsheet = app(CreateSubsheet::class)->forCsn($csn->fresh(), ['transfer_code' => 'ZJ', 'task_type' => 'transfer']);
        $this->assertNull($subsheet->job_sheet_id);
        app(TransferJobSheets::class)->place($subsheet);
        $subsheet = $subsheet->fresh();
        $transfer = JobSheet::query()->findOrFail($subsheet->job_sheet_id);

        $this->assertSame($main->number.'ZJ', $transfer->number);
        $this->assertTrue($transfer->isTransfer());
        $this->assertTrue($transfer->isUnassigned());
        $this->assertNull($subsheet->delivery_order_id);

        // "Assign job" may give it to the main lorry (not refused): the leg is on lorry A, on the transfer job
        $this->assertSame(1, app(TransferJobSheets::class)->assign($transfer, $lorryA));
        $transfer = $transfer->fresh();
        $subsheet = $subsheet->fresh();
        $this->assertSame((int) $lorryA->id, (int) $transfer->lorry_id);
        $this->assertSame((int) $lorryA->id, (int) $subsheet->deliveryOrder->lorry_id);
        $this->assertSame((int) $transfer->id, (int) $subsheet->deliveryOrder->job_sheet_id);

        // "Change lorry": the whole sheet, and the leg on it, go to lorry B; the main job keeps lorry A
        $legs = app(TransferJobSheets::class)->assign($transfer, $lorryB);
        $this->assertSame(1, $legs);
        $this->assertSame((int) $lorryB->id, (int) $transfer->fresh()->lorry_id);
        $this->assertSame((int) $lorryB->id, (int) $subsheet->fresh()->deliveryOrder->lorry_id);
        $this->assertSame((int) $lorryB->id, (int) $subsheet->fresh()->sub_lorry_id);
        $this->assertSame((int) $transfer->id, (int) $subsheet->fresh()->deliveryOrder->job_sheet_id);
        $this->assertSame((int) $lorryA->id, (int) $main->fresh()->lorry_id);

        // and back to the main lorry, which was refused before
        app(TransferJobSheets::class)->assign($transfer->fresh(), $lorryA);
        $this->assertSame((int) $lorryA->id, (int) $subsheet->fresh()->deliveryOrder->lorry_id);
    }
}
