<?php

namespace Tests\Feature;

use App\Domains\Billing\Models\CreditNote;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Integration\Models\SyncLog;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The AutoCount plugin pulls queued credit notes and creates an AutoCount Credit Note crediting the original invoice,
 * then reports the DocNo back so it shows in the Credit Notes AC Sync column. Same guard/queue/pull/mark shape as the
 * invoice and payment syncs.
 */
class AutoCountCreditNoteSyncTest extends TestCase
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

    private function creditNote(array $invoiceOverrides = [], array $noteOverrides = []): CreditNote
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

        return CreditNote::query()->create(array_merge([
            'number' => 'CN'.str_pad((string) $n, 6, '0', STR_PAD_LEFT),
            'company_id' => $this->company->id,
            'source_branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'invoice_id' => $invoice->id,
            'credit_date' => '2026-12-21',
            'reason' => 'Goods returned',
            'subtotal' => 100.00,
            'tax_amount' => 6.00,
            'total_amount' => 106.00,
            'autocount_sync_status' => 'queued',
        ], $noteOverrides));
    }

    public function test_unsynced_requires_the_secret(): void
    {
        $this->creditNote();

        $this->getJson('/api/sync/credit-notes/unsynced?company_group='.$this->company->id)->assertStatus(401);
    }

    public function test_it_returns_queued_credit_notes(): void
    {
        $note = $this->creditNote(invoiceOverrides: ['autocount_doc_no' => 'IV-AC-900', 'autocount_sync_status' => 'synced']);
        $this->creditNote(noteOverrides: ['autocount_sync_status' => 'not_synced']); // excluded

        $response = $this->getJson('/api/sync/credit-notes/unsynced?company_group='.$this->company->id, $this->headers())
            ->assertOk()
            ->assertJsonCount(1);

        $row = $response->json()[0];
        $this->assertSame($note->id, $row['id']);
        $this->assertSame('credit_note', $row['doc_type']);
        $this->assertTrue($row['is_draft']);
        $this->assertSame('300-A001', $row['debtor_code']);
        $this->assertEquals(106.0, $row['total']);
        $this->assertSame('IV-AC-900', $row['invoice_no']);          // knock-off target = invoice AC DocNo
        $this->assertSame('Goods returned', $row['lines'][0]['description']);
        $this->assertEquals(106.0, $row['lines'][0]['amount']);
    }

    public function test_invoice_no_falls_back_to_the_web_number_when_unsynced(): void
    {
        $note = $this->creditNote();

        $row = $this->getJson('/api/sync/credit-notes/unsynced?company_group='.$this->company->id, $this->headers())
            ->assertOk()->json()[0];

        $this->assertSame($note->invoice->number, $row['invoice_no']);
    }

    public function test_it_excludes_credit_notes_of_another_company(): void
    {
        $otherBranch = Branch::query()->create(['code' => 'JB', 'name' => 'JB', 'company_name' => 'O&G JB', 'company_no' => '2']);
        $other = Company::query()->create(['branch_id' => $otherBranch->id, 'code' => 'JB', 'name' => 'O&G JB', 'brn' => 'BRN-JB-1', 'is_active' => true]);

        $this->creditNote();
        $this->creditNote(
            invoiceOverrides: ['company_id' => $other->id, 'source_branch_id' => $otherBranch->id],
            noteOverrides: ['company_id' => $other->id, 'source_branch_id' => $otherBranch->id],
        );

        $this->getJson('/api/sync/credit-notes/unsynced?company_group='.$this->company->id, $this->headers())
            ->assertOk()
            ->assertJsonCount(1);
    }

    public function test_mark_synced_stores_the_credit_note_doc_no(): void
    {
        $note = $this->creditNote();

        $this->postJson('/api/sync/credit-notes/markSynced', [
            'results' => [['id' => $note->id, 'status' => 'synced', 'ac_doc_no' => 'CN-2026-003']],
        ], $this->headers())->assertOk()->assertJson(['ok' => true, 'synced' => 1]);

        $note->refresh();
        $this->assertSame('synced', $note->autocount_sync_status);
        $this->assertSame('CN-2026-003', $note->autocount_doc_no);

        $log = SyncLog::query()->where('document_id', $note->id)->where('document_type', 'credit_note')->sole();
        $this->assertSame('CN-2026-003', $log->external_ref);
    }
}
