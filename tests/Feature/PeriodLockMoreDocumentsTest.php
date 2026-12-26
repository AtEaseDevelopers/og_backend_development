<?php

namespace Tests\Feature;

use App\Domains\Billing\Models\CreditNote;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\PaymentVoucher;
use App\Domains\Billing\Models\RefundNote;
use App\Domains\Commission\Models\CommissionBatch;
use App\Domains\Dispatch\Actions\ResolveJobSheet;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Lorry;
use App\Models\User;
use App\Support\PeriodLock;
use App\Support\PeriodLockedException;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Period Lock for Job, Credit Note, Debit Note, Refund Note, Payment Voucher and Commission (client, 26 Dec 2026):
 * a document of a locked month cannot be created, changed or removed by a signed-in user; another month, another
 * document type and the system's own work are not stopped.
 */
class PeriodLockMoreDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_new_document_type_is_kept_by_its_own_lock(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $admin = User::query()->where('is_hq', true)->firstOrFail();

        foreach (['job', 'credit_note', 'debit_note', 'refund_note', 'payment_voucher', 'commission'] as $document) {
            $this->assertArrayHasKey($document, PeriodLock::DOCUMENTS);
        }

        $lorry = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->firstOrFail();
        $last = now()->startOfMonth()->subMonth();
        $refused = function (callable $do): bool {
            try {
                $do();
            } catch (PeriodLockedException $e) {
                $this->assertStringContainsString('is locked for', $e->getMessage());

                return true;
            }

            return false;
        };

        // nobody signed in (the system's own work): made though nothing is locked yet either
        $job = app(ResolveJobSheet::class)->forLorry($lorry, $last->copy()->addDays(2)->toDateString(), null, $company->id);
        $batch = CommissionBatch::query()->create(['number' => 'CB-TEST-1', 'company_id' => $company->id, 'source_branch_id' => $kl->id, 'month' => $last->format('Y-m'), 'cutoff_date' => $last->copy()->endOfMonth(), 'status' => 'draft']);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // Job locked for last month: its job is not changed or removed, a new one is not made there
        PeriodLock::set($company->id, $last->year, $last->month, 'job', true, $admin->id);
        $this->assertTrue($refused(fn () => $job->update(['attendant_name' => 'Person A'])));
        $this->assertTrue($refused(fn () => $job->delete()));
        $this->assertTrue($refused(fn () => app(ResolveJobSheet::class)->forLorry($lorry, $last->copy()->addDays(5)->toDateString(), null, $company->id, newTrip: true)));
        // a job of this month, and a job moved into the locked month
        $now = app(ResolveJobSheet::class)->forLorry($lorry, now()->toDateString(), null, $company->id);
        $this->assertFalse($refused(fn () => $now->update(['attendant_name' => 'Person A'])));
        $this->assertTrue($refused(fn () => $now->update(['operating_date' => $last->copy()->addDays(3)->toDateString()])));
        // the Job lock is not the Commission lock
        $this->assertFalse($refused(fn () => $batch->update(['notes' => 'ok'])));

        PeriodLock::set($company->id, $last->year, $last->month, 'commission', true, $admin->id);
        $this->assertTrue($refused(fn () => $batch->fresh()->update(['notes' => 'x'])));
        $this->assertTrue($refused(fn () => $batch->fresh()->delete()));

        // Credit Note, Refund Note, Payment Voucher and Debit Note: a new one dated in the locked month
        $dated = $last->copy()->addDays(9);
        $make = [
            'credit_note' => fn () => (new CreditNote)->forceFill(['company_id' => $company->id, 'credit_date' => $dated->toDateString()])->save(),
            'refund_note' => fn () => (new RefundNote)->forceFill(['company_id' => $company->id, 'created_at' => $dated])->save(),
            'payment_voucher' => fn () => (new PaymentVoucher)->forceFill(['company_id' => $company->id, 'voucher_date' => $dated->toDateString()])->save(),
            'debit_note' => fn () => (new Invoice)->forceFill(['company_id' => $company->id, 'debit_of_invoice_id' => 1, 'invoice_date' => $dated->toDateString()])->save(),
        ];
        foreach ($make as $document => $create) {
            PeriodLock::set($company->id, $last->year, $last->month, $document, true, $admin->id);
            $this->assertTrue($refused($create), $document);
        }
        // an invoice that is not a debit note is not under the Debit Note lock
        $this->assertNull((new Invoice)->forceFill(['invoice_date' => $dated->toDateString()])->periodLockDocument());

        // opened again: the job can be changed
        PeriodLock::set($company->id, $last->year, $last->month, 'job', false, $admin->id);
        $this->assertFalse($refused(fn () => $job->fresh()->update(['attendant_name' => 'Person B'])));
        // the hard lock closes every type
        PeriodLock::setHard($company->id, $last->year, $last->month, $admin->id);
        $this->assertTrue($refused(fn () => $job->fresh()->update(['attendant_name' => 'Person C'])));
    }
}
