<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Filament\Pages\CreateOrder;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** An order for an earlier day (user, 19 Dec 2026): Order date on Create order, for who holds "orders.backdate". */
class OrderDateOnCreateTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_order_date_is_kept_for_who_may_back_date_only(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $pair = ['order_type' => 'cash', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'consignee_address' => 'Testville', 'service_type' => 'pickup',
            'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 300]]];
        $data = fn (?string $date) => ['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'order_date' => $date, 'pairs' => [$pair]];
        $earlier = now()->subDays(5)->toDateString();

        // who may back-date: the order carries the earlier day
        $order = app(CreateAdminOrder::class)->execute($data($earlier), $admin, $kl, $company)['orders']->first()->fresh();
        $this->assertSame($earlier, $order->created_at->toDateString());
        $this->assertSame($earlier, $order->quoted_at->toDateString());

        // today (the default) changes nothing
        $order = app(CreateAdminOrder::class)->execute($data(now()->toDateString()), $admin, $kl, $company)['orders']->first()->fresh();
        $this->assertSame(now()->toDateString(), $order->created_at->toDateString());

        // a day after today is refused
        try {
            app(CreateAdminOrder::class)->execute($data(now()->addDay()->toDateString()), $admin, $kl, $company);
            $this->fail('An order date after today was taken.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('cannot be after today', $e->getMessage());
        }

        // who may not: the date is not taken, and the page shows no Order date
        $staff = User::query()->where('is_hq', false)->get()->first(fn (User $u) => ! Permissions::allows('orders.backdate', $u) && Permissions::allows('orders.create', $u));
        $this->assertNotNull($staff, 'No seeded user may create orders without the back-date permission.');
        $order = app(CreateAdminOrder::class)->execute($data($earlier), $staff, $kl, $company)['orders']->first()->fresh();
        $this->assertSame(now()->toDateString(), $order->created_at->toDateString());

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);
        Livewire::test(CreateOrder::class)->assertOk()->assertSee('Order date');

        $this->actingAs($staff, 'web');
        Filament::setTenant($staff->companies()->first() ?? $company);
        Livewire::test(CreateOrder::class)->assertOk()->assertDontSee('Order date');
    }

    /** Postcode and State under every address box (user, 19 Dec 2026): joined to the end of the address on save. */
    public function test_postcode_and_state_join_the_address_on_save(): void
    {
        $this->assertSame('Lot 1, Jalan Test, 43000 Selangor', CreateOrder::addressWithPostcodeState("Lot 1, Jalan Test,\n", '43000', 'Selangor'));
        $this->assertSame('Lot 1, 43000 Selangor', CreateOrder::addressWithPostcodeState('Lot 1, 43000 Selangor', '43000', 'Selangor'));
        $this->assertSame('Lot 1', CreateOrder::addressWithPostcodeState('Lot 1', '', ''));
        $this->assertSame('Lot 1, Pulau Pinang', CreateOrder::addressWithPostcodeState('Lot 1', '', 'PENANG'));

        $this->seed();
        Permissions::flush();
        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // nothing else is filled, so the save stops at its checks: the page still shows the street and its boxes
        $page = Livewire::test(CreateOrder::class)
            ->assertOk()
            ->assertSee('Postcode')
            ->set('orders.0.form.customer_address', 'Lot 9, Testville')
            ->set('orders.0.form.customer_postcode', '50000')
            ->set('orders.0.form.customer_state', 'Kuala Lumpur')
            ->set('orders.0.pairs.0.drop_off_location', 'Lot 1, Jalan Test')
            ->set('orders.0.pairs.0.drop_off_postcode', '43000')
            ->set('orders.0.pairs.0.drop_off_state', 'Selangor')
            ->call('save');

        $this->assertSame(['Lot 9, Testville', '50000', 'Kuala Lumpur'], [$page->get('orders.0.form.customer_address'), $page->get('orders.0.form.customer_postcode'), $page->get('orders.0.form.customer_state')]);
        $this->assertSame(['Lot 1, Jalan Test', '43000', 'Selangor'], [$page->get('orders.0.pairs.0.drop_off_location'), $page->get('orders.0.pairs.0.drop_off_postcode'), $page->get('orders.0.pairs.0.drop_off_state')]);
    }
}
