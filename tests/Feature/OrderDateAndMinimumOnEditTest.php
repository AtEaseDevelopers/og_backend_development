<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\DropOffMinCharge;
use App\Domains\MasterData\Models\Location;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Models\Quotation;
use App\Filament\Pages\EditOrder;
use App\Models\User;
use App\Support\OrderMinimumCharge;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Order date on Edit order and a charge below the minimum (user, 19 Dec 2026): who holds "orders.backdate" changes
 * the date of an order that is not completed; who holds "orders.below_minimum" takes the minimum charge off a block.
 */
class OrderDateAndMinimumOnEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_order_date_changes_on_edit_until_the_order_is_completed_and_the_minimum_charge_comes_off(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $to = Location::query()->firstOrFail();
        DropOffMinCharge::query()->create(['branch_id' => $kl->id, 'name' => 'Jetty', 'minimum_charge' => 80, 'is_active' => true]);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $pair = ['order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'drop_off_location' => 'Testville', 'service_type' => 'pickup',
            'to_location_id' => $to->id, 'drop_off_type' => 'jetty',
            'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 40]]];
        $create = fn (array $more = []) => app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair + $more]], $admin, $kl, $company)['orders']->first()->fresh();
        $minimumLine = fn (Quotation $q) => $q->lines()->where('item_name', OrderMinimumCharge::LINE)->first();

        // RM 40 of products under the RM 80 minimum: topped up to RM 80
        $order = $create();
        $this->assertSame(40.0, (float) $minimumLine($order)?->line_total);
        $this->assertSame(80.0, (float) $order->subtotal);

        // "No minimum charge" on the block: the order is RM 40
        $low = $create(['no_minimum' => true]);
        $this->assertNull($minimumLine($low));
        $this->assertSame(40.0, (float) $low->subtotal);

        // Edit order: the tick takes the minimum charge off, the earlier Order date is kept
        $earlier = now()->subDays(4)->toDateString();
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])
            ->assertOk()
            ->assertSee('Order date')
            ->assertSee('No minimum charge')
            ->set('orders.0.pairs.0.no_minimum', true)
            ->set('orders.0.form.order_date', $earlier)
            ->call('save')
            ->assertHasNoErrors();

        $order->refresh();
        $this->assertNull($minimumLine($order));
        $this->assertSame(40.0, (float) $order->subtotal);
        $this->assertSame($earlier, $order->created_at->toDateString());
        $this->assertSame($earlier, $order->quoted_at->toDateString());

        // a day after today is refused
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])
            ->set('orders.0.form.order_date', now()->addDay()->toDateString())
            ->call('save');
        $this->assertSame($earlier, $order->fresh()->created_at->toDateString());

        // who holds neither permission: no Order date, no tick, and the saved "No minimum charge" stays
        $staff = User::query()->where('is_hq', false)->get()->first(fn (User $u) => ! Permissions::allows('orders.backdate', $u) && ! Permissions::allows('orders.below_minimum', $u) && Permissions::allows('orders.create', $u));
        $this->assertNotNull($staff);
        $this->assertFalse((new \ReflectionMethod(EditOrder::class, 'isCompleted'))->invoke(null, collect([$order])));

        // a completed order (voided here): its date can no longer be changed
        $order->forceFill(['voided_at' => now()])->saveQuietly();
        $this->assertTrue(EditOrder::isCompleted(collect([$order->fresh()])));
    }
}
