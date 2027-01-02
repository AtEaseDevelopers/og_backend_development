<?php

namespace Tests\Feature;

use App\Domains\Billing\Models\Invoice;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Filament\Resources\InvoiceResource\Pages\ListInvoices;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/** Invoices: the Month box beside Month-end Term Billing (client via user, 3 Jan 2027). */
class InvoiceMonthFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_shows_one_month_and_says_which(): void
    {
        $this->seed();
        Carbon::setTestNow('2027-01-03 10:00:00');
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        $branch = Branch::query()->where('code', 'KL')->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $this->actingAs(User::query()->role('super_admin')->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $make = function (string $number, string $type, string $date, ?string $month = null) use ($company, $branch, $customer) { return Invoice::query()->create([
            'number' => $number, 'company_id' => $company->id, 'source_branch_id' => $branch->id, 'customer_id' => $customer->id, 'type' => $type, 'billing_month' => $month ?? substr($date, 0, 7),
            'status' => 'outstanding', 'subtotal' => 10, 'tax_amount' => 0, 'rounding_amount' => 0, 'total_amount' => 10, 'invoice_date' => $date, 'due_date' => $date,
        ]); };
        $janCash = $make('T-CB-JAN', 'cash_bill', '2027-01-02');
        $decCash = $make('T-CB-DEC', 'cash_bill', '2026-12-30');
        // a Term invoice of December, made in January: it is December's
        $decTerm = $make('T-IV-DEC', 'term', '2027-01-02', '2026-12');

        // starts on this month; the tab counts follow
        $page = Livewire::test(ListInvoices::class)
            ->assertSet('month', '2027-01')
            ->assertCanSeeTableRecords([$janCash])->assertCanNotSeeTableRecords([$decCash, $decTerm]);

        $page->set('month', '2026-12')->assertCanSeeTableRecords([$decCash, $decTerm])->assertCanNotSeeTableRecords([$janCash]);
        $page->set('month', 'all')->assertCanSeeTableRecords([$janCash, $decCash, $decTerm]);

        // opened with filters already picked (a "View all" link): all months
        Livewire::withQueryParams(['tableFilters' => ['type' => ['value' => 'term']]])->test(ListInvoices::class)->assertSet('month', 'all');

        $options = ListInvoices::monthOptions();
        $this->assertSame('All months', $options['all']);
        $this->assertSame('Jan 2027', $options['2027-01']);
        $this->assertSame('Dec 2026', $options['2026-12']);
        Carbon::setTestNow();
    }
}
