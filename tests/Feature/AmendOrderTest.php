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
use App\Domains\Quotation\Models\Quotation;
use App\Filament\Pages\CreateOrder;
use App\Filament\Pages\EditOrder;
use App\Filament\Pages\OrderDetail;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Amend a confirmed order (client, 26 Nov 2026): the CSN follows; a Cash order that costs more bills the balance. */
class AmendOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_amended_cash_order_updates_its_csn_and_bills_the_balance(): void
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

        // a Cash order confirmed, paid and its CSN created at the counter
        $p = 'orders.0.pairs.0.';
        Livewire::test(CreateOrder::class)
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
            ->call('saveAndPrint')
            ->assertHasNoErrors();

        $order = Quotation::query()->latest('id')->firstOrFail();
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->firstOrFail();
        $this->assertSame('500.00', (string) $csn->total_amount);
        $this->assertNull(AmendOrder::cashBalance($order));
        $this->assertTrue(AmendOrder::amendable($order));

        // amended within the Cash Bill's 3 days: 2 lorries and another consignee - the CSN follows, and the Cash Bill
        // itself takes the new amount (client, 17 Dec 2026); RM 500 is still to collect on it
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])
            ->set($p.'items.0.quantity', 2)
            ->set($p.'consignee_name', 'ZEBRA HARDWARE (NEW SITE)')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirectContains('balance=1');

        $csn->refresh();
        $this->assertSame('1000.00', (string) $csn->total_amount);
        $this->assertSame('ZEBRA HARDWARE (NEW SITE)', $csn->consignee_name);
        $this->assertSame(1, ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->count());
        $this->assertNull(AmendOrder::cashBalance($order->fresh()));
        $bills = $order->fresh()->invoices()->where('type', 'cash_bill')->orderBy('id')->get();
        $this->assertCount(1, $bills);
        $this->assertSame('1000.00', (string) $bills[0]->total_amount);
        $this->assertSame('partially_paid', $bills[0]->status);
        $due = AmendOrder::balanceToCollect($order->fresh());
        $this->assertSame(500.0, $due['balance']);
        $this->assertSame($bills[0]->id, $due['invoice']->id);

        // the order page asks for the payment at once, against that Cash Bill
        Livewire::withQueryParams(['balance' => '1'])->test(OrderDetail::class, ['type' => 'order', 'id' => $order->id])
            ->assertSee('Balance to collect: RM 500.00')
            ->assertSet('defaultAction', 'collectBalance')
            ->callAction('collectBalance', ['amount' => 500, 'method' => 'cash'])
            ->assertHasNoActionErrors();
        $this->assertSame('paid', $bills[0]->fresh()->status);
        $this->assertNull(AmendOrder::balanceToCollect($order->fresh()));

        // a lower total within the 3 days: no Credit Note, the Cash Bill itself comes down again
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])
            ->set($p.'items.0.quantity', 1)
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(OrderDetail::urlFor('order', $order->id));
        $this->assertSame('500.00', (string) $csn->fresh()->total_amount);
        $this->assertSame(0, \App\Domains\Billing\Models\CreditNote::query()->where('invoice_id', $bills[0]->id)->count());
        $this->assertSame('500.00', (string) $bills[0]->fresh()->total_amount);

        // the Cash Bill older than 3 days and the total up: the bill stays, a Debit Note for the difference
        \App\Domains\Billing\Models\Invoice::query()->whereKey($bills[0]->id)->update(['created_at' => now()->subDays(5)]);
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])->set($p.'items.0.quantity', 2)->call('save')->assertHasNoErrors()->assertRedirectContains('balance=1');
        $bills = $order->fresh()->invoices()->where('type', 'cash_bill')->where('status', '!=', 'cancelled')->orderBy('id')->get();
        $this->assertCount(2, $bills);
        $this->assertSame('500.00', (string) $bills[0]->total_amount);
        $this->assertTrue($bills[1]->isDebitNote());
        $this->assertSame($bills[0]->id, (int) $bills[1]->debit_of_invoice_id);
        $this->assertStringStartsWith('DN', $bills[1]->number);
        $this->assertSame('500.00', (string) $bills[1]->total_amount);
        $this->assertSame('Debit Note', $bills[1]->documentLabel());
        Livewire::test(OrderDetail::class, ['type' => 'order', 'id' => $order->id])
            ->assertSee('Debit Note '.$bills[1]->number)
            ->callAction('collectBalance', ['amount' => 500, 'method' => 'cash'])
            ->assertHasNoActionErrors();

        // the Debit Notes page under Billing (user, 19 Dec 2026): the Debit Note with its Cash Bill and what was paid,
        // never the Cash Bill itself
        Livewire::test(\App\Filament\Resources\DebitNoteResource\Pages\ListDebitNotes::class)
            ->assertCanSeeTableRecords([$bills[1]])
            ->assertCanNotSeeTableRecords([$bills[0]])
            ->assertSee($bills[0]->number)
            ->assertTableColumnStateSet('paid_amount', 500, $bills[1])
            ->assertTableActionExists('pdf');
        // and not on Billing > Invoices, which keeps the Cash Bill (user, 19 Dec 2026)
        Livewire::test(\App\Filament\Resources\InvoiceResource\Pages\ListInvoices::class)
            ->assertCanSeeTableRecords([$bills[0]])
            ->assertCanNotSeeTableRecords([$bills[1]]);
        // its PDF: no copy label, the line across the page
        $pdf = view('documents.invoice', app(\App\Support\InvoiceDocumentData::class)->fromInvoice($bills[1]->fresh()))->render();
        $this->assertStringNotContainsString('CUSTOMER COPY', $pdf);
        $this->assertStringContainsString('refer to Cash Bill '.$bills[0]->number, $pdf);
        $this->assertStringNotContainsString('D/O', $pdf);
        $this->assertSame('paid', $bills[1]->fresh()->status);

        // both bills older than 3 days and the total down: a Credit Note for the difference, made by itself
        \App\Domains\Billing\Models\Invoice::query()->whereIn('id', $bills->pluck('id'))->update(['created_at' => now()->subDays(5)]);
        Livewire::test(EditOrder::class, ['type' => 'order', 'id' => $order->id])
            ->set($p.'items.0.quantity', 1)
            ->call('save')
            ->assertHasNoErrors();

        $note = \App\Domains\Billing\Models\CreditNote::query()->where('invoice_id', $bills[1]->id)->sole();
        $this->assertSame('500.00', (string) $note->total_amount);
        $this->assertStringContainsString('amended', $note->reason);
        // the order page lists it under Linked records
        Livewire::test(OrderDetail::class, ['type' => 'order', 'id' => $order->id])->assertSee($note->number);
        $this->assertSame(0, \App\Domains\Billing\Models\CreditNote::query()->where('invoice_id', $bills[0]->id)->count());
    }
}
