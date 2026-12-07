<?php

namespace Tests\Feature;

use App\Domains\Commission\Actions\ResolveCommissionShares;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Actions\CreateSubsheet;
use App\Domains\Dispatch\Actions\TransferJobSheets;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\TransferCode;
use App\Domains\MasterData\Models\Uom;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * KL commission by the client's sheet (user, 2 Dec 2026): the transfer code's share of the amount before tax, then
 * the general 73% on the main lorry's share (RM 1,000, code A = 1,000 x 80% x 73% = 584). Without a code: each item
 * by its own goods rate.
 */
class KlTransferCodeCommissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_kl_commission_follows_the_transfer_code_and_the_goods(): void
    {
        $this->seed();
        Permissions::flush();
        // the waiting transfer jobs made before 8 Dec 2026 (a subsheet's job is now made when it is put on a lorry):
        // still picked up as before
        config(['og.dispatch.waiting_transfer_jobs' => true]);

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // the client's codes: main lorry %, sub lorry %, then x the goods rate
        foreach (['ZA' => [80, null, true], 'ZJ' => [40, 40, true], 'ZL' => [80, null, false], 'ZT' => [50, 50, false], 'ZC' => [null, null, true]] as $code => [$main, $sub, $goods]) {
            TransferCode::query()->create(['code' => $code, 'name' => 'Test '.$code, 'type' => 'transfer', 'is_active' => true, 'main_lorry_percent' => $main, 'sub_lorry_percent' => $sub, 'goods_rate_applies' => $goods]);
        }

        // two lorries with a driver each
        [$lorryA, $lorryB] = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->take(2)->get()->all();
        $drivers = Driver::query()->where('is_active', true)->take(2)->get();
        $lorryA->update(['default_driver_id' => $drivers[0]->id]);
        $lorryB->update(['default_driver_id' => $drivers[1]->id]);
        $lorryUom = Uom::query()->withoutGlobalScopes()->where('category', Uom::LORRY)->value('code')
            ?? Uom::query()->withoutGlobalScopes()->create(['code' => 'LORRY', 'name' => 'Lorry', 'category' => Uom::LORRY, 'is_active' => true])->code;

        // a CSN of RM 1,000 + 6% tax on lorry A, with the goods given
        $csn = function (string $item = 'Box', ?string $uom = 'Carton') use ($customer, $sales, $admin, $kl, $company, $lorryA): ConsignmentNote {
            $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => $item, 'uom' => $uom, 'quantity' => 1, 'unit_price' => 1000]]];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $admin);
            $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
            ConsignmentNoteResource::runAssignAndSubsheets($csn, ['lorry_id' => $lorryA->id], notify: false);
            $csn->lines()->update(['uom' => $uom, 'item_name' => $item, 'line_total' => 1000]);
            $csn->forceFill(['subtotal' => 1000, 'tax_rate' => 6, 'tax_amount' => 60, 'total_amount' => 1060])->saveQuietly();

            return $csn->fresh();
        };
        $shares = app(ResolveCommissionShares::class);
        $main = fn (ConsignmentNote $csn) => $shares->splitFor($csn->fresh()->deliveryOrder()->firstOrFail());

        // no transfer code: the goods rate only - general goods 73%, of the amount before tax
        $this->assertSame(730.0, $main($csn())['amount']);
        // ... a 40 FT lorry 87.2%, a 10 FT lorry 73%
        $this->assertSame(872.0, $main($csn('40 FT Lorry', $lorryUom))['amount']);
        $this->assertSame(730.0, $main($csn('10 FT Lorry', $lorryUom))['amount']);

        // code A (80 / -): with a transfer code the items are not looked at - even a 20 FT lorry is the general 73%
        // (user, 3 Dec 2026): 1,000 x 80% x 73% = 584
        $a = $csn('20 FT Lorry', $lorryUom);
        app(CreateSubsheet::class)->forCsn($a, ['transfer_code' => 'ZA', 'task_type' => 'transfer']);
        $split = $main($a);
        $this->assertSame(584.0, $split['amount']);
        $this->assertStringContainsString('× 80% × 73% (general) = RM 584.00', $split['formula']);

        // no code, two kinds of goods: each item by its own rate - RM 400 general + RM 600 a 20 FT lorry = 292 + 486
        $mixed = $csn();
        $second = $mixed->lines()->first()->replicate();
        $second->fill(['item_name' => '20 FT Lorry', 'uom' => $lorryUom, 'line_total' => 600, 'unit_price' => 600])->save();
        $mixed->lines()->where('id', '!=', $second->id)->update(['line_total' => 400, 'unit_price' => 400]);
        $this->assertSame(778.0, $main($mixed)['amount']);

        // code L (80 / -, no goods rate): 800; code T (50 / 50, no goods rate): 500
        $l = $csn();
        app(CreateSubsheet::class)->forCsn($l, ['transfer_code' => 'ZL', 'task_type' => 'transfer']);
        $this->assertSame(800.0, $main($l)['amount']);

        // a code without percentages (not confirmed by the client yet) is paid like no code
        $c = $csn();
        app(CreateSubsheet::class)->forCsn($c, ['transfer_code' => 'ZC', 'task_type' => 'transfer']);
        $this->assertSame(730.0, $main($c)['amount']);

        // code J (40 / 40), general goods: the main lorry 1,000 x 40% x 73% = 292
        $j = $csn();
        $leg = app(CreateSubsheet::class)->forCsn($j, ['transfer_code' => 'ZJ', 'task_type' => 'transfer']);
        app(TransferJobSheets::class)->place($leg);
        $leg = $leg->fresh();
        $this->assertSame(292.0, $main($j)['amount']);
        // the subsheet given to the main lorry and its driver: the sub share is not paid (one part only)
        app(TransferJobSheets::class)->assign(JobSheet::query()->findOrFail($leg->job_sheet_id), $lorryA);
        $legSplit = $shares->splitFor($leg->fresh()->deliveryOrder);
        $this->assertSame(0.0, $legSplit['amount']);
        $this->assertSame(292.0, $legSplit['base']);

        // another lorry takes the transfer job: its driver has the sub share, 1,000 x 40% = 400, without the goods rate
        app(TransferJobSheets::class)->assign(JobSheet::query()->findOrFail($leg->job_sheet_id), $lorryB);
        $legSplit = $shares->splitFor($leg->fresh()->deliveryOrder);
        $this->assertSame(400.0, $legSplit['amount']);
        $this->assertSame(292.0, $main($j)['amount']);
        $this->assertSame(692.0, $main($j)['base']);

        // a Pickup of RM 50 on that CSN (client, 3 Dec 2026 - answer C): its driver has the RM 50, taken out of the
        // others' commission in proportion - 692 less 50 = 642: main 270.90, sub 371.10
        $thirdDriver = Driver::query()->where('is_active', true)->whereNotIn('id', [$drivers[0]->id, $drivers[1]->id])->firstOrFail();
        $lorryC = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->whereNotIn('id', [$lorryA->id, $lorryB->id])->firstOrFail();
        $lorryC->update(['default_driver_id' => $thirdDriver->id]);
        $pickup = app(CreateSubsheet::class)->forCsn($j->fresh(), ['task_type' => 'incoming_psi', 'psi_amount' => 50]);
        $pickup = app(CreateSubsheet::class)->assignToLorry($pickup, $lorryC, ['psi_amount' => 50]);
        $this->assertSame(50.0, $shares->splitFor($pickup->deliveryOrder)['amount']);
        $this->assertSame(270.9, $main($j)['amount']);
        $this->assertSame(371.1, $shares->splitFor($leg->fresh()->deliveryOrder)['amount']);
        $this->assertSame(692.0, $main($j)['base']);
        $this->assertStringContainsString('less pickup RM 50.00', $main($j)['formula']);
        // the pickup is listed on its job's page; without a commission amount it is not (client, 8 Dec 2026), nor printed
        $listed = fn () => collect(app(\App\Support\JobSheetViewData::class)->for($pickup->fresh()->deliveryOrder->jobSheet->fresh())['grouped_tasks'])->pluck('code')->all();
        $this->assertContains($pickup->number, $listed());
        $this->assertFalse($pickup->fresh()->isPickupWithoutCommission());
        $pickup->update(['psi_amount' => 0]);
        $this->assertNotContains($pickup->number, $listed());
        $this->assertSame(200, \App\Http\Controllers\Admin\JobSheetPdfController::build($pickup->fresh()->deliveryOrder->jobSheet)->stream()->getStatusCode());
        $pickup->update(['psi_amount' => 50]);
        // without the pickup the figures are back
        $pickup->deliveryOrder->update(['status' => \App\Enums\DeliveryOrderStatus::Cancelled]);

        // the rows of a commission batch carry the formula
        $row = $shares->execute($j->fresh()->deliveryOrder()->firstOrFail())->last();
        $this->assertSame(292.0, $row['amount']);
        $this->assertStringContainsString('Code ZJ · main lorry · RM 1,000.00 × 40% × 73% (general) = RM 292.00', $row['notes']);

        // code T (50 / 50) with another lorry: 500 each, no goods rate
        $t = $csn();
        $tLeg = app(CreateSubsheet::class)->forCsn($t, ['transfer_code' => 'ZT', 'task_type' => 'transfer']);
        app(TransferJobSheets::class)->place($tLeg);
        $tLeg = $tLeg->fresh();
        app(TransferJobSheets::class)->assign(JobSheet::query()->findOrFail($tLeg->job_sheet_id), $lorryB);
        $this->assertSame(500.0, $main($t)['amount']);
        $this->assertSame(500.0, $shares->splitFor($tLeg->fresh()->deliveryOrder)['amount']);

        // Assign to lorry with a transfer code (user, 3 Dec 2026): the code is kept on the CSN and the CSN itself goes on
        // the lorry - no subsheet is made
        $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 1000]]];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        app(ExpressCounterOrder::class)->execute($records, $admin);
        $own = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
        [$toAssign, $made] = ConsignmentNoteResource::withTransferCode(collect([$own]), 'ZJ');
        $this->assertCount(1, $toAssign);
        $this->assertCount(0, $made);
        ConsignmentNoteResource::runAssignAndSubsheets($toAssign->first(), ['lorry_id' => $lorryA->id], notify: false);
        $own = $own->fresh();
        $this->assertSame('ZJ', $own->transferCode->code);
        $this->assertSame(0, $own->subsheets()->count());
        $this->assertSame((int) $lorryA->id, (int) $own->deliveryOrder->lorry_id);

        // the job is the lorry's own number with the code behind (user, 3 Dec 2026): KL0001J - on lorry A, its driver
        $plain = JobSheet::query()->where('lorry_id', $lorryA->id)->where('kind', 'main')->latest('id')->firstOrFail();
        $jJob = $own->deliveryOrder->jobSheet;
        // ("-2" here only because a subsheet's ZJ job of this lorry's plain job has the number already)
        $this->assertStringStartsWith($plain->number.'ZJ', $jJob->number);
        $this->assertTrue($jJob->isTransfer());
        $this->assertSame((int) $plain->id, (int) $jJob->parent_job_sheet_id);
        $this->assertSame((int) $lorryA->id, (int) $jJob->lorry_id);
        $this->assertSame((int) $plain->driver_id, (int) $jJob->driver_id);

        // another CSN, the same lorry and code: the same job; another code: its own job; no code: the lorry's plain job
        $new = function (?string $code) use ($customer, $sales, $admin, $kl, $company, $lorryA, $pair): ConsignmentNote {
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $admin);
            $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
            [$toAssign] = ConsignmentNoteResource::withTransferCode(collect([$csn]), $code);
            ConsignmentNoteResource::runAssignAndSubsheets($toAssign->first(), ['lorry_id' => $lorryA->id], notify: false);

            return $csn->fresh();
        };
        $this->assertSame($jJob->id, $new('ZJ')->deliveryOrder->job_sheet_id);
        $aJob = $new('ZA')->deliveryOrder->jobSheet;
        $this->assertStringStartsWith($plain->number.'ZA', $aJob->number);
        $this->assertNotSame($jJob->id, $aJob->id);
        $this->assertSame((int) $lorryA->id, (int) $aJob->lorry_id);
        $this->assertSame($plain->id, $new(null)->deliveryOrder->job_sheet_id);

        // its commission follows the CSN's own code: 1,000 x 40% x 73% = 292 for the main lorry; a subsheet made
        // later at the other store, on another lorry, has the sub share 400
        $own->lines()->update(['line_total' => 1000]);
        $own->forceFill(['subtotal' => 1000, 'tax_amount' => 0, 'total_amount' => 1000])->saveQuietly();
        $this->assertSame(292.0, $main($own)['amount']);
        $later = app(CreateSubsheet::class)->forCsn($own->fresh(), ['task_type' => 'transfer']);
        app(CreateSubsheet::class)->assignToLorry($later, $lorryB);
        $this->assertSame(400.0, $shares->splitFor($later->fresh()->deliveryOrder)['amount']);
        $this->assertSame(292.0, $main($own)['amount']);
    }
}
