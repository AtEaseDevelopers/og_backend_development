<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Supplier;
use App\Domains\Integration\Models\SyncLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The AutoCount plugin (autocount_plugin/) pushes active debtors and creditors into these endpoints. Every request
 * carries the shared X-Sync-Secret header and a ?company_group= pointing at one of this app's companies; debtors land
 * as Customers and creditors as Suppliers, keyed on (company_id, code) so a re-sync updates rather than duplicates.
 */
class AutoCountSyncTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-sync-secret';

    private Company $company;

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
    }

    private function headers(string $secret = self::SECRET): array
    {
        return ['X-Sync-Secret' => $secret];
    }

    private function debtorRow(array $overrides = []): array
    {
        return array_merge([
            'AccNo' => '300-A001',
            'CompanyName' => 'Acme Logistics Sdn Bhd',
            'Name' => 'Jane Tan',
            'EmailAddress' => 'jane@acme.test',
            'Phone' => '03-1234 5678',
            'TaxPhone' => '03-0000 0000',
            'identityNo' => '201901000001',
            'TIN' => 'C1234567890',
            'CurrencyCode' => 'MYR',
            'DebtorType' => 'Credit',
            'Address' => '12 Jalan Satu',
            'City' => 'Kuala Lumpur',
            'PostCode' => '50000',
            'AreaCode' => 'KL',
            'MSIC' => '49231',
            'GSTRegisterNo' => '',
            'SSTRegisterNo' => 'W10-1234',
        ], $overrides);
    }

    public function test_it_rejects_a_request_with_no_secret(): void
    {
        $this->postJson('/api/sync/syncDebtor?company_group='.$this->company->id, [$this->debtorRow()])
            ->assertStatus(401);

        $this->assertDatabaseCount('customers', 0);
    }

    public function test_it_rejects_a_request_with_the_wrong_secret(): void
    {
        $this->postJson('/api/sync/syncDebtor?company_group='.$this->company->id, [$this->debtorRow()], $this->headers('nope'))
            ->assertStatus(401);
    }

    public function test_companies_lists_active_companies_for_the_plugin_dropdown(): void
    {
        $this->getJson('/api/sync/companies', $this->headers())
            ->assertOk()
            ->assertJsonFragment(['group' => $this->company->id])
            ->assertJsonFragment(['label' => 'KL — O&G KL']);
    }

    public function test_sync_debtor_creates_a_customer_mapped_from_autocount(): void
    {
        $this->postJson('/api/sync/syncDebtor?company_group='.$this->company->id, [$this->debtorRow()], $this->headers())
            ->assertOk()
            ->assertJson(['ok' => true, 'created' => 1, 'updated' => 0, 'total' => 1]);

        $customer = Customer::query()->sole();
        $this->assertSame('300-A001', $customer->code);
        $this->assertSame('Acme Logistics Sdn Bhd', $customer->company_name);
        $this->assertSame('Jane Tan', $customer->attention);
        $this->assertSame('jane@acme.test', $customer->email);
        $this->assertSame('03-1234 5678', $customer->phone);
        $this->assertSame('201901000001', $customer->brn);
        $this->assertSame('C1234567890', $customer->tin);
        $this->assertSame('Credit', $customer->debtor_type);
        $this->assertSame('W10-1234', $customer->sst_registration_no);
        $this->assertSame($this->company->id, $customer->company_id);
        $this->assertSame($this->company->branch_id, $customer->branch_id);
    }

    public function test_sync_debtor_updates_an_existing_customer_by_company_and_code(): void
    {
        $this->postJson('/api/sync/syncDebtor?company_group='.$this->company->id, [$this->debtorRow()], $this->headers())->assertOk();

        $this->postJson('/api/sync/syncDebtor?company_group='.$this->company->id, [
            $this->debtorRow(['CompanyName' => 'Acme Logistics (M) Sdn Bhd', 'Phone' => '03-9999 9999']),
        ], $this->headers())->assertOk()->assertJson(['created' => 0, 'updated' => 1]);

        $this->assertDatabaseCount('customers', 1);
        $customer = Customer::query()->sole();
        $this->assertSame('Acme Logistics (M) Sdn Bhd', $customer->company_name);
        $this->assertSame('03-9999 9999', $customer->phone);
    }

    public function test_the_same_code_in_a_different_company_is_a_separate_customer(): void
    {
        $otherBranch = Branch::query()->create(['code' => 'JB', 'name' => 'JB', 'company_name' => 'O&G JB', 'company_no' => '2']);
        $other = Company::query()->create(['branch_id' => $otherBranch->id, 'code' => 'JB', 'name' => 'O&G JB', 'brn' => 'BRN-JB-1', 'is_active' => true]);

        $this->postJson('/api/sync/syncDebtor?company_group='.$this->company->id, [$this->debtorRow()], $this->headers())->assertOk();
        $this->postJson('/api/sync/syncDebtor?company_group='.$other->id, [$this->debtorRow()], $this->headers())->assertOk();

        $this->assertDatabaseCount('customers', 2);
        $this->assertSame(1, Customer::query()->where('company_id', $this->company->id)->count());
        $this->assertSame(1, Customer::query()->where('company_id', $other->id)->count());
    }

    public function test_sync_debtor_skips_rows_without_an_account_number(): void
    {
        $this->postJson('/api/sync/syncDebtor?company_group='.$this->company->id, [
            $this->debtorRow(),
            $this->debtorRow(['AccNo' => '']),
        ], $this->headers())->assertOk()->assertJson(['created' => 1, 'total' => 1]);

        $this->assertDatabaseCount('customers', 1);
    }

    public function test_sync_debtor_rejects_an_unknown_company_group(): void
    {
        $this->postJson('/api/sync/syncDebtor?company_group=999999', [$this->debtorRow()], $this->headers())
            ->assertStatus(422);
    }

    public function test_sync_creditor_creates_a_supplier(): void
    {
        $this->postJson('/api/sync/syncCreditor?company_group='.$this->company->id, [[
            'AccNo' => '400-S001',
            'CompanyName' => 'Petronas Dagangan',
            'Name' => 'Ali',
            'EmailAddress' => 'ali@pdb.test',
            'Phone' => '03-2222 2222',
            'identityNo' => '198201000001',
            'TIN' => 'C9999',
            'CurrencyCode' => 'MYR',
            'Address1' => 'Tower 1',
            'Address2' => 'KLCC',
        ]], $this->headers())->assertOk()->assertJson(['ok' => true, 'created' => 1]);

        $supplier = Supplier::query()->sole();
        $this->assertSame('400-S001', $supplier->code);
        $this->assertSame('Petronas Dagangan', $supplier->company_name);
        $this->assertSame('ali@pdb.test', $supplier->email);
        $this->assertSame($this->company->id, $supplier->company_id);
        $this->assertSame($this->company->branch_id, $supplier->branch_id);
    }

    public function test_sync_creditor_updates_an_existing_supplier_by_code(): void
    {
        $row = ['AccNo' => '400-S001', 'CompanyName' => 'Old Name'];
        $this->postJson('/api/sync/syncCreditor?company_group='.$this->company->id, [$row], $this->headers())->assertOk();
        $this->postJson('/api/sync/syncCreditor?company_group='.$this->company->id, [['AccNo' => '400-S001', 'CompanyName' => 'New Name']], $this->headers())
            ->assertOk()->assertJson(['created' => 0, 'updated' => 1]);

        $this->assertDatabaseCount('suppliers', 1);
        $this->assertSame('New Name', Supplier::query()->sole()->company_name);
    }

    public function test_a_sync_writes_a_sync_log_row(): void
    {
        $this->postJson('/api/sync/syncDebtor?company_group='.$this->company->id, [$this->debtorRow()], $this->headers())->assertOk();

        $log = SyncLog::query()->where('integration', 'autocount')->where('document_type', 'customer')->sole();
        $this->assertSame('synced', $log->status);
        $this->assertSame($this->company->id, $log->company_id);
    }

    public function test_the_log_endpoint_accepts_plugin_log_entries(): void
    {
        $this->postJson('/api/sync/log', [
            'entries' => [
                ['level' => 'info', 'message' => 'Push (group 1): 5 active debtors.', 'logged_at' => '2026-12-21T10:00:00'],
            ],
        ], $this->headers())->assertOk()->assertJson(['ok' => true]);
    }
}
