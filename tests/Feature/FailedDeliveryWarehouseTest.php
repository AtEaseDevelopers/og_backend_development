<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Delivery\Actions\FailDelivery;
use App\Domains\Delivery\Actions\ReassignFailedDelivery;
use App\Domains\Delivery\Actions\ReceiveFailedDeliveryAtWarehouse;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Filament\Resources\FailedDeliveryResource\Pages\ListFailedDeliveries;
use App\Models\User;
use App\Support\CsnViewData;
use App\Support\FailedDeliveryReviewData;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A failed delivery's goods come back to the warehouse and wait for another lorry (client, 6 Dec 2026): the admin
 * scans the CSN ("Receive at warehouse"), the delivery shows "At warehouse · waiting for a lorry" until it is
 * reassigned, and the CSN page keeps the trail: failed by, received by, reassigned to.
 */
class FailedDeliveryWarehouseTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_delivery_is_received_at_the_warehouse_and_waits_for_a_lorry(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $admin->forceFill(['sa_location_id' => $at->id])->save();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 100]]];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        app(ExpressCounterOrder::class)->execute($records, $admin);
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();

        [$lorryA, $lorryB] = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->take(2)->get()->all();
        ConsignmentNoteResource::runAssignAndSubsheets($csn, ['lorry_id' => $lorryA->id], notify: false);
        $do = $csn->fresh()->deliveryOrder;
        $driver = $do->driver ?? Driver::query()->firstOrFail();

        // the driver reports the failure: the lorry and the job that failed are kept on the record
        $failed = app(FailDelivery::class)->execute($do, $driver, ['reason' => 'premises_closed', 'remarks' => 'Gate locked']);
        $this->assertSame($lorryA->id, $failed->lorry_id);
        $this->assertSame('Failed', $failed->statusLabel());
        $this->assertSame($failed->id, ReceiveFailedDeliveryAtWarehouse::openFor($csn)?->id);

        // (a) the admin scans the CSN on the Failed Delivery list: the warehouse, who and when are recorded
        Livewire::test(ListFailedDeliveries::class)
            ->call('scanWarehouseReceipt', 'NO-SUCH-CSN')
            ->assertSet('warehouseScanLog.0.tone', 'danger')
            ->call('scanWarehouseReceipt', $csn->number)
            ->assertSet('warehouseScanLog.0.message', 'Received at KL Branch.')
            // a second scan says so and changes nothing
            ->call('scanWarehouseReceipt', $csn->number)
            ->assertSet('warehouseScanLog.0.tone', 'warning');

        $failed->refresh();
        $this->assertNotNull($failed->received_at);
        $this->assertSame($admin->id, $failed->received_by);
        $this->assertSame('KL Branch', $failed->received_location);

        // (b) no lorry yet: it waits, and stays on the list on a later day too
        $this->assertTrue($failed->isWaitingAtWarehouse());
        $this->assertSame('At warehouse · waiting for a lorry', $failed->statusLabel());
        $later = app(FailedDeliveryReviewData::class)->for(['delivery_date' => now()->addDays(3)->toDateString()]);
        $this->assertSame(1, $later['count']);
        $this->assertTrue($later['rows'][0]['waiting']);

        $view = app(CsnViewData::class)->for($csn->fresh());
        $this->assertContains('At warehouse · waiting for a lorry', array_column($view['summary']['tags'], 'label'));

        // reassigned to another lorry: off the waiting list
        app(ReassignFailedDelivery::class)->execute($failed, 'standard', $lorryB, $admin);
        $failed->refresh();
        $this->assertSame('Reassigned', $failed->statusLabel());
        $this->assertSame($admin->id, $failed->reassigned_by);
        $this->assertSame(0, app(FailedDeliveryReviewData::class)->for(['delivery_date' => now()->addDays(3)->toDateString()])['count']);

        // (c) the trail on the CSN page: failed by the first lorry, received by the admin, reassigned to the second
        $trail = app(CsnViewData::class)->for($csn->fresh())['trail'];
        $this->assertSame(['Delivery failed', 'Received at warehouse', 'Reassigned to a lorry'], array_column($trail, 'event'));
        $this->assertStringContainsString('Lorry '.$lorryA->registration_no, $trail[0]['detail']);
        $this->assertStringContainsString('Premises closed', $trail[0]['detail']);
        $this->assertSame($admin->name, $trail[1]['by']);
        $this->assertStringContainsString('Lorry '.$lorryB->registration_no, $trail[2]['detail']);
        $this->assertSame($admin->name, $trail[2]['by']);

        // already on a lorry again: it cannot be received any more
        $this->expectException(\InvalidArgumentException::class);
        app(ReceiveFailedDeliveryAtWarehouse::class)->execute($failed, $admin);
    }
}
