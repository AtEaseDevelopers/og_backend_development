<?php

namespace Tests\Feature;

use App\Domains\Billing\Actions\CreateGoodsReturnSlip;
use App\Domains\Billing\Actions\IssueCreditNote;
use App\Domains\Billing\Models\CreditNote;
use App\Domains\Billing\Models\GoodsReturnSlip;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\RefundNote;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Integration\Models\EinvoiceSubmission;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\EvaluateCreditEligibility;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Filament\Resources\ConsignmentNoteResource\Pages\ViewConsignmentNote;
use App\Models\User;
use App\Support\CsnViewData;
use App\Support\Permissions;
use App\Support\StatementData;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Goods returned to the customer (client, 6 Dec 2026). Scenario 1: a Goods Return Slip from the CSN page, the invoice
 * unchanged. Scenario 2: a Credit Note from the slip against the CSN's invoice - the balance and the statement go
 * down, a credit note e-invoice when the invoice had one, money paid back as a refund note.
 */
class GoodsReturnCreditNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_goods_return_slip_then_a_credit_note_against_the_invoice(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        // charged SST (6%): the Credit Note carries the tax of what it credits
        $customer->forceFill(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term', 'tax_type' => 'SV-6', 'charges_sst' => true])->save();

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // 10 cartons at RM 10: a CSN of RM 100 + RM 6 SST, on an invoice of RM 106 that went to LHDN
        $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'ACME INDUSTRIES', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'line_type' => 'uom', 'quantity' => 10, 'unit_price' => 10]]];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        app(ExpressCounterOrder::class)->execute($records, $admin);
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
        $line = $csn->lines()->firstOrFail();
        $this->assertSame([100.0, 106.0], [$csn->amountBeforeTax(), (float) $csn->total_amount]);

        $invoice = Invoice::query()->create([
            'number' => 'IV261200099', 'company_id' => $company->id, 'source_branch_id' => $kl->id, 'customer_id' => $customer->id,
            'consignment_note_id' => $csn->id, 'type' => 'term', 'status' => 'outstanding', 'subtotal' => 100, 'tax_amount' => 6,
            'total_amount' => 106, 'invoice_date' => now()->toDateString(), 'due_date' => now()->addDays(30)->toDateString(),
        ]);
        EinvoiceSubmission::query()->create(['invoice_id' => $invoice->id, 'status' => 'valid', 'uuid' => 'UUID-ORIGINAL', 'buyer_info' => ['name' => 'ACME INDUSTRIES', 'tin' => 'C1234567890']]);
        $owedBefore = EvaluateCreditEligibility::outstanding($customer);

        // scenario 1: 2 of the 10 cartons go back - a slip, the invoice unchanged
        Livewire::test(ViewConsignmentNote::class, ['record' => $csn->getRouteKey()])
            ->assertOk()
            ->callAction('goodsReturnSlip', data: ['items' => [$line->id => 2], 'return_date' => now()->toDateString(), 'reason' => 'damaged', 'collected_by' => 'ACME STAFF'])
            ->assertHasNoActionErrors();

        $slip = GoodsReturnSlip::query()->where('consignment_note_id', $csn->id)->firstOrFail();
        $this->assertMatchesRegularExpression('/^GRKL\d{4}00001$/', $slip->number);
        $this->assertStringStartsWith('2 ', $slip->itemsSummary());
        $this->assertStringEndsWith('Box', $slip->itemsSummary());
        $this->assertFalse($slip->is_full);
        $this->assertSame(20.0, $slip->itemsAmount());
        $this->assertSame('Part returned to customer', CreateGoodsReturnSlip::statusOf($csn));
        $this->assertSame(8.0, CreateGoodsReturnSlip::remaining($csn)[$line->id]['left']);
        $this->assertSame('outstanding', $invoice->fresh()->status);
        $this->assertSame(0, CreditNote::query()->count());

        // more than what is left cannot be returned
        try {
            app(CreateGoodsReturnSlip::class)->execute($csn, ['items' => [$line->id => 9], 'reason' => 'damaged'], $admin);
            $this->fail('9 of the 8 cartons left were returned.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('only 8', $e->getMessage());
        }

        // the slip prints on the invoice's layout: its number, title, items and reason, no amounts (user, 10 Dec 2026)
        $document = \App\Http\Controllers\Admin\GoodsReturnPdfController::slipDocument($slip->fresh(['consignmentNote', 'customer', 'company', 'sourceBranch', 'creator']));
        $html = view('pdf.invoice', ['document' => $document, 'meta' => $document['meta']])->render();
        $this->assertStringContainsString('GOODS RETURN SLIP', $html);
        $this->assertStringContainsString($slip->number, $html);
        $this->assertStringContainsString($csn->number, $html);
        $this->assertStringContainsString('Qty returned', $html);
        $this->assertStringContainsString('chop &amp; signature', $html);
        $this->assertStringNotContainsString('Sub Total', $html);
        $this->assertStringNotContainsString('Terms &amp; Conditions', $html);

        // the CSN page has no Issue Credit Note button any more (user, 10 Dec 2026): the return is the slip only
        Livewire::test(ViewConsignmentNote::class, ['record' => $csn->getRouteKey()])->assertActionDoesNotExist('issueCreditNote');

        // a Credit Note of before (kept for the ones issued): RM 20 worked out from the items (+ RM 1.20 SST), RM 5 paid back
        $this->assertSame(20.0, IssueCreditNote::suggest($slip)['subtotal']);
        app(IssueCreditNote::class)->execute($slip->fresh(), ['amount' => 20, 'refund_amount' => 5], $admin);

        $note = CreditNote::query()->where('goods_return_slip_id', $slip->id)->firstOrFail();
        $this->assertMatchesRegularExpression('/^CN\d{4}00001$/', $note->number);
        $this->assertSame([$invoice->id, '20.00', '1.20', '21.20', '5.00'], [$note->invoice_id, (string) $note->subtotal, (string) $note->tax_amount, (string) $note->total_amount, (string) $note->refund_amount]);
        // the invoice had an e-invoice: the note went to LHDN as a credit note that refers to it
        $this->assertSame('valid', $note->einvoice_status);
        $this->assertNotNull($note->einvoice_uuid);
        $this->assertSame('UUID-ORIGINAL', $note->einvoice_response['payload']['original_uuid']);
        // the money paid back waits as a refund note against the invoice
        $refund = RefundNote::query()->findOrFail($note->refund_note_id);
        $this->assertSame(['5.00', 'IV261200099', 'draft'], [(string) $refund->amount, $refund->knock_off_invoice_number, $refund->status]);

        // the invoice keeps its figure; its balance, the statement and what the customer owes go down by RM 21.20
        $invoice->refresh();
        $this->assertSame(['106.00', 'partially_paid'], [(string) $invoice->total_amount, $invoice->status]);
        $statement = app(StatementData::class)->build($customer);
        $row = collect($statement['rows'])->firstWhere('type', 'Credit note');
        $this->assertSame([$note->number, 21.2], [$row['reference'], $row['credit']]);
        $this->assertSame(84.8, collect($statement['open_invoices'])->firstWhere('number', 'IV261200099')['balance']);
        $this->assertSame(round($owedBefore - 21.2, 2), EvaluateCreditEligibility::outstanding($customer));

        // the CSN page lists the slip with its credit note
        $view = app(CsnViewData::class)->for($csn->fresh());
        $this->assertSame($note->number, $view['returns'][0]['credit']['number']);
        $this->assertContains('Part returned to customer', array_column($view['summary']['tags'], 'label'));

        // one Credit Note per slip, and never more than what is left of the CSN
        try {
            app(IssueCreditNote::class)->execute($slip->fresh(), [], $admin);
            $this->fail('A second Credit Note was issued for the slip.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('already issued', $e->getMessage());
        }
        $rest = app(CreateGoodsReturnSlip::class)->execute($csn, ['items' => [$line->id => 8], 'reason' => 'refused'], $admin);
        $this->assertTrue($rest->is_full);
        $this->assertSame('Returned to customer', CreateGoodsReturnSlip::statusOf($csn));
        try {
            app(IssueCreditNote::class)->execute($rest, ['amount' => 90], $admin);
            $this->fail('RM 90 + SST was credited with RM 84.80 left.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('more than what is left', $e->getMessage());
        }
        // the rest credited in full: the invoice is settled
        app(IssueCreditNote::class)->execute($rest, [], $admin);
        $this->assertSame('paid', $invoice->fresh()->status);

        // both documents print
        $this->get(route('filament.admin.goods-return-slips.pdf', ['tenant' => $company, 'slip' => $slip->id]))->assertOk();
        $this->get(route('filament.admin.credit-notes.pdf', ['tenant' => $company, 'creditNote' => $note->id]))->assertOk();

        // a counter clerk may make the slip but not the Credit Note (Roles & Permission: "Issue a Credit Note")
        $clerk = User::factory()->create(['is_active' => true, 'is_hq' => false]);
        $clerk->assignRole('counter');
        Permissions::flush();
        $this->assertFalse(Permissions::allows('billing.credit_note', $clerk));
        $finance = User::factory()->create(['is_active' => true, 'is_hq' => false]);
        $finance->assignRole('finance');
        Permissions::flush();
        $this->assertTrue(Permissions::allows('billing.credit_note', $finance));
    }
}
