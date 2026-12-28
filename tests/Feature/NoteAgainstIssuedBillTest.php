<?php

namespace Tests\Feature;

use App\Domains\Billing\Actions\AdjustIssuedBill;
use App\Domains\Billing\Models\CreditNote;
use App\Domains\Billing\Models\Invoice;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Filament\Resources\CreditNoteResource\Pages\ListCreditNotes;
use App\Filament\Resources\DebitNoteResource\Pages\ListDebitNotes;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A Credit Note or a Debit Note keyed in against a Cash Bill / COD Invoice older than 3 days (client, 28 Dec 2026: a
 * COD order delivered and paid, the price argued down or found undercharged many days later).
 */
class NoteAgainstIssuedBillTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_credit_note_and_a_debit_note_against_an_old_cod_invoice(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $bill = function (string $number, int $daysAgo) use ($company, $kl, $customer): Invoice {
            $bill = Invoice::query()->create([
                'number' => $number, 'company_id' => $company->id, 'source_branch_id' => $kl->id, 'customer_id' => $customer->id,
                'type' => 'cod', 'billing_month' => now()->format('Y-m'), 'status' => 'paid',
                'subtotal' => 300, 'tax_amount' => 0, 'rounding_amount' => 0, 'total_amount' => 300,
                'invoice_date' => now()->subDays($daysAgo)->toDateString(), 'due_date' => now()->subDays($daysAgo)->toDateString(),
            ]);
            $bill->forceFill(['created_at' => now()->subDays($daysAgo)])->saveQuietly();

            return $bill->fresh();
        };
        $old = $bill('TEST-COD-OLD', 10);
        $new = $bill('TEST-COD-NEW', 1);

        // only a bill older than 3 days is offered
        $options = AdjustIssuedBill::options('TEST-COD');
        $this->assertArrayHasKey($old->id, $options);
        $this->assertArrayNotHasKey($new->id, $options);

        // Credit Note RM 20 from the Credit Notes page
        Livewire::test(ListCreditNotes::class)
            ->callAction('newCreditNote', ['invoice_id' => $old->id, 'amount' => 20, 'reason' => 'Price agreed lower'])
            ->assertHasNoActionErrors();
        $credit = CreditNote::query()->where('invoice_id', $old->id)->firstOrFail();
        $this->assertSame(20.0, (float) $credit->total_amount);
        $this->assertSame('Price agreed lower', $credit->reason);

        // no more than what is left of the bill
        Livewire::test(ListCreditNotes::class)
            ->callAction('newCreditNote', ['invoice_id' => $old->id, 'amount' => 500, 'reason' => 'Too much'])
            ->assertHasActionErrors(['amount']);
        $this->assertSame(1, CreditNote::query()->where('invoice_id', $old->id)->count());

        // Debit Note RM 30 from the Debit Notes page: a bill of its own that refers to the COD Invoice, to collect
        Livewire::test(ListDebitNotes::class)
            ->callAction('newDebitNote', ['invoice_id' => $old->id, 'amount' => 30, 'reason' => 'Undercharged'])
            ->assertHasNoActionErrors();
        $debit = Invoice::query()->where('debit_of_invoice_id', $old->id)->firstOrFail();
        $this->assertTrue($debit->isDebitNote());
        $this->assertSame('cod', $debit->type);
        $this->assertSame(30.0, (float) $debit->total_amount);
        $this->assertSame('outstanding', $debit->status);

        // ... and its payment is recorded on the Debit Notes page
        Livewire::test(ListDebitNotes::class)
            ->callTableAction('recordPayment', $debit, ['amount' => 30, 'method' => 'cash'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('paid', $debit->fresh()->status);

        // a bill of yesterday is refused
        $this->expectException(\InvalidArgumentException::class);
        app(AdjustIssuedBill::class)->credit($new, 10, 'Too early', $admin);
    }
}
