<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Delivery\Actions\CompleteDelivery;
use App\Domains\Delivery\Actions\CreateBreakBulk;
use App\Domains\Delivery\Actions\FailDelivery;
use App\Domains\Delivery\Models\BreakBulk;
use App\Domains\Delivery\Models\FailedDelivery;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Enums\DeliveryOrderStatus;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Failed Delivery (client, 16 Dec 2026): the driver reports it; nothing is reassigned and no Sub Job Sheet is made by
 * itself. The driver can try again on a later day (deliver it, or fail it again), or raise a Break-Bulk for another
 * lorry.
 */
class FailedDeliveryRetryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_failed_delivery_can_be_tried_again_or_break_bulked(): void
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

        $lorry = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->firstOrFail();
        $onLorry = function () use ($customer, $sales, $admin, $kl, $company, $lorry): DeliveryOrder {
            $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'consignee_address' => 'Somewhere', 'service_type' => 'store',
                'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 50]]];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $admin);
            $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
            ConsignmentNoteResource::runAssignAndSubsheets($csn, ['lorry_id' => $lorry->id], notify: false);

            return $csn->fresh()->deliveryOrder;
        };

        // the driver fails the delivery: nothing is reassigned, no Sub Job Sheet, no Break-Bulk by itself
        $do = $onLorry();
        $driver = $do->driver ?? Driver::query()->firstOrFail();
        $jobs = JobSheet::query()->count();
        $orders = DeliveryOrder::query()->count();
        $failed = app(FailDelivery::class)->execute($do, $driver, ['reason' => 'Premises closed', 'remarks' => 'Gate locked']);
        $this->assertSame(DeliveryOrderStatus::Failed, $do->fresh()->status);
        $this->assertNull($failed->replacement_do_id);
        $this->assertSame([$jobs, $orders, 0], [JobSheet::query()->count(), DeliveryOrder::query()->count(), BreakBulk::query()->count()]);

        // the next day it fails again: the same record, the earlier attempt kept
        $again = app(FailDelivery::class)->execute($do->fresh(), $driver, ['reason' => 'Consignee not available', 'failed_at' => now()->addDay()]);
        $this->assertSame($failed->id, $again->id);
        $this->assertSame(1, FailedDelivery::query()->where('delivery_order_id', $do->id)->count());
        $this->assertSame('Consignee not available', $again->reason);
        $this->assertStringContainsString('Premises closed · Gate locked', (string) $again->remarks);

        // and then it is delivered
        app(CompleteDelivery::class)->execute($do->fresh(), $driver, ['recipient_name' => 'Ali'], $admin);
        $this->assertSame(DeliveryOrderStatus::Delivered, $do->fresh()->status);

        // another failed delivery the driver cannot go on with: a Break-Bulk for another lorry
        $other = $onLorry();
        app(FailDelivery::class)->execute($other, $driver, ['reason' => 'Vehicle breakdown / issue']);
        $breakBulk = app(CreateBreakBulk::class)->execute($other->fresh(), ['reason' => 'Vehicle breakdown', 'location' => 'Rest stop'], $driver, $admin);
        $this->assertSame('active', $breakBulk->status);
        $this->assertSame($other->id, (int) $breakBulk->delivery_order_id);
    }
}
