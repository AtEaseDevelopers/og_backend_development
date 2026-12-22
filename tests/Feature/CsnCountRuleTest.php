<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\Uom;
use App\Domains\MasterData\Models\UomRateTier;
use App\Domains\Quotation\Actions\AmendOrder;
use App\Domains\Quotation\Actions\ConvertQuotationToCsns;
use App\Domains\Quotation\Models\Quotation;
use App\Filament\Pages\CreateOrder;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * How many CSNs an order makes (client's table via user, 10 Dec 2026): loose goods = one per consignee; chartered
 * lorry = one per lorry. The order keeps one bill.
 */
class CsnCountRuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_chartered_lorry_is_one_csn_per_lorry_and_loose_goods_one_per_consignee(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['default_order_type' => 'cash', 'is_credit' => false, 'tax_type' => null, 'charges_sst' => false]);
        $to = Location::query()->firstOrCreate(['name' => 'Klang'], ['code' => 'KLANG', 'is_active' => true]);
        $lorry = Uom::query()->create(['branch_id' => $kl->id, 'is_active' => true, 'category' => Uom::LORRY, 'sub_category' => 'Chartered Lorry', 'code' => 'TL10', 'name' => 'Test 10 FT Lorry']);
        UomRateTier::query()->create(['uom_id' => $lorry->id, 'location_id' => $to->id, 'branch_id' => $kl->id, 'min_qty' => 1, 'price' => 500]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $p = 'orders.0.pairs.0.';
        $create = function (int $lorries, bool $threeConsignees) use ($p, $customer, $sales, $to, $lorry): Quotation {
            $page = Livewire::test(CreateOrder::class)
                ->set('orders.0.form.customer_id', (string) $customer->id)
                ->set('orders.0.form.salesperson_id', (string) $sales->id)
                ->set($p.'service_type', 'pickup')
                ->set($p.'consignee_name', 'ZEBRA HARDWARE')
                ->set($p.'drop_off_location', 'Lot 5, Jalan Contoh, 41000 Klang')
                ->set($p.'to_location_id', (string) $to->id)
                ->set($p.'customer_do_number', 'DO-1')
                ->set($p.'items.0.kind', Uom::LORRY)
                ->set($p.'items.0.sub_category', 'Chartered Lorry')
                ->set($p.'items.0.catalog_key', 'uom:'.$lorry->id)
                ->set($p.'items.0.quantity', $lorries);

            if ($threeConsignees) {
                $page->set($p.'multi_dropoff', true)->set($p.'dropoff_stops', [
                    ['name' => 'ACME INDUSTRIES', 'pic_name' => 'MR A', 'pic_phone' => '03-1111 1111', 'location' => 'Lot 6, Jalan Contoh, 41000 Klang', 'do_number' => 'DO-2'],
                    ['name' => 'BETA SUPPLIES', 'pic_name' => '', 'pic_phone' => '', 'location' => 'Lot 7, Jalan Contoh, 41000 Klang', 'do_number' => 'DO-3'],
                ]);
            }

            $page->call('saveAndPrint')->assertHasNoErrors();

            return Quotation::query()->latest('id')->firstOrFail();
        };
        $csns = fn (Quotation $order) => ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->orderBy('id')->get();

        // 2 chartered lorries, 1 consignee: 2 CSNs, one lorry each; one Cash Bill for the order
        $order = $create(2, false);
        $notes = $csns($order);
        $this->assertCount(2, $notes);
        $this->assertSame(['500.00', '500.00'], $notes->map(fn ($csn) => (string) $csn->subtotal)->all());
        $this->assertSame(['ZEBRA HARDWARE', 'ZEBRA HARDWARE'], $notes->pluck('consignee_name')->all());
        $this->assertSame(1.0, (float) $notes[0]->lines()->value('quantity'));
        $this->assertSame(1, $order->invoices()->count());
        $this->assertSame((float) $order->total_amount, (float) $notes->sum('total_amount'));
        // an order with several CSNs is not amended
        $this->assertFalse(AmendOrder::amendable($order->fresh()));

        // 2 chartered lorries, 3 consignees: still 2 CSNs, each with every consignee
        $notes = $csns($create(2, true));
        $this->assertCount(2, $notes);
        $this->assertCount(3, collect($notes[1]->stops)->where('type', 'dropoff'));

        // 1 chartered lorry, 3 consignees: 1 CSN
        $order = $create(1, true);
        $notes = $csns($order);
        $this->assertCount(1, $notes);
        $this->assertSame('500.00', (string) $notes[0]->subtotal);

        // loose goods (no chartered lorry), 3 consignees: one CSN per consignee, the lines shared equally
        $lines = $order->lines->each(fn ($line) => $line->uom = 'CTN');
        $units = (fn () => $this->units($order, $lines))->call(app(ConvertQuotationToCsns::class));
        $this->assertCount(3, $units);
        $this->assertSame(['ZEBRA HARDWARE', 'ACME INDUSTRIES', 'BETA SUPPLIES'], array_map(fn ($unit) => $unit['consignee']['name'], $units));
        $this->assertSame('DO-2', $units[1]['consignee']['do_number']);
        $this->assertSame([166.67, 166.67, 166.66], array_map(fn ($unit) => $unit['lines'][0]['line_total'], $units));
        $this->assertNull($units[0]['stops']);

        // loose goods, 1 consignee: 1 CSN
        $order->stops = null;
        $this->assertCount(1, (fn () => $this->units($order, $lines))->call(app(ConvertQuotationToCsns::class)));

        // a lorry and a transfer code per CSN (client, 16 Dec 2026): 2 chartered lorries = 2 rows under Expected
        // delivery date; the first CSN goes on the first row's lorry, the second is left for later with a code
        $truck = \App\Domains\MasterData\Models\Lorry::query()->create(['company_id' => $company->id, 'branch_id' => $kl->id, 'registration_no' => 'TST 1001', 'status' => 'available', 'is_active' => true]);
        $code = \App\Domains\MasterData\Models\TransferCode::query()->create(['code' => 'ZQ', 'name' => 'Test ZQ', 'type' => 'transfer', 'is_active' => true]);
        $page = Livewire::test(CreateOrder::class)
            ->set('orders.0.form.customer_id', (string) $customer->id)
            ->set('orders.0.form.salesperson_id', (string) $sales->id)
            ->set($p.'service_type', 'pickup')
            ->set($p.'consignee_name', 'ZEBRA HARDWARE')
            ->set($p.'drop_off_location', 'Lot 5, Jalan Contoh, 41000 Klang')
            ->set($p.'to_location_id', (string) $to->id)
            ->set($p.'customer_do_number', 'DO-9')
            ->set($p.'items.0.kind', Uom::LORRY)
            ->set($p.'items.0.sub_category', 'Chartered Lorry')
            ->set($p.'items.0.catalog_key', 'uom:'.$lorry->id)
            ->set($p.'items.0.quantity', 2);
        $this->assertCount(2, $page->instance()->csnRows($page->get('orders.0.pairs.0')));
        $page->assertSee('Lorry and transfer code')
            ->set($p.'csn_assign.0.lorry_id', (string) $truck->id)
            ->set($p.'csn_assign.1.transfer_code', 'ZQ')
            ->call('saveAndPrint')->assertHasNoErrors();
        $order = Quotation::query()->latest('id')->firstOrFail();
        $this->assertSame([['lorry_id' => $truck->id, 'transfer_code_id' => null], ['lorry_id' => null, 'transfer_code_id' => $code->id]], $order->csn_assignments);
        $notes = $csns($order);
        $this->assertCount(2, $notes);
        $this->assertSame($truck->id, $notes[0]->fresh()->deliveryOrder?->lorry_id);
        $this->assertNull($notes[1]->fresh()->deliveryOrder);
        $this->assertNull($notes[0]->fresh()->transfer_code_id);
        $this->assertSame($code->id, $notes[1]->fresh()->transfer_code_id);

        // one chartered lorry: one row; a record of loose goods with one consignee has no such fields (the window asks)
        $this->assertCount(1, $page->instance()->csnRows(['items' => [['kind' => Uom::LORRY, 'item_name' => 'X', 'quantity' => 1]]]));
        $this->assertSame(['CSN 1 · A'], $page->instance()->csnRows(['consignee_name' => 'A', 'items' => [['kind' => 'uom', 'item_name' => 'Carton', 'quantity' => 3]]]));
        $this->assertCount(2, $page->instance()->csnRows(['consignee_name' => 'A', 'multi_dropoff' => true, 'dropoff_stops' => [['name' => 'B', 'location' => 'Somewhere', 'do_number' => '1']], 'items' => [['kind' => 'uom', 'item_name' => 'Carton', 'quantity' => 3]]]));
    }
}
