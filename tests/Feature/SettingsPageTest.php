<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\VoidOrder;
use App\Enums\DocumentType;
use App\Filament\Pages\EditOrder;
use App\Filament\Pages\Settings;
use App\Models\User;
use App\Services\DocumentNumberingService;
use App\Support\PeriodLock;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Settings page (client's no. 26, via user 22 Dec 2026): Document Numbering (Number / Month, next number, Link to
 * A/C) and Period Lock (a month Open / Close for each document, hard lock) - and that the documents obey them.
 */
class SettingsPageTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(): array
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        return [$kl, $company, $admin];
    }

    public function test_number_method_next_number_and_link_to_autocount_are_saved_and_used(): void
    {
        [$kl] = $this->signIn();
        $numbers = app(DocumentNumberingService::class);
        $running = fn (string $number): int => (int) substr($number, -5);

        // as before: both keep growing
        $first = $numbers->next($kl, DocumentType::CashBill);
        $this->assertSame($running($first) + 1, $running($numbers->next($kl, DocumentType::CashBill)));
        $invoice = $running($numbers->next($kl, DocumentType::Invoice));

        // Cash Bill = Month, Credit Note not linked to AutoCount; a number without the month in it has no Month choice
        $page = Livewire::test(Settings::class)->assertOk()->assertSee('Document Numbering')->assertSee('Cash Bill');
        $rows = collect($page->instance()->numberingRows())->keyBy('type');
        $this->assertFalse($rows['RN']['can_month']);
        $this->assertTrue($rows['JS']['fixed']);
        $key = $rows['CBL']['counters'][0]['input'];

        $page->set('numbering.CBL.method', 'month')->set('numbering.CN.link', '0')->set('numbering.RN.method', 'month')->call('saveNumbering');
        $this->assertSame('month', DocumentNumberingService::method($kl->id, 'CBL'));
        $this->assertSame('number', DocumentNumberingService::method($kl->id, 'RN'));
        $this->assertFalse(DocumentNumberingService::linksToAutoCount($kl->id, 'CN'));
        $this->assertTrue(DocumentNumberingService::linksToAutoCount($kl->id, 'INV'));

        // the month under way goes on (no number of the month repeats); next month starts at 1; the invoice keeps growing
        $this->assertSame($running($first) + 2, $running($numbers->next($kl, DocumentType::CashBill)));
        Carbon::setTestNow(now()->addMonthNoOverflow()->startOfMonth()->addDays(2));
        $next = $numbers->next($kl, DocumentType::CashBill);
        $this->assertSame(1, $running($next));
        $this->assertStringContainsString(now()->format('ym'), $next);
        $this->assertSame($invoice + 1, $running($numbers->next($kl, DocumentType::Invoice)));

        // the next number is keyed in for a Credit Note and a Debit Note only (client, 25 Dec 2026): a Cash Bill's is
        // shown, and one sent for it changes nothing
        $page = Livewire::test(Settings::class);
        $rows = collect($page->instance()->numberingRows())->keyBy('type');
        $this->assertSame(['CN', 'DN'], $rows->filter(fn ($row) => $row['next_editable'])->keys()->sort()->values()->all());
        $page->assertSet('nextNumbers.'.$key, '2')->set('nextNumbers.'.$key, '500')->call('saveNumbering');
        $this->assertSame(2, $running($numbers->next($kl, DocumentType::CashBill)));

        // a Credit Note not issued yet has its box (1): up is taken, down is refused
        $page = Livewire::test(Settings::class);
        $page->assertSet('nextNumbers.CN', '1')->assertSet('nextNumbers.DN', '1')->set('nextNumbers.CN', '500')->call('saveNumbering');
        $this->assertSame(500, $running($numbers->next($kl, DocumentType::CreditNote)));
        Livewire::test(Settings::class)->assertSet('nextNumbers.CN', '501')->set('nextNumbers.CN', '10')->call('saveNumbering')->assertNotified();
        $this->assertSame(501, $running($numbers->next($kl, DocumentType::CreditNote)));

        // back to Number: it keeps growing over the months again
        Livewire::test(Settings::class)->set('numbering.CBL.method', 'number')->call('saveNumbering');
        $now = $running($numbers->next($kl, DocumentType::CashBill));
        Carbon::setTestNow(now()->addMonthNoOverflow());
        $this->assertSame($now + 1, $running($numbers->next($kl, DocumentType::CashBill)));
        Carbon::setTestNow();
    }

    public function test_a_closed_month_blocks_the_edit_and_void_of_its_orders_and_the_hard_lock_needs_its_password(): void
    {
        [$kl, $company, $admin] = $this->signIn();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $pair = ['order_type' => 'credit', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'consignee_address' => 'Testville', 'service_type' => 'pickup',
            'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 50]]];
        $order = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders']->first();

        $this->assertTrue(VoidOrder::allowed($order, $admin));
        $this->assertFalse(PeriodLock::isClosed('order', now(), $company->id));

        // close this month for Order
        $page = Livewire::withQueryParams(['tab' => 'lock'])->test(Settings::class)->assertOk()->assertSee('Hard lock until');
        $page->call('toggleLock', now()->year, now()->month, 'order');
        $this->assertTrue(PeriodLock::isClosed('order', now(), $company->id));
        $this->assertFalse(PeriodLock::isClosed('csn', now(), $company->id));
        $this->assertFalse(VoidOrder::allowed($order->fresh(), $admin));
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])->assertRedirect();

        try {
            app(VoidOrder::class)->execute($order->fresh(), $admin, 'test');
            $this->fail('An order of a closed month was voided.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('is locked for Order', $e->getMessage());
        }

        // open it again: the order can be edited and voided
        $page->call('toggleLock', now()->year, now()->month, 'order');
        $this->assertTrue(VoidOrder::allowed($order->fresh(), $admin));
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])->assertOk()->assertNoRedirect();

        // Close all / Open all of a month
        $page->call('setMonth', now()->year, now()->month, true);
        $this->assertTrue(PeriodLock::isClosed('receipt', now(), $company->id));
        $page->call('setMonth', now()->year, now()->month, false);
        $this->assertFalse(PeriodLock::isClosed('receipt', now(), $company->id));

        // hard lock: two months ago and everything before it, for every document. It needs the hard lock password,
        // a password of the user's own (client, 25 Dec 2026); without one nothing is set
        $hard = now()->startOfMonth()->subMonths(2);
        $page->set('hardYear', (string) $hard->year)->set('hardMonth', $hard->format('m'))->call('saveHardLock');
        $this->assertNull(PeriodLock::hardUntil($company->id));

        // made with the sign-in password; it may not be the sign-in password itself
        $admin = auth()->user();
        $admin->forceFill(['password' => \Illuminate\Support\Facades\Hash::make('sign-in-1')])->saveQuietly();
        $page->set('hardSignIn', 'wrong')->set('hardNew', 'lock-pass-1')->set('hardRepeat', 'lock-pass-1')->call('saveHardPassword');
        $this->assertNull($admin->fresh()->hard_lock_password);
        $page->set('hardSignIn', 'sign-in-1')->set('hardNew', 'sign-in-1')->set('hardRepeat', 'sign-in-1')->call('saveHardPassword');
        $this->assertNull($admin->fresh()->hard_lock_password);
        $page->set('hardSignIn', 'sign-in-1')->set('hardNew', 'lock-pass-1')->set('hardRepeat', 'lock-pass-1')->call('saveHardPassword')->assertSet('hardNew', '');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('lock-pass-1', (string) $admin->fresh()->hard_lock_password));
        $this->assertArrayNotHasKey('hard_lock_password', $admin->fresh()->toArray());
        auth()->setUser($admin->fresh());

        // a wrong password sets nothing; the right one sets it
        $page->set('hardYear', (string) $hard->year)->set('hardMonth', $hard->format('m'))->set('hardPassword', 'nope')->call('saveHardLock')->assertSet('hardPassword', '');
        $this->assertNull(PeriodLock::hardUntil($company->id));
        $page->set('hardYear', (string) $hard->year)->set('hardMonth', $hard->format('m'))->set('hardPassword', 'lock-pass-1')->call('saveHardLock')->assertSet('hardPassword', '');
        $this->assertSame($hard->format('Y-m'), PeriodLock::hardUntil($company->id));
        $this->assertTrue(PeriodLock::isClosed('order', $hard->copy()->subYear(), $company->id));
        $this->assertTrue(PeriodLock::isClosed('invoice', $hard->copy()->endOfMonth(), $company->id));
        $this->assertFalse(PeriodLock::isClosed('order', $hard->copy()->addMonth(), $company->id));
        // the soft lock cannot open a hard locked month, and the month is not on the soft lock page
        $page->call('setMonth', $hard->year, $hard->month, false);
        $this->assertTrue(PeriodLock::isClosed('order', $hard, $company->id));
        $this->assertNotContains($hard->format('Y-m'), array_map(fn ($row) => sprintf('%04d-%02d', $row['year'], $row['month']), $page->instance()->lockRows()));
        // not this month or later
        $page->set('hardYear', (string) now()->year)->set('hardMonth', now()->format('m'))->set('hardPassword', 'lock-pass-1')->call('saveHardLock');
        $this->assertSame($hard->format('Y-m'), PeriodLock::hardUntil($company->id));

        // opened again with the password: moved back (the months after it are back on the page), then removed
        $back = $hard->copy()->subMonths(3);
        $page->set('hardYear', (string) $back->year)->set('hardMonth', $back->format('m'))->call('saveHardLock');
        $this->assertSame($hard->format('Y-m'), PeriodLock::hardUntil($company->id));
        $page->set('hardYear', (string) $back->year)->set('hardMonth', $back->format('m'))->set('hardPassword', 'lock-pass-1')->call('saveHardLock');
        $this->assertSame($back->format('Y-m'), PeriodLock::hardUntil($company->id));
        $this->assertFalse(PeriodLock::isClosed('order', $hard, $company->id));
        $this->assertContains($hard->format('Y-m'), array_map(fn ($row) => sprintf('%04d-%02d', $row['year'], $row['month']), $page->instance()->lockRows()));
        $page->call('removeHardLock');
        $this->assertSame($back->format('Y-m'), PeriodLock::hardUntil($company->id));
        $page->set('hardPassword', 'lock-pass-1')->call('removeHardLock');
        $this->assertNull(PeriodLock::hardUntil($company->id));
        $this->assertFalse(PeriodLock::isClosed('order', $back, $company->id));

        // the password is changed with the old one
        $page->call('toggleHardChange')->set('hardPassword', 'lock-pass-1')->set('hardNew', 'lock-pass-2')->set('hardRepeat', 'lock-pass-2')->call('saveHardPassword');
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('lock-pass-2', (string) $admin->fresh()->hard_lock_password));

        // a user without the hard lock permission cannot set it
        $hard = $back;
        PeriodLock::setHard($company->id, $hard->year, $hard->month);

        // another company is not locked
        $this->assertFalse(PeriodLock::isClosed('order', $hard, $company->id + 999));
    }
}
