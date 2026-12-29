<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Actions\ChangeCsnTransferCode;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\TransferCode;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A lorry whose CSNs all carry a transfer code has the code's job only (client, 28 Dec 2026: KL0162A, and no empty
 * KL0162 beside it). Its other jobs of the day keep the same number in front: KL0162J for another code, KL0162 for a
 * CSN without a code.
 */
class CodeJobWithoutEmptyJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_code_job_is_made_without_an_empty_job_of_the_lorry(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $za = TransferCode::query()->create(['code' => 'ZA', 'name' => 'Test ZA', 'type' => 'transfer', 'is_active' => true]);
        $zj = TransferCode::query()->create(['code' => 'ZJ', 'name' => 'Test ZJ', 'type' => 'transfer', 'is_active' => true]);

        // a lorry with no job today
        $date = now()->addDays(40)->toDateString();
        $lorry = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->firstOrFail();
        $lorry->update(['default_driver_id' => Driver::query()->where('is_active', true)->firstOrFail()->id]);
        $jobsOf = fn () => JobSheet::query()->where('lorry_id', $lorry->id)->whereDate('operating_date', $date)->orderBy('id')->get();
        $this->assertCount(0, $jobsOf());

        $csn = function (?TransferCode $code) use ($customer, $sales, $admin, $kl, $company, $lorry, $date): ConsignmentNote {
            $pair = ['order_type' => 'term', 'consignor_name' => 'ACME INDUSTRIES', 'consignee_name' => 'BETA SUPPLIES', 'consignee_address' => 'Testville', 'service_type' => 'store', 'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 100]]];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $admin);
            $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
            $csn->forceFill(['transfer_code_id' => $code?->id])->saveQuietly();
            ConsignmentNoteResource::runAssignAndSubsheets($csn->fresh(), ['lorry_id' => $lorry->id, 'operating_date' => $date], notify: false);

            return $csn->fresh();
        };
        $job = fn (ConsignmentNote $csn): JobSheet => $csn->fresh()->deliveryOrder()->firstOrFail()->jobSheet;

        // 1. a CSN of code ZA: one job, the code's - no empty job of the lorry
        $first = $csn($za);
        $jobA = $job($first);
        $this->assertCount(1, $jobsOf());
        $this->assertTrue($jobA->isTransfer());
        $this->assertSame('ZA', $jobA->transfer_code);
        $this->assertStringEndsWith('ZA', $jobA->number);
        $this->assertNull($jobA->parent_job_sheet_id);
        $this->assertSame(1, (int) $jobA->trip_no);
        $base = substr($jobA->number, 0, -2);

        // 2. another CSN of the code joins it
        $this->assertSame($jobA->id, $job($csn($za))->id);
        $this->assertCount(1, $jobsOf());

        // 3. another code that day: the same number in front
        $jobJ = $job($csn($zj));
        $this->assertSame($base.'ZJ', $jobJ->number);
        $this->assertCount(2, $jobsOf());

        // 4. a CSN without a code: the lorry's own job, the same number without a letter; the code jobs hang under it
        $main = $job($csn(null));
        $this->assertFalse($main->isTransfer());
        $this->assertSame($base, $main->number);
        $this->assertCount(3, $jobsOf());
        $this->assertSame($main->id, (int) $jobA->fresh()->parent_job_sheet_id);
        $this->assertSame($main->id, (int) $jobJ->fresh()->parent_job_sheet_id);

        // ... and a CSN of a code now joins the code's job as before
        $this->assertSame($jobA->id, $job($csn($za))->id);
        $this->assertCount(3, $jobsOf());
    }

    public function test_a_code_changed_on_a_code_job_that_stands_alone(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $za = TransferCode::query()->create(['code' => 'ZA', 'name' => 'Test ZA', 'type' => 'transfer', 'is_active' => true]);
        $zj = TransferCode::query()->create(['code' => 'ZJ', 'name' => 'Test ZJ', 'type' => 'transfer', 'is_active' => true]);
        $date = now()->addDays(41)->toDateString();
        $lorry = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->firstOrFail();
        $lorry->update(['default_driver_id' => Driver::query()->where('is_active', true)->firstOrFail()->id]);

        $pair = ['order_type' => 'term', 'consignor_name' => 'ACME INDUSTRIES', 'consignee_name' => 'BETA SUPPLIES', 'consignee_address' => 'Testville', 'service_type' => 'store', 'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 100]]];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        app(ExpressCounterOrder::class)->execute($records, $admin);
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
        $csn->forceFill(['transfer_code_id' => $za->id])->saveQuietly();
        ConsignmentNoteResource::runAssignAndSubsheets($csn->fresh(), ['lorry_id' => $lorry->id, 'operating_date' => $date], notify: false);

        $jobA = $csn->fresh()->deliveryOrder()->firstOrFail()->jobSheet;
        $base = substr($jobA->number, 0, -2);

        // code ZA to ZJ: the CSN moves to the lorry's job of ZJ, the same number in front
        app(ChangeCsnTransferCode::class)->execute($csn->fresh(), $zj, $admin);
        $jobJ = $csn->fresh()->deliveryOrder()->firstOrFail()->jobSheet;
        $this->assertSame($base.'ZJ', $jobJ->number);
        $this->assertTrue($jobA->fresh()->hasNothingLeft());

        // to no code: the lorry's own job, the same number without a letter
        app(ChangeCsnTransferCode::class)->execute($csn->fresh(), null, $admin);
        $main = $csn->fresh()->deliveryOrder()->firstOrFail()->jobSheet;
        $this->assertFalse($main->isTransfer());
        $this->assertSame($base, $main->number);
    }

    public function test_a_code_given_after_the_lorry_turns_the_lorrys_job_into_the_code_job(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $zj = TransferCode::query()->create(['code' => 'ZJ', 'name' => 'Test ZJ', 'type' => 'transfer', 'is_active' => true]);
        $date = now()->addDays(42)->toDateString();
        $lorry = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->firstOrFail();
        $lorry->update(['default_driver_id' => Driver::query()->where('is_active', true)->firstOrFail()->id]);
        $jobsOf = fn () => JobSheet::query()->where('lorry_id', $lorry->id)->whereDate('operating_date', $date)->orderBy('id')->get();

        $make = function () use ($customer, $sales, $admin, $kl, $company, $lorry, $date): ConsignmentNote {
            $pair = ['order_type' => 'term', 'consignor_name' => 'ACME INDUSTRIES', 'consignee_name' => 'BETA SUPPLIES', 'consignee_address' => 'Testville', 'service_type' => 'store',
                'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 100]]];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $admin);
            $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
            ConsignmentNoteResource::runAssignAndSubsheets($csn->fresh(), ['lorry_id' => $lorry->id, 'operating_date' => $date], notify: false);

            return $csn->fresh();
        };

        // on the lorry with no code: the lorry's own job; then the code is given - the same job, now the code's
        $first = $make();
        $own = $first->deliveryOrder()->firstOrFail()->jobSheet;
        $this->assertFalse($own->isTransfer());
        $number = $own->number;

        app(ChangeCsnTransferCode::class)->execute($first->fresh(), $zj, $admin);
        $this->assertCount(1, $jobsOf());
        $job = $first->fresh()->deliveryOrder()->firstOrFail()->jobSheet;
        $this->assertSame($own->id, $job->id);
        $this->assertSame($number.'ZJ', $job->number);
        $this->assertTrue($job->isTransfer());

        // a lorry's own job with two CSNs keeps its number: the one given a code goes to the code's job beside it
        $second = $make();
        $third = $make();
        $shared = $second->fresh()->deliveryOrder()->firstOrFail()->jobSheet;
        $this->assertSame($shared->id, $third->fresh()->deliveryOrder()->firstOrFail()->jobSheet->id);
        $this->assertFalse($shared->isTransfer());

        app(ChangeCsnTransferCode::class)->execute($third->fresh(), $zj, $admin);
        $this->assertFalse($shared->fresh()->isTransfer());
        $this->assertSame($job->id, $third->fresh()->deliveryOrder()->firstOrFail()->jobSheet->id);
        $this->assertCount(2, $jobsOf());
    }
}
