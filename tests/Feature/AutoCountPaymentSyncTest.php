<?php

namespace Tests\Feature;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\Receipt;
use App\Domains\Integration\Models\SyncLog;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The AutoCount plugin pulls queued receipts (Official Receipts) and creates an A/R Payment for each — knocking off
 * the invoice it paid — then reports the DocNo back so it shows in the Payment Records AC Sync column. Same
 * X-Sync-Secret guard and queue/pull/mark shape as the invoice sync.
 */
class AutoCountPaymentSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-sync-secret';

    private Company $company;

    private Customer $customer;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        config(['og.autocount.sync_secret' => self::SECRET]);

        $this->branch = Branch::query()->create([
            'code' => 'KL', 'name' => 'KL Branch', 'company_name' => 'O&G (KL) Sdn Bhd', 'company_no' => '1-A',
        ]);

        $this->company = Company::query()->create([
            'branch_id' => $this->branch->id, 'code' => 'KL', 'name' => 'O&G KL', 'brn' => 'BRN-KL-1', 'is_active' => true,
        ]);

        $this->customer = Customer::query()->create([
            'company_id' => $this->company->id, 'branch_id' => $this->branch->id,
            'code' => '300-A001', 'company_name' => 'Acme Logistics',
        ]);
    }

    private function headers(string $secret = self::SECRET): array
    {
        return ['X-Sync-Secret' => $secret];
    }

    private function receipt(array $invoiceOverrides = [], array $paymentOverrides = [], array $receiptOverrides = []): Receipt
    {
        static $n = 0;
        $n++;

        $invoice = Invoice::query()->create(array_merge([
            'number' => 'IV'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
            'company_id' => $this->company->id,
            'source_branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'type' => 'term',
            'status' => 'outstanding',
            'total_amount' => 318.00,
        ], $invoiceOverrides));

        $payment = Payment::query()->create(array_merge([
            'company_id' => $this->company->id,
            'source_branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'invoice_id' => $invoice->id,
            'method' => 'bank_transfer',
            'amount' => 318.00,
            'reference' => 'TXN-'.$n,
            'status' => 'completed',
        ], $paymentOverrides));

        return Receipt::query()->create(array_merge([
            'number' => 'OR'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
            'source_branch_id' => $this->branch->id,
            'payment_id' => $payment->id,
            'customer_id' => $this->customer->id,
            'amount' => 318.00,
            'type' => 'official',
            'autocount_sync_status' => 'queued',
        ], $receiptOverrides));
    }

    public function test_unsynced_requires_the_secret(): void
    {
        $this->receipt();

        $this->getJson('/api/sync/payments/unsynced?company_group='.$this->company->id)->assertStatus(401);
    }

    public function test_it_returns_queued_receipts_as_ar_payments(): void
    {
        $receipt = $this->receipt();
        $this->receipt(receiptOverrides: ['autocount_sync_status' => 'not_synced']); // excluded

        $response = $this->getJson('/api/sync/payments/unsynced?company_group='.$this->company->id, $this->headers())
            ->assertOk()
            ->assertJsonCount(1);

        $row = $response->json()[0];
        $this->assertSame($receipt->id, $row['id']);
        $this->assertSame('ar_payment', $row['doc_type']);
        $this->assertSame('300-A001', $row['debtor_code']);
        $this->assertEquals(318.0, $row['amount']);
        $this->assertSame('bank_transfer', $row['payment_method']);
        $this->assertSame($receipt->payment->reference, $row['reference']);
        // invoice not synced yet -> knock-off uses the web invoice number
        $this->assertSame($receipt->payment->invoice->number, $row['invoice_no']);
    }

    public function test_invoice_no_uses_the_autocount_doc_no_when_the_invoice_is_synced(): void
    {
        $this->receipt(invoiceOverrides: ['autocount_doc_no' => 'IV-AC-900', 'autocount_sync_status' => 'synced']);

        $row = $this->getJson('/api/sync/payments/unsynced?company_group='.$this->company->id, $this->headers())
            ->assertOk()->json()[0];

        $this->assertSame('IV-AC-900', $row['invoice_no']);
    }

    public function test_it_excludes_receipts_of_another_company(): void
    {
        $otherBranch = Branch::query()->create(['code' => 'JB', 'name' => 'JB', 'company_name' => 'O&G JB', 'company_no' => '2']);
        $other = Company::query()->create(['branch_id' => $otherBranch->id, 'code' => 'JB', 'name' => 'O&G JB', 'brn' => 'BRN-JB-1', 'is_active' => true]);

        $this->receipt(); // KL
        $this->receipt(
            paymentOverrides: ['company_id' => $other->id, 'source_branch_id' => $otherBranch->id],
            receiptOverrides: ['source_branch_id' => $otherBranch->id],
        );

        $this->getJson('/api/sync/payments/unsynced?company_group='.$this->company->id, $this->headers())
            ->assertOk()
            ->assertJsonCount(1);
    }

    public function test_mark_synced_stores_the_ar_payment_doc_no(): void
    {
        $receipt = $this->receipt();

        $this->postJson('/api/sync/payments/markSynced', [
            'results' => [['id' => $receipt->id, 'status' => 'synced', 'ac_doc_no' => 'PV-2026-007']],
        ], $this->headers())->assertOk()->assertJson(['ok' => true, 'synced' => 1]);

        $receipt->refresh();
        $this->assertSame('synced', $receipt->autocount_sync_status);
        $this->assertSame('PV-2026-007', $receipt->autocount_doc_no);

        $log = SyncLog::query()->where('document_id', $receipt->id)->where('document_type', 'ar_payment')->sole();
        $this->assertSame('synced', $log->status);
        $this->assertSame('PV-2026-007', $log->external_ref);
    }

    public function test_mark_synced_failure_keeps_an_earlier_doc_no(): void
    {
        $receipt = $this->receipt(receiptOverrides: ['autocount_sync_status' => 'synced', 'autocount_doc_no' => 'PV-OLD']);

        $this->postJson('/api/sync/payments/markSynced', [
            'results' => [['id' => $receipt->id, 'status' => 'failed', 'error' => 'Invoice IV1 not outstanding']],
        ], $this->headers())->assertOk()->assertJson(['failed' => 1]);

        $receipt->refresh();
        $this->assertSame('failed', $receipt->autocount_sync_status);
        $this->assertSame('PV-OLD', $receipt->autocount_doc_no);
    }
}
