<?php

namespace Tests\Feature;

use App\Domains\Dispatch\Actions\ResolveJobSheet;
use App\Domains\Dispatch\Actions\TransferJobSheets;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Lorry;
use App\Services\DocumentNumberingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The job number restarts from 0001 every month, by the job's date (client, 8 Dec 2026): KL0001 again each month.
 */
class JobNumberMonthlyResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_job_number_restarts_every_month(): void
    {
        $this->seed();

        $company = Company::query()->where('code', 'KL')->firstOrFail();
        [$lorryA, $lorryB] = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->whereNotNull('default_driver_id')->take(2)->get()->all();
        $code = DocumentNumberingService::locationCode((int) $lorryA->branch_id);
        $resolve = app(ResolveJobSheet::class);
        $job = fn (Lorry $lorry, string $date): JobSheet => $resolve->forLorry($lorry, $date, $lorry->default_driver_id, $company->id, false);

        // two months without any job yet: each starts at 0001 and counts on by itself
        $first = $job($lorryA, '2031-03-05');
        $second = $job($lorryB, '2031-03-20');
        $next = $job($lorryA, '2031-04-01');
        $this->assertSame($code.'0001', $first->number);
        $this->assertSame($code.'0002', $second->number);
        $this->assertSame($code.'0001', $next->number);
        $this->assertNotSame((int) $first->id, (int) $next->id);

        // back in March the count goes on, also after a number keyed by hand
        JobSheet::query()->whereKey($second->id)->update(['number' => $code.'0015']);
        $this->assertSame($code.'0016', $job($lorryB, '2031-03-21')->number);

        // the job of a transfer code takes its own month's number, not "-2" because of another month
        $transfer = app(TransferJobSheets::class);
        $this->assertSame($code.'0001ZJ', $transfer->forCode($first, 'ZJ')->number);
        $this->assertSame($code.'0001ZJ', $transfer->forCode($next, 'ZJ')->number);

        // a number is found within its month
        $this->assertSame(1, JobSheet::query()->withoutGlobalScopes()->numberedInMonth($code.'0001', '2031-03-31')->count());
        $this->assertGreaterThanOrEqual(2, JobSheet::query()->withoutGlobalScopes()->where('number', $code.'0001')->count());
    }
}
