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
 * the goods rate on the main lorry's share. RM 1,000, code A, 20 FT = 1,000 x 80% x 81% = 648.
 */
class KlTransferCodeCommissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_kl_commission_follows_the_transfer_code_and_the_goods(): void
    {
        $this->seed();
        Permissions::flush();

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

        // code A (80 / -), a 20 FT lorry: 1,000 x 80% x 81% = 648
        $a = $csn('20 FT Lorry', $lorryUom);
        app(CreateSubsheet::class)->forCsn($a, ['transfer_code' => 'ZA', 'task_type' => 'transfer']);
        $split = $main($a);
        $this->assertSame(648.0, $split['amount']);
        $this->assertStringContainsString('× 80% × 81% (20 FT) = RM 648.00', $split['formula']);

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
        $this->assertSame(292.0, $main($j)['amount']);
        // the transfer job is still on the main lorry and driver: the sub share is not paid
        $legSplit = $shares->splitFor($leg->fresh()->deliveryOrder);
        $this->assertSame(0.0, $legSplit['amount']);
        $this->assertSame(292.0, $legSplit['base']);

        // another lorry takes the transfer job: its driver has the sub share, 1,000 x 40% = 400, without the goods rate
        app(TransferJobSheets::class)->assign(JobSheet::query()->findOrFail($leg->job_sheet_id), $lorryB);
        $legSplit = $shares->splitFor($leg->fresh()->deliveryOrder);
        $this->assertSame(400.0, $legSplit['amount']);
        $this->assertSame(292.0, $main($j)['amount']);
        $this->assertSame(692.0, $main($j)['base']);

        // the rows of a commission batch carry the formula
        $row = $shares->execute($j->fresh()->deliveryOrder()->firstOrFail())->last();
        $this->assertSame(292.0, $row['amount']);
        $this->assertStringContainsString('Code ZJ · main lorry · RM 1,000.00 × 40% × 73% (general) = RM 292.00', $row['notes']);

        // code T (50 / 50) with another lorry: 500 each, no goods rate
        $t = $csn();
        $tLeg = app(CreateSubsheet::class)->forCsn($t, ['transfer_code' => 'ZT', 'task_type' => 'transfer']);
        app(TransferJobSheets::class)->assign(JobSheet::query()->findOrFail($tLeg->job_sheet_id), $lorryB);
        $this->assertSame(500.0, $main($t)['amount']);
        $this->assertSame(500.0, $shares->splitFor($tLeg->fresh()->deliveryOrder)['amount']);
    }
}
