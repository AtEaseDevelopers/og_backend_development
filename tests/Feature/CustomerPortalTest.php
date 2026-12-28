<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\CustomerPortalLink;
use App\Domains\Quotation\Models\Quotation;
use App\Mail\SystemNotificationMail;
use App\Models\User;
use App\Support\PortalSelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** First-draft customer portal: register, submit an order, admin sees it. */
class CustomerPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Mail::fake();
    }

    public function test_registration_needs_email_verification_and_admin_approval(): void
    {
        $branch = Branch::query()->where('code', 'KL')->firstOrFail();

        $this->post('/portal/register', [
            'name' => 'Ali PIC', 'email' => 'ali@newco.test', 'password' => 'secret123', 'password_confirmation' => 'secret123',
            'company_name' => 'NewCo Sdn Bhd', 'brn' => '202601000001', 'tin' => 'C123', 'phone' => '0123456789',
            'address' => '1 Jalan Test, KL', 'branch_id' => $branch->id,
        ])->assertRedirect('/portal/login');

        $user = User::query()->where('email', 'ali@newco.test')->firstOrFail();
        $this->assertNull($user->email_verified_at);
        $customer = Customer::query()->where('brn', '202601000001')->firstOrFail();
        $this->assertFalse((bool) $customer->portal_approved);
        $this->assertSame('Ali PIC', $customer->pics()->first()?->name);
        Mail::assertSent(SystemNotificationMail::class, fn ($m) => str_contains($m->body, '/portal/verify-email/'));

        $this->post('/portal/login', ['email' => 'ali@newco.test', 'password' => 'secret123'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->get(URL::temporarySignedRoute('portal.verify-email', now()->addHour(), ['id' => $user->id, 'hash' => sha1($user->email)]))
            ->assertRedirect('/portal/login');
        $this->assertNotNull($user->fresh()->email_verified_at);

        $this->post('/portal/login', ['email' => 'ali@newco.test', 'password' => 'secret123'])->assertSessionHasErrors('email');
        $this->assertGuest();

        $this->post('/portal/register', [
            'name' => 'Siti', 'email' => 'siti@newco.test', 'password' => 'secret123', 'password_confirmation' => 'secret123',
            'company_name' => 'NewCo', 'brn' => ' 202601000001 ', 'phone' => '011', 'address' => 'x', 'branch_id' => $branch->id,
        ]);
        $this->assertSame(1, Customer::query()->where('brn', '202601000001')->count());
        $this->assertSame(2, CustomerPortalLink::query()->where('customer_id', $customer->id)->count());

        CustomerPortalLink::query()->where('user_id', $user->id)->update(['status' => 'approved']);
        $customer->update(['portal_approved' => true]);

        $this->post('/portal/login', ['email' => 'ali@newco.test', 'password' => 'secret123'])->assertRedirect('/portal/select-company');
        $this->get('/portal/select-company')->assertRedirect('/portal');
        $this->assertSame($customer->id, PortalSelection::customerId());
        $this->get('/portal')->assertOk()->assertSee('NewCo Sdn Bhd')->assertSee('+ New order')->assertSee('Documents', false);
    }

    public function test_the_branch_follows_a_salesperson_with_one_branch_else_it_is_set_on_approving(): void
    {
        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $other = Branch::query()->where('id', '!=', $kl->id)->where('is_active', true)->firstOrFail();
        $one = $this->salesperson();
        $many = User::factory()->create(['name' => 'Two Branch Sales', 'email' => 'two@link.test', 'is_active' => true]);
        $many->assignRole('salesperson');
        $many->branches()->sync([$kl->id, $other->id]);

        $register = fn (string $email, string $brn, array $extra) => $this->post('/portal/register', $extra + [
            'name' => 'Ali PIC', 'email' => $email, 'password' => 'secret123', 'password_confirmation' => 'secret123',
            'company_name' => 'Co '.$brn, 'brn' => $brn, 'phone' => '0123456789', 'address' => '1 Jalan Test',
        ])->assertSessionHasNoErrors();

        // one branch: the salesperson's branch; several: blank; the customer's own choice is kept
        $register('a@branch.test', 'BR001', ['salesperson_id' => $one->id]);
        $register('b@branch.test', 'BR002', ['salesperson_id' => $many->id]);
        $register('c@branch.test', 'BR003', ['salesperson_id' => $many->id, 'branch_id' => $other->id]);
        $this->assertSame($kl->id, Customer::query()->where('brn', 'BR001')->value('branch_id'));
        $this->assertNull(Customer::query()->where('brn', 'BR002')->value('branch_id'));
        $this->assertSame($other->id, Customer::query()->where('brn', 'BR003')->value('branch_id'));

        // the register page selects the one branch of the link's salesperson, none for several
        $this->assertSame($kl->id, \App\Http\Controllers\Portal\AuthController::onlyBranchId($one));
        $this->assertNull(\App\Http\Controllers\Portal\AuthController::onlyBranchId($many));

        // staff choose the branch when approving
        $blank = Customer::query()->where('brn', 'BR002')->firstOrFail();
        $link = CustomerPortalLink::query()->where('customer_id', $blank->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $this->actingAs($admin, 'web');
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        \Filament\Facades\Filament::setTenant(\App\Domains\MasterData\Models\Company::query()->where('branch_id', $kl->id)->firstOrFail());
        \Livewire\Livewire::test(\App\Filament\Pages\PortalAccessApprovals::class)
            ->assertCanSeeTableRecords([$link])
            ->callTableAction('approve', $link, ['branch_id' => $kl->id])
            ->assertHasNoTableActionErrors();
        $this->assertSame($kl->id, $blank->fresh()->branch_id);
        $this->assertNotNull($blank->fresh()->company_id);
        $this->assertTrue((bool) $blank->fresh()->portal_approved);
    }

    /** An active salesperson of the KL branch. */
    private function salesperson(): User
    {
        $salesperson = User::factory()->create(['name' => 'Test Salesperson', 'email' => 'sales@link.test', 'is_active' => true]);
        $salesperson->assignRole('salesperson');
        $salesperson->branches()->syncWithoutDetaching([Branch::query()->where('code', 'KL')->firstOrFail()->id]);

        return $salesperson;
    }

    public function test_salesperson_register_link_sets_the_customers_salesperson(): void
    {
        $salesperson = $this->salesperson();
        $branch = $salesperson->branches()->orderBy('branches.id')->first() ?? Branch::query()->where('code', 'KL')->firstOrFail();
        $salesperson->branches()->syncWithoutDetaching([$branch->id]);

        // a visitor who is not logged in lands on the register page, with the salesperson and their branch selected
        $this->get(route('portal.salesperson-link', ['token' => $salesperson->ensureOrderingToken()]))->assertRedirect('/portal/register');
        $this->get('/portal/register')->assertOk()
            ->assertSee('Your O&amp;G salesperson (optional)', false)
            ->assertSee('<option value="'.$salesperson->id.'" data-branch="'.$branch->id.'" selected>', false)
            ->assertSee('<option value="'.$branch->id.'" selected>', false);

        $this->post('/portal/register', [
            'name' => 'Siti PIC', 'email' => 'siti@linkco.test', 'password' => 'secret123', 'password_confirmation' => 'secret123',
            'company_name' => 'LinkCo Sdn Bhd', 'brn' => '202601000777', 'phone' => '0123456780',
            'address' => '7 Jalan Link, KL', 'branch_id' => $branch->id, 'salesperson_id' => $salesperson->id,
        ])->assertRedirect('/portal/login');

        $customer = Customer::query()->where('brn', '202601000777')->firstOrFail();
        $this->assertSame($salesperson->id, (int) $customer->salesperson_id);

        // the salesperson is optional, and someone who is not a salesperson is not taken
        $this->post('/portal/register', [
            'name' => 'Abu PIC', 'email' => 'abu@plainco.test', 'password' => 'secret123', 'password_confirmation' => 'secret123',
            'company_name' => 'PlainCo Sdn Bhd', 'brn' => '202601000778', 'phone' => '0123456781',
            'address' => '8 Jalan Plain, KL', 'branch_id' => $branch->id,
            'salesperson_id' => User::query()->where('email', 'portal@demo.local')->value('id'),
        ])->assertRedirect('/portal/login');
        $this->assertNull(Customer::query()->where('brn', '202601000778')->firstOrFail()->salesperson_id);
    }

    public function test_customers_salesperson_is_the_default_on_their_orders(): void
    {
        $user = User::query()->where('email', 'portal@demo.local')->firstOrFail();
        $customer = Customer::query()->findOrFail($user->approvedCustomerIds()->first());
        $salesperson = $this->salesperson();
        $customer->update(['salesperson_id' => $salesperson->id]);
        // the salesperson belongs to another branch than the one the customer orders from (client, 17 Nov 2026)
        $jb = \App\Domains\MasterData\Models\Branch::query()->where('code', 'JB')->firstOrFail();
        $jbAt = \App\Domains\MasterData\Models\SaLocation::query()->firstOrCreate(['csn_prefix' => 'JB'], ['company_id' => \App\Domains\MasterData\Models\Company::query()->where('branch_id', $jb->id)->value('id'), 'branch_id' => $jb->id, 'code' => 'JB', 'name' => 'JB Branch', 'is_active' => true]);
        $salesperson->forceFill(['sa_location_id' => $jbAt->id])->save();

        $this->actingAs($user, 'portal');
        $this->get('/portal/select-company')->assertRedirect('/portal');
        $this->get('/portal/enquiry/create')->assertOk()->assertSee('<option value="'.$salesperson->id.'" selected>', false);

        \Illuminate\Support\Facades\Event::fake([\App\Events\PortalOrderSubmitted::class]);
        $this->post('/portal/enquiry', [
            'branch_id' => $customer->branch_id,
            'pickup_address' => 'No. 1, Jalan Test',
            'destinations' => [['consignee_name' => 'Contoh', 'address' => 'No. 8, Jalan Contoh', 'drop_off_type' => 'other']],
            'items' => [['kind' => 'other', 'description' => 'A crate', 'quantity' => 1, 'length' => 50, 'width' => 40, 'height' => 40, 'weight' => 20]],
            'declaration' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect('/portal');

        $enquiry = \App\Domains\Quotation\Models\PortalEnquiry::query()->latest('id')->firstOrFail();
        $this->assertSame($salesperson->id, (int) $enquiry->salesperson_id);
        // an order the customer submits takes the salesperson's branch: its prefix and its order number
        $this->assertSame($jbAt->id, (int) $enquiry->sa_location_id);
        $this->assertStringStartsWith('OFJB', (string) $enquiry->order_number);
    }

    public function test_password_reset_by_email_link(): void
    {
        $user = User::query()->where('email', 'portal@demo.local')->firstOrFail();
        $token = null;

        $this->post('/portal/forgot-password', ['email' => $user->email])->assertSessionHas('status');
        Mail::assertSent(SystemNotificationMail::class, function ($m) use (&$token) {
            preg_match('~reset-password/([^?\s]+)~', $m->body, $match);
            $token = $match[1] ?? null;

            return $token !== null;
        });

        $this->post('/portal/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'newpass123', 'password_confirmation' => 'newpass123'])
            ->assertRedirect('/portal/login');
        $this->post('/portal/login', ['email' => $user->email, 'password' => 'newpass123'])->assertRedirect('/portal/select-company');
    }

    public function test_portal_full_menu_pages_are_routed(): void
    {
        $user = User::query()->where('email', 'portal@demo.local')->firstOrFail();
        $customer = Customer::query()->findOrFail($user->approvedCustomerIds()->first());
        $this->actingAs($user, 'portal');
        $this->get('/portal/select-company')->assertRedirect('/portal');

        foreach (['/portal/orders', '/portal/deliveries', '/portal/statement', '/portal/profile', '/portal/documents'] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get('/portal/statement/pdf?month='.now()->format('Y-m'))->assertOk()->assertHeader('content-type', 'application/pdf');

        $other = Quotation::query()->where('customer_id', '!=', $customer->id)->first();
        if ($other) {
            $this->get('/portal/quotations/'.$other->id)->assertNotFound();
        }

        $csn = ConsignmentNote::query()->where('customer_id', $customer->id)->whereHas('deliveryOrders')->first()
            ?? ConsignmentNote::query()->whereHas('deliveryOrders')->first();
        if ($csn) {
            $csn->update(['customer_id' => $customer->id]);
            $this->get('/portal/deliveries/'.$csn->id)->assertOk();
        }

        // the drop-off's consignee is chosen from the customer's own consignee list (user, 2 Dec 2026): the ones tagged
        // to it in Master Data, never another customer's; its address is split into the address, postcode, city, state
        $mine = \App\Domains\MasterData\Models\ConsignorConsignee::query()->create(['company_id' => $customer->company_id, 'name' => 'ZED RECEIVER', 'address' => 'Lot 5, Jalan Contoh, 81750 Masai, Johor', 'phone' => '0700000000', 'is_active' => true]);
        $mine->customers()->sync([$customer->id]);
        \App\Domains\MasterData\Models\ConsignorConsignee::query()->create(['company_id' => $customer->company_id, 'name' => 'NOT MINE RECEIVER', 'address' => 'Somewhere', 'is_active' => true]);
        $this->get('/portal/enquiry/create')->assertOk()
            ->assertSee('class="dest-consignee"', false)
            ->assertSee('ZED RECEIVER · Masai', false)
            ->assertSee('+ New consignee', false)
            ->assertSee('\u0022address\u0022:\u0022Lot 5, Jalan Contoh\u0022,\u0022city\u0022:\u0022Masai\u0022,\u0022postcode\u0022:\u002281750\u0022,\u0022state\u0022:\u0022Johor\u0022', false)
            ->assertDontSee('NOT MINE RECEIVER', false);
        // the Postcode and State kept on the record in Master Data fill the boxes (client, 22 Dec 2026)
        $mine->update(['address' => 'Lot 5, Jalan Contoh', 'postcode' => '43000', 'state' => 'WP Kuala Lumpur']);
        $this->get('/portal/enquiry/create')->assertOk()
            ->assertSee('\u0022address\u0022:\u0022Lot 5, Jalan Contoh\u0022,\u0022city\u0022:\u0022\u0022,\u0022postcode\u0022:\u002243000\u0022,\u0022state\u0022:\u0022Kuala Lumpur\u0022', false);
        $mine->update(['address' => 'Lot 5, Jalan Contoh, 81750 Masai, Johor', 'postcode' => null, 'state' => null]);
        // lists answer by themselves: no Filter button outside <noscript>, and a payment type filter on the orders
        $this->get('/portal/orders?type=cash')->assertOk()->assertSee('name="type"', false)->assertSee('<noscript><button type="submit">Filter</button></noscript>', false);
        // the client's portal design (user, 3 Dec 2026): the menu on the left, the Overview, My Orders with its tabs,
        // Deliveries, and the statement as a tab of Billing & Documents
        $this->get('/portal')->assertOk()
            ->assertSee('class="pt-side"', false)
            ->assertSee('Your overview', false)->assertSee('Needs your attention', false)->assertSee('Payment to complete', false)
            ->assertSee('DO no.', false)
            ->assertSee('Company profile', false)->assertSee('Billing &amp; Documents', false);
        // "Needs attention" split into two tabs (user, 19 Dec 2026), named Pending Reply and Make Payment (user, 28 Dec 2026)
        foreach (['', 'quote', 'payment', 'progress', 'done'] as $tab) {
            $this->get('/portal/orders'.($tab ? '?tab='.$tab : ''))->assertOk()->assertSee('Pending Reply', false)->assertSee('Make Payment', false)->assertDontSee('Needs attention', false)->assertSee('More filters', false);
        }
        // the Company profile is the place to manage the account (user, 3 Dec 2026): a tab each for the company and its
        // billing address, the login and password, the consignors / consignees, the contacts and addresses
        $this->get('/portal/profile?tab=login')->assertOk()->assertSee('Change password', false)->assertSee('Email me a reset link', false);
        $this->get('/portal/profile?tab=contacts')->assertOk()->assertSee('Persons in charge', false)->assertSee('Pickup addresses', false);
        $this->from('/portal/profile?tab=login')->post('/portal/profile/password', ['current_password' => 'not-it', 'password' => 'newpassword1', 'password_confirmation' => 'newpassword1'])
            ->assertRedirect('/portal/profile?tab=login')->assertSessionHasErrors(['current_password' => 'The current password is not correct.']);
        $this->from('/portal/profile?tab=login')->post('/portal/profile/password', ['current_password' => 'x', 'password' => 'short', 'password_confirmation' => 'other'])
            ->assertSessionHasErrors(['password']);
        $this->from('/portal/profile?tab=parties')->post('/portal/profile/parties', ['name' => '', 'address' => ''])->assertSessionHasErrors(['name' => 'Enter the consignor / consignee name.', 'address' => 'Enter its address.']);
        $this->from('/portal/profile?tab=parties')->post('/portal/profile/parties', ['name' => 'NEW PORTAL RECEIVER', 'address' => 'Lot 1, Jalan Baru, 81750 Masai, Johor', 'pic_name' => 'Mr New', 'phone' => '0711111111'])
            ->assertRedirect('/portal/profile?tab=parties')->assertSessionHasNoErrors();
        $added = \App\Domains\MasterData\Models\ConsignorConsignee::query()->where('name', 'NEW PORTAL RECEIVER')->firstOrFail();
        $this->assertTrue($added->customers()->whereKey($customer->id)->exists());
        $this->get('/portal/profile?tab=parties')->assertOk()->assertSee('NEW PORTAL RECEIVER', false)->assertDontSee('NOT MINE RECEIVER', false);
        // it is on the new order form's consignee list at once
        $this->get('/portal/enquiry/create')->assertOk()->assertSee('NEW PORTAL RECEIVER', false);
        // another customer's consignee cannot be changed or removed from here
        $foreign = \App\Domains\MasterData\Models\ConsignorConsignee::query()->where('name', 'NOT MINE RECEIVER')->firstOrFail();
        $this->put('/portal/profile/parties/'.$foreign->id, ['name' => 'X', 'address' => 'Y'])->assertNotFound();
        $this->delete('/portal/profile/parties/'.$foreign->id)->assertNotFound();
        $this->delete('/portal/profile/parties/'.$added->id)->assertSessionHasNoErrors();
        $this->assertNull(\App\Domains\MasterData\Models\ConsignorConsignee::query()->find($added->id));

        // the search looks at the number, the customer's reference and the destination (an error page on 3 Dec 2026:
        // it named a column the orders do not have)
        $this->get('/portal/orders?search=melaka')->assertOk();
        $this->get('/portal/orders?search=QKL&type=cash&from=2026-01-01&to=2026-12-31')->assertOk();
        $this->get('/portal/deliveries?search=melaka&status=delivered')->assertOk();
        $this->get('/portal/deliveries')->assertOk()->assertSee('Track your consignments', false)->assertSee('Receiver / destination', false);
        $this->get('/portal/documents')->assertOk()->assertSee('Invoices / Cash Bills', false)->assertSee(route('portal.statement'), false);
        $this->get('/portal/statement')->assertOk()->assertSee('Account statement', false)->assertSee('Invoices / Cash Bills', false);

        $this->get('/portal/enquiry/create')->assertOk()
            ->assertSee('+ Add another order', false)
            ->assertSee('id="order-template"', false)
            ->assertSee('function addOrder', false)
            ->assertSee('+ Add item', false)
            ->assertDontSee('Customer &amp; ownership', false)
            ->assertDontSee('PIC name', false)
            ->assertSee('1. Billing customer', false)
            ->assertSee('2. Pickup / Drop-off at store', false)
            ->assertSee('3. Delivery / Own collection and items', false)
            ->assertSee('4. Remark', false)
            ->assertSee('Pickup date', false)
            ->assertDontSee('Special handling', false)
            ->assertDontSee('Special requirements', false)
            ->assertDontSee('Required delivery date', false)
            ->assertSee(\App\Domains\Quotation\Models\PortalEnquiry::DECLARATION, false)
            ->assertDontSee('Received through', false)
            ->assertDontSee('Your DO number', false)
            ->assertDontSee('Payment method', false)
            ->assertDontSee('Order type', false)
            ->assertDontSee('Chartered lorry trip', false)
            ->assertSee('+ Add another drop-off address', false)
            ->assertSee('+ Add another pickup address', false);
    }

    public function test_customer_submits_order_and_admin_badge_counts_it(): void
    {
        $user = User::query()->where('email', 'portal@demo.local')->firstOrFail();
        $customer = Customer::query()->findOrFail($user->approvedCustomerIds()->first());
        $this->actingAs($user, 'portal');
        $this->get('/portal/select-company')->assertRedirect('/portal');

        \Illuminate\Support\Facades\Event::fake([\App\Events\PortalOrderSubmitted::class]);

        $this->post('/portal/enquiry', [
            'branch_id' => $customer->branch_id,
            'order_type' => 'cash',
            'service_type' => 'pickup',
            'payment_method' => 'bank_transfer',
            'customer_do_number' => 'DO-T-1',
            'pickup_address' => 'No. 1, Jalan Test',
            'extra_pickups' => [['address' => 'No. 2, Jalan Test']],
            'destinations' => [
                ['consignee_name' => 'Contoh', 'address' => 'No. 8, Jalan Contoh', 'drop_off_type' => 'other'],
                ['consignee_name' => 'Extra', 'address' => 'No. 9, Jalan Extra', 'drop_off_type' => 'other'],
            ],
            'items' => [['kind' => 'measurement', 'sub_category' => 'Carton', 'item_name' => 'Carton', 'quantity' => 2, 'length' => 30, 'width' => 30, 'height' => 30, 'weight' => 5]],
            'contacts' => [['name' => 'Ali', 'phone' => '012']],
            'declaration' => 1,
        ])->assertSessionHasErrors('orders.0.destinations');

        // the declaration, the size and weight of an item, and an item or its description are required
        $this->post('/portal/enquiry', [
            'branch_id' => $customer->branch_id,
            'pickup_address' => 'No. 1, Jalan Test',
            'destinations' => [['consignee_name' => 'Contoh', 'address' => 'No. 8, Jalan Contoh', 'drop_off_type' => 'other']],
            'items' => [['kind' => 'other', 'quantity' => 1]],
        ])->assertSessionHasErrors(['declaration']);

        $this->post('/portal/enquiry', [
            'branch_id' => $customer->branch_id,
            'pickup_address' => 'No. 1, Jalan Test',
            'destinations' => [['consignee_name' => 'Contoh', 'address' => 'No. 8, Jalan Contoh', 'drop_off_type' => 'other']],
            'items' => [['kind' => 'other', 'quantity' => 1]],
            'declaration' => 1,
        ])->assertSessionHasErrors(['orders.0.items.0.item_name', 'orders.0.items.0.length']);

        // the pickup date is today or later (user, 19 Nov 2026)
        $this->post('/portal/enquiry', [
            'branch_id' => $customer->branch_id,
            'pickup_address' => 'No. 1, Jalan Test',
            'pickup_date' => today()->subDay()->toDateString(),
            'destinations' => [['consignee_name' => 'Contoh', 'address' => 'No. 8, Jalan Contoh', 'drop_off_type' => 'other']],
            'items' => [['kind' => 'other', 'quantity' => 1]],
            'declaration' => 1,
        ])->assertSessionHasErrors(['orders.0.pickup_date']);

        $this->post('/portal/enquiry', [
            'branch_id' => $customer->branch_id,
            'order_type' => 'cash',
            'service_type' => 'pickup',
            'payment_method' => 'bank_transfer',
            'pickup_address' => 'No. 1, Jalan Test',
            'pickup_date' => today()->addDays(5)->toDateString(),
            // the customer's DO number of each drop-off (user, 19 Dec 2026)
            'destinations' => [
                ['consignee_name' => 'Contoh', 'address' => 'No. 8, Jalan Contoh', 'drop_off_type' => 'other', 'customer_do_number' => 'DO-A1'],
                ['consignee_name' => 'Extra', 'address' => 'No. 9, Jalan Extra', 'drop_off_type' => 'other', 'customer_do_number' => 'DO-B2'],
            ],
            'items' => [
                ['kind' => 'measurement', 'sub_category' => 'Carton', 'item_name' => 'Carton', 'quantity' => 2, 'length' => 30, 'width' => 30, 'height' => 30, 'weight' => 5, 'destination_index' => 0],
                ['kind' => 'other', 'description' => 'A crate of spare parts', 'quantity' => 1, 'length' => 50, 'width' => 40, 'height' => 40, 'weight' => 20, 'destination_index' => 1],
            ],
            'contacts' => [['name' => 'Ali', 'phone' => '012']],
            'declaration' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect('/portal');

        $enquiry = \App\Domains\Quotation\Models\PortalEnquiry::query()->latest('id')->firstOrFail();
        // the new form (client, 11 Nov 2026): several drop-offs for any goods, an item described only, a pickup date
        // (no delivery date) and the declaration
        $this->assertSame('multi_dropoff', $enquiry->payload['route_mode']);
        $this->assertSame('A crate of spare parts', $enquiry->payload['items'][1]['item_name']);
        $this->assertNull($enquiry->payload['items'][1]['kind']);
        $this->assertSame(today()->addDays(5)->toDateString(), $enquiry->pickupDate()?->toDateString());
        $this->assertNull($enquiry->preferred_delivery_date);
        $this->assertNotNull($enquiry->declarationLine());
        $pairs = app(\App\Domains\Quotation\Actions\CreateOrderFromEnquiry::class)->pairsFromPayload($enquiry);
        $this->assertCount(2, $pairs);
        $this->assertSame(['DO-A1', 'DO-B2'], array_map(fn ($pair) => $pair['customer_do_number'] ?? null, array_values($pairs)));
        \Illuminate\Support\Facades\Event::assertDispatched(\App\Events\PortalOrderSubmitted::class, fn ($e) => $e->enquiry->is($enquiry));
        $this->assertSame($customer->id, $enquiry->customer_id);
        // no customer fields on the form (4 Nov 2026): the logged-in customer's details are filled by the server
        $this->assertSame($customer->company_name, $enquiry->payload['customer_name']);
        $this->assertSame($customer->address, $enquiry->payload['customer_address']);
        $this->assertSame('DO-A1, DO-B2', $enquiry->customer_do_number);
        $this->assertSame('Ali', $enquiry->payload['contacts'][0]['name']);
        $this->get('/portal')->assertOk()
            ->assertSee($enquiry->order_number ?: $enquiry->reference_no)
            ->assertSee(route('portal.enquiry.pdf', $enquiry), false);
        $this->get(route('portal.enquiry.pdf', $enquiry))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        \Filament\Facades\Filament::setTenant(\App\Domains\MasterData\Models\Company::query()->findOrFail($enquiry->company_id));
        $this->assertGreaterThanOrEqual(1, (int) \App\Filament\Pages\Orders::getNavigationBadge());

        $tenant = \Filament\Facades\Filament::getTenant();
        $this->getJson(route('filament.admin.new-portal-orders', ['tenant' => $tenant]))
            ->assertOk()
            ->assertJsonPath('latest_id', $enquiry->id)
            ->assertJsonPath('orders.0.number', $enquiry->order_number ?: $enquiry->reference_no);
        $this->get(\App\Filament\Pages\Orders::getUrl())->assertOk()
            ->assertSee('sweetalert2.all.min.js', false)
            ->assertSee('OgNewOrderAlert', false)
            ->assertSee('setInterval(run, 1000)', false);
        $this->get(\App\Filament\Pages\Dashboard::getUrl())->assertOk()->assertSee('OgNewOrderAlert', false);

        $this->actingAs($user, 'portal');
        $this->get('/portal/select-company')->assertRedirect('/portal');
        $before = \App\Domains\Quotation\Models\PortalEnquiry::query()->count();
        $this->post('/portal/enquiry', [
            'orders' => [
                [
                    'branch_id' => $customer->branch_id,
                    'order_type' => 'cash',
                    'service_type' => 'pickup',
                    'payment_method' => 'bank_transfer',
                    'pickup_address' => 'No. 1, Jalan Test',
                    'destinations' => [['consignee_name' => 'Contoh', 'address' => 'No. 8, Jalan Contoh', 'drop_off_type' => 'other']],
                    'items' => [['kind' => 'measurement', 'sub_category' => 'Carton', 'item_name' => 'Carton', 'quantity' => 2, 'length' => 30, 'width' => 30, 'height' => 30, 'weight' => 5]],
                ],
                [
                    'branch_id' => $customer->branch_id,
                    'order_type' => 'cash',
                    'service_type' => 'pickup',
                    'payment_method' => 'bank_transfer',
                    'pickup_address' => 'No. 2, Jalan Test',
                    'destinations' => [['consignee_name' => 'Contoh', 'address' => 'No. 10, Jalan Contoh', 'drop_off_type' => 'other']],
                    'items' => [['kind' => 'measurement', 'sub_category' => 'Carton', 'item_name' => 'Carton', 'quantity' => 1, 'length' => 30, 'width' => 30, 'height' => 30, 'weight' => 5]],
                ],
            ],
            'declaration' => 1,
        ])->assertSessionHasNoErrors()->assertRedirect('/portal');
        $this->assertSame($before + 2, \App\Domains\Quotation\Models\PortalEnquiry::query()->count());
    }

    public function test_admin_approves_registrations(): void
    {
        $admin = User::query()->where('is_hq', true)->first() ?? User::query()->role('hq_admin')->firstOrFail();
        $customer = Customer::query()->whereNotNull('company_id')->firstOrFail();
        $user = User::factory()->create(['email' => 'pending@x.test']);
        $user->customers()->attach($customer->id, ['status' => 'pending']);
        $link = CustomerPortalLink::query()->where('user_id', $user->id)->firstOrFail();

        $this->actingAs($admin, 'web');
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        \Filament\Facades\Filament::setTenant($customer->company);

        \Livewire\Livewire::test(\App\Filament\Pages\PortalAccessApprovals::class)
            ->assertCanSeeTableRecords([$link])
            ->callTableAction('approve', $link, ['remarks' => 'ok'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('approved', $link->fresh()->status);
        $this->assertTrue((bool) $customer->fresh()->portal_approved);
    }
}
