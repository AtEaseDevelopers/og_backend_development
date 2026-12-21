<?php

namespace Tests\Feature;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Integration\Models\SyncLog;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The AutoCount plugin's background pull reads queued invoices here and creates them in AutoCount — a Cash Bill
 * becomes a Cash Sale, every other type a draft Sales Invoice — then reports each DocNo back so it shows in the
 * invoice listing's AC Sync column. Guarded by the same X-Sync-Secret header as the master-data sync.
 */
class AutoCountInvoiceSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-sync-secret';

    private Company $company;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        config(['og.autocount.sync_secret' => self::SECRET]);

        $branch = Branch::query()->create([
            'code' => 'KL', 'name' => 'KL Branch', 'company_name' => 'O&G (KL) Sdn Bhd', 'company_no' => '1-A',
        ]);

        $this->company = Company::query()->create([
            'branch_id' => $branch->id, 'code' => 'KL', 'name' => 'O&G KL', 'brn' => 'BRN-KL-1', 'is_active' => true,
        ]);

        $this->customer = Customer::query()->create([
            'company_id' => $this->company->id, 'branch_id' => $branch->id,
            'code' => '300-A001', 'company_name' => 'Acme Logistics',
        ]);
    }

    private function headers(string $secret = self::SECRET): array
    {
        return ['X-Sync-Secret' => $secret];
    }

    private function invoice(array $overrides = []): Invoice
    {
        static $n = 0;
        $n++;

        $invoice = Invoice::query()->create(array_merge([
            'number' => 'IV'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
            'company_id' => $this->company->id,
            'source_branch_id' => $this->company->branch_id,
            'customer_id' => $this->customer->id,
            'type' => 'term',
            'status' => 'outstanding',
            'total_amount' => 318.00,
            'tax_amount' => 18.00,
            'invoice_date' => '2026-12-21',
            'autocount_sync_status' => 'queued',
        ], $overrides));

        $invoice->lines()->create(['description' => 'Freight — KL to JB', 'amount' => 300.00]);

        return $invoice->fresh('lines');
    }

    public function test_unsynced_requires_the_secret(): void
    {
        $this->invoice();

        $this->getJson('/api/sync/invoices/unsynced?company_group='.$this->company->id)->assertStatus(401);
    }

    public function test_it_returns_queued_invoices_for_the_company_with_the_mapping(): void
    {
        $term = $this->invoice(['type' => 'term']);
        $cash = $this->invoice(['type' => 'cash_bill', 'status' => 'paid']);
        $this->invoice(['type' => 'cod', 'autocount_sync_status' => 'not_synced']); // not queued -> excluded

        $response = $this->getJson('/api/sync/invoices/unsynced?company_group='.$this->company->id, $this->headers())
            ->assertOk()
            ->assertJsonCount(2);

        $byId = collect($response->json())->keyBy('id');

        $this->assertSame('sales_invoice', $byId[$term->id]['doc_type']);
        $this->assertTrue($byId[$term->id]['is_draft']);
        $this->assertSame('cash_sale', $byId[$cash->id]['doc_type']);
        $this->assertFalse($byId[$cash->id]['is_draft']);

        $this->assertSame('300-A001', $byId[$term->id]['debtor_code']);
        $this->assertEquals(318.0, $byId[$term->id]['total']);
        $this->assertSame('Freight — KL to JB', $byId[$term->id]['lines'][0]['description']);
        $this->assertEquals(300.0, $byId[$term->id]['lines'][0]['amount']);
    }

    public function test_it_excludes_invoices_of_another_company(): void
    {
        $otherBranch = Branch::query()->create(['code' => 'JB', 'name' => 'JB', 'company_name' => 'O&G JB', 'company_no' => '2']);
        $other = Company::query()->create(['branch_id' => $otherBranch->id, 'code' => 'JB', 'name' => 'O&G JB', 'brn' => 'BRN-JB-1', 'is_active' => true]);

        $this->invoice(); // belongs to KL company
        $this->invoice(['company_id' => $other->id, 'source_branch_id' => $otherBranch->id]);

        $this->getJson('/api/sync/invoices/unsynced?company_group='.$this->company->id, $this->headers())
            ->assertOk()
            ->assertJsonCount(1);
    }

    public function test_a_cash_bill_without_a_company_id_is_matched_by_branch(): void
    {
        $this->invoice(['type' => 'cash_bill', 'status' => 'paid', 'company_id' => null]);

        $this->getJson('/api/sync/invoices/unsynced?company_group='.$this->company->id, $this->headers())
            ->assertOk()
            ->assertJsonCount(1);
    }

    public function test_mark_synced_stores_the_ac_document_number(): void
    {
        $invoice = $this->invoice();

        $this->postJson('/api/sync/invoices/markSynced', [
            'results' => [
                ['id' => $invoice->id, 'status' => 'synced', 'ac_doc_no' => 'IV-2026-00042'],
            ],
        ], $this->headers())->assertOk()->assertJson(['ok' => true, 'synced' => 1, 'failed' => 0]);

        $invoice->refresh();
        $this->assertSame('synced', $invoice->autocount_sync_status);
        $this->assertSame('IV-2026-00042', $invoice->autocount_doc_no);

        $log = SyncLog::query()->where('document_id', $invoice->id)->where('document_type', 'sales_invoice')->sole();
        $this->assertSame('synced', $log->status);
        $this->assertSame('IV-2026-00042', $log->external_ref);
    }

    public function test_mark_synced_records_a_failure_without_wiping_an_earlier_doc_no(): void
    {
        $invoice = $this->invoice(['autocount_sync_status' => 'synced', 'autocount_doc_no' => 'IV-OLD-1']);

        $this->postJson('/api/sync/invoices/markSynced', [
            'results' => [
                ['id' => $invoice->id, 'status' => 'failed', 'error' => 'Debtor 300-A001 not found'],
            ],
        ], $this->headers())->assertOk()->assertJson(['failed' => 1]);

        $invoice->refresh();
        $this->assertSame('failed', $invoice->autocount_sync_status);
        $this->assertSame('IV-OLD-1', $invoice->autocount_doc_no); // kept
        $this->assertSame('Debtor 300-A001 not found', SyncLog::query()->latest('id')->first()->error_message);
    }

    public function test_the_ac_document_type_mapping(): void
    {
        $this->assertSame('cash_sale', (new Invoice(['type' => 'cash_bill']))->autoCountDocType());
        $this->assertFalse((new Invoice(['type' => 'cash_bill']))->autoCountDraft());

        foreach (['cod', 'term', 'forfeit', 'additional'] as $type) {
            $this->assertSame('sales_invoice', (new Invoice(['type' => $type]))->autoCountDocType());
            $this->assertTrue((new Invoice(['type' => $type]))->autoCountDraft());
        }

        // a debit note (an invoice row with debit_of_invoice_id) maps to an AutoCount Debit Note, even off a Cash Bill
        $debit = new Invoice(['type' => 'cash_bill', 'debit_of_invoice_id' => 1]);
        $this->assertSame('debit_note', $debit->autoCountDocType());
        $this->assertTrue($debit->autoCountDraft());
    }

    public function test_a_queued_debit_note_is_pulled_with_doc_type_debit_note(): void
    {
        $parent = $this->invoice(['type' => 'cash_bill', 'status' => 'paid', 'autocount_sync_status' => 'synced']);
        $this->invoice(['type' => 'cash_bill', 'status' => 'paid', 'debit_of_invoice_id' => $parent->id]);

        $rows = collect($this->getJson('/api/sync/invoices/unsynced?company_group='.$this->company->id, $this->headers())
            ->assertOk()->json());

        $debit = $rows->firstWhere('doc_type', 'debit_note');
        $this->assertNotNull($debit, 'the queued debit note should be pulled with doc_type debit_note');
        $this->assertTrue($debit['is_draft']);
    }
}
