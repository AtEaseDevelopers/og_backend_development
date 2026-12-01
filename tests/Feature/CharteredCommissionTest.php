<?php

namespace Tests\Feature;

use App\Domains\Commission\Actions\ResolveCommissionShares;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\CharteredCommissionRate;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\Uom;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** JB: a chartered 40 FT / 30 FT lorry pays (price - RM 50) x 90% / 89%; the rest keeps the normal rate (client, 28 Nov 2026). */
class CharteredCommissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_chartered_lorry_in_jb_is_paid_by_the_formula(): void
    {
        $this->seed();
        Permissions::flush();

        // the client's own rows
        $forty = new CharteredCommissionRate(['deduction' => 50, 'rate_percent' => 90]);
        $thirty = new CharteredCommissionRate(['deduction' => 50, 'rate_percent' => 89]);
        $this->assertSame([405.0, 1035.0, 2790.0], [$forty->commissionFor(500), $forty->commissionFor(1200), $forty->commissionFor(3150)]);
        $this->assertSame([311.5, 1023.5, 2759.0], [$thirty->commissionFor(400), $thirty->commissionFor(1200), $thirty->commissionFor(3150)]);

        // the migration adds JB's rows where the JB company exists already; a fresh test database is seeded after it
        $jb = Company::query()->where('code', 'JB')->firstOrFail();
        CharteredCommissionRate::query()->firstOrCreate(['company_id' => $jb->id, 'size_value' => 40, 'size_unit' => 'FT'], ['deduction' => 50, 'rate_percent' => 90]);
        CharteredCommissionRate::query()->firstOrCreate(['company_id' => $jb->id, 'size_value' => 30, 'size_unit' => 'FT'], ['deduction' => 50, 'rate_percent' => 89]);

        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $uom = Uom::query()->withoutGlobalScopes()->where('category', Uom::LORRY)->value('code')
            ?? Uom::query()->withoutGlobalScopes()->create(['code' => 'LORRY', 'name' => 'Lorry', 'category' => Uom::LORRY, 'is_active' => true])->code;

        $amount = function (string $companyCode, array $items) use ($admin): array {
            $company = Company::query()->where('code', $companyCode)->firstOrFail();
            $branch = Branch::query()->findOrFail($company->branch_id);
            $at = SaLocation::query()->firstOrCreate(['csn_prefix' => $companyCode], ['company_id' => $company->id, 'branch_id' => $branch->id, 'code' => $companyCode, 'name' => $companyCode.' Branch', 'is_active' => true]);
            $sales = User::factory()->create(['sa_location_id' => $at->id]);
            $sales->assignRole('salesperson');
            $customer = Customer::query()->where('company_id', $company->id)->first()
                ?? Customer::query()->withoutGlobalScopes()->firstOrFail()->replicate()->fill(['company_id' => $company->id, 'code' => 'T-'.$companyCode])->tap(fn ($c) => $c->save());
            $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

            $this->actingAs($admin, 'web');
            Filament::setCurrentPanel(Filament::getPanel('admin'));
            Filament::setTenant($company);

            $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => $items];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $branch, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $admin);
            $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
            $lorry = Lorry::query()->withoutGlobalScopes()->where('is_active', true)->where('company_id', $company->id)->first()
                ?? Lorry::query()->withoutGlobalScopes()->where('is_active', true)->firstOrFail();
            ConsignmentNoteResource::runAssignAndSubsheets($csn, ['lorry_id' => $lorry->id], notify: false);
            // a chartered lorry line carries its lorry unit ("40_FT_LORRY" on the live data)
            $csn->lines()->where('item_name', 'like', '%Lorry%')->update(['uom' => $items[0]['uom']]);
            $split = app(ResolveCommissionShares::class)->splitFor($csn->fresh()->deliveryOrder()->firstOrFail());

            return [(float) $split['base'], $csn->fresh()->amountBeforeTax(), (float) $split['rate']];
        };

        $line = fn (string $name, float $price, string $unit) => ['item_name' => $name, 'uom' => $unit, 'quantity' => 1, 'unit_price' => $price];

        // JB, 40 FT at RM 1,000: (1000 - 50) x 90% = 855; 30 FT at RM 1,000: 845.50
        $this->assertSame(855.0, $amount('JB', [$line('40 FT Lorry', 1000, $uom)])[0]);
        $this->assertSame(845.5, $amount('JB', [$line('30 FT Lorry', 1000, $uom)])[0]);

        // JB, a size without a rate (20 FT) and a product that is not a lorry: the normal rate of the CSN total
        [$base, $total, $rate] = $amount('JB', [$line('20 FT Lorry', 1000, $uom)]);
        $this->assertSame(round($total * $rate / 100, 2), $base);
        [$base, $total, $rate] = $amount('JB', [$line('Box', 1000, 'Carton')]);
        $this->assertSame(round($total * $rate / 100, 2), $base);

        // another company: its 40 FT keeps the normal rate
        [$base, $total, $rate] = $amount('KL', [$line('40 FT Lorry', 1000, $uom)]);
        $this->assertSame(round($total * $rate / 100, 2), $base);

        // the commission is worked from the amount before tax (user, 2 Dec 2026): RM 1,000 + 6% SST = 1,060 on the
        // documents, the commission is the rate of 1,000 - and the lists show 1,000
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
        $csn->forceFill(['subtotal' => 1000, 'tax_rate' => 6, 'tax_amount' => 60, 'total_amount' => 1060])->saveQuietly();
        $split = app(ResolveCommissionShares::class)->splitFor($csn->fresh()->deliveryOrder()->firstOrFail());
        $this->assertSame(1000.0, (float) $split['freight']);
        $this->assertSame(round(1000 * $split['rate'] / 100, 2), (float) $split['base']);
        $this->assertSame(1000.0, $csn->fresh()->amountBeforeTax());
    }
}
