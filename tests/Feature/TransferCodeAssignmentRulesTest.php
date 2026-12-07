<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Actions\ChangeCsnTransferCode;
use App\Domains\Dispatch\Actions\CreateSubsheet;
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
use InvalidArgumentException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * The transfer code rules of 8 Dec 2026 (client): a code ticked "Auto create subsheet" makes its subsheet when the
 * CSN is put on a lorry; a subsheet has no job until it is on a lorry; a CSN whose code changes (J to O) moves to the
 * job of the new code, the old job is kept and says it has nothing left; an admin reassigns to another lorry with a
 * new code in one step; a user bound to one code has no transfer code field.
 */
class TransferCodeAssignmentRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_transfer_code_rules(): void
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

        // code ZJ makes its subsheet by itself, code ZO does not
        $zj = TransferCode::query()->create(['code' => 'ZJ', 'name' => 'Test ZJ', 'type' => 'transfer', 'is_active' => true, 'auto_subsheet' => true]);
        $zo = TransferCode::query()->create(['code' => 'ZO', 'name' => 'Test ZO', 'type' => 'transfer', 'is_active' => true]);
        $this->assertFalse((bool) $zo->fresh()->auto_subsheet);

        [$lorryA, $lorryB] = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->take(2)->get()->all();
        $drivers = Driver::query()->where('is_active', true)->take(2)->get();
        $lorryA->update(['default_driver_id' => $drivers[0]->id]);
        $lorryB->update(['default_driver_id' => $drivers[1]->id]);

        // a CSN, with a transfer code or none, on lorry A or waiting
        $csn = function (?TransferCode $code = null, bool $assign = true) use ($customer, $sales, $admin, $kl, $company, $lorryA): ConsignmentNote {
            $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 100]]];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $admin);
            $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
            $csn->forceFill(['transfer_code_id' => $code?->id])->saveQuietly();

            if ($assign) {
                ConsignmentNoteResource::runAssignAndSubsheets($csn->fresh(), ['lorry_id' => $lorryA->id], notify: false);
            }

            return $csn->fresh();
        };
        $job = fn (ConsignmentNote $csn): JobSheet => $csn->fresh()->deliveryOrder()->firstOrFail()->jobSheet;

        // 1. on a lorry with a ticked code: one subsheet of the code, without a lorry and without a job
        $a = $csn($zj);
        $jobJ = $job($a);
        $this->assertSame('ZJ', $jobJ->transfer_code);
        $this->assertSame((int) $lorryA->id, (int) $jobJ->lorry_id);
        $this->assertCount(1, $a->subsheets);
        $auto = $a->subsheets->first();
        $this->assertSame('ZJ', $auto->transfer_code);
        $this->assertSame('transfer', $auto->task_type);
        $this->assertNull($auto->delivery_order_id);
        $this->assertNull($auto->job_sheet_id);
        // ... not made twice
        $this->assertNull(app(CreateSubsheet::class)->autoFor($a->fresh()));

        // a code that is not ticked, and no code: no subsheet
        $b = $csn($zo);
        $this->assertSame('ZO', $job($b)->transfer_code);
        $this->assertCount(0, $b->subsheets);
        $this->assertCount(0, $csn()->subsheets);

        // 2. a subsheet made by hand has no job either; assigned to lorry B it is on that lorry's job of the code
        $hand = app(CreateSubsheet::class)->forCsn($b->fresh(), ['transfer_code' => 'ZO', 'task_type' => 'transfer']);
        $this->assertNull($hand->job_sheet_id);
        $jobsBefore = JobSheet::query()->count();
        app(CreateSubsheet::class)->assignToLorry($hand, $lorryB);
        $legJob = $hand->fresh()->deliveryOrder->jobSheet;
        $this->assertSame('ZO', $legJob->transfer_code);
        $this->assertSame((int) $lorryB->id, (int) $legJob->lorry_id);
        $this->assertTrue($legJob->isTransfer());
        $this->assertGreaterThan($jobsBefore, JobSheet::query()->count());

        // 3. the code of a CSN on a lorry changes ZJ -> ZO: it is on the lorry's ZO job, its waiting subsheet follows
        $this->assertTrue(app(ChangeCsnTransferCode::class)->execute($a->fresh(), $zo, $admin));
        $a = $a->fresh();
        $this->assertSame((int) $zo->id, (int) $a->transfer_code_id);
        $jobO = $job($a);
        $this->assertSame('ZO', $jobO->transfer_code);
        $this->assertSame((int) $lorryA->id, (int) $jobO->lorry_id);
        $this->assertNotSame((int) $jobJ->id, (int) $jobO->id);
        $this->assertSame(1, $jobO->tasks()->where('delivery_order_id', $a->deliveryOrder->id)->count());
        $this->assertSame('ZO', $auto->fresh()->transfer_code);
        $this->assertSame($a->number.'ZO', $auto->fresh()->number);
        // ... the old job is kept, says it has nothing left, and the user removes it
        $jobJ = $jobJ->fresh();
        $this->assertNotNull($jobJ);
        $this->assertTrue($jobJ->hasNothingLeft());
        $this->assertFalse($jobO->hasNothingLeft());
        // ... on the CSN's audit log
        $log = Activity::query()->where('subject_type', $a->getMorphClass())->where('subject_id', $a->id)->where('description', 'like', 'Transfer code ZJ → ZO%')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('job '.$jobJ->number.' → '.$jobO->number, $log->description);
        $this->assertSame((int) $admin->id, (int) $log->causer_id);
        // ... the same code again changes nothing
        $this->assertFalse(app(ChangeCsnTransferCode::class)->execute($a->fresh(), $zo, $admin));

        // a job with a delivery on it is not removed; the empty one is
        try {
            app(ChangeCsnTransferCode::class)->removeEmptyJob($jobO);
            $this->fail('A job with a delivery was removed.');
        } catch (InvalidArgumentException) {
        }
        app(ChangeCsnTransferCode::class)->removeEmptyJob($jobJ);
        $this->assertNull(JobSheet::query()->find($jobJ->id));

        // 4. a subsheet of the old code already on a lorry stops the change
        $c = $csn($zj);
        app(CreateSubsheet::class)->assignToLorry($c->subsheets->first(), $lorryB);

        try {
            app(ChangeCsnTransferCode::class)->execute($c->fresh(), $zo, $admin);
            $this->fail('The code changed with its subsheet on a lorry.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('already on a lorry', $e->getMessage());
        }
        $this->assertSame((int) $zj->id, (int) $c->fresh()->transfer_code_id);

        // 5. the admin reassigns to lorry B with a new code in one step (Assign to lorry): the CSN is on lorry B's
        // job of the new code, no job of the new code is left behind on lorry A
        $d = $csn($zo);
        $oldJob = $job($d);
        $zoJobsOnA = JobSheet::query()->where('lorry_id', $lorryA->id)->where('transfer_code', 'ZJ')->count();
        [$csns, $legs] = ConsignmentNoteResource::withTransferCode(collect([$d]), 'ZJ', (int) $lorryB->id);
        ConsignmentNoteResource::assignSelection($csns, $legs, ['lorry_id' => $lorryB->id]);
        $d = $d->fresh();
        $this->assertSame((int) $zj->id, (int) $d->transfer_code_id);
        $this->assertSame((int) $lorryB->id, (int) $d->deliveryOrder->lorry_id);
        $this->assertSame('ZJ', $job($d)->transfer_code);
        $this->assertSame((int) $lorryB->id, (int) $job($d)->lorry_id);
        $this->assertSame($zoJobsOnA, JobSheet::query()->where('lorry_id', $lorryA->id)->where('transfer_code', 'ZJ')->count());
        $this->assertNotNull($oldJob->fresh());
        // ... the new code is ticked: its subsheet was made
        $this->assertSame(1, $d->subsheets()->where('transfer_code', 'ZJ')->count());

        // the same lorry, only a new code: moved to the job of that code, and counted as done
        $e = $csn($zo);
        [$csns] = ConsignmentNoteResource::withTransferCode(collect([$e]), 'ZJ', (int) $lorryA->id);
        $this->assertSame('ZJ', $job($e)->transfer_code);
        $this->assertSame((int) $lorryA->id, (int) $job($e)->lorry_id);

        // 6. a user bound to one code: no field, their code goes on a CSN without one, never over another code
        $staff = User::factory()->create(['sa_location_id' => $at->id]);
        $staff->assignRole('salesperson');
        $zj->staff()->attach($staff->id);
        $free = $csn(null, false);
        $other = $csn($zo, false);
        $this->assertNull(ConsignmentNoteResource::boundTransferCode());

        $this->actingAs($staff, 'web');
        $this->assertSame('ZJ', ConsignmentNoteResource::boundTransferCode());
        $this->assertSame(['ZJ'], array_keys(ConsignmentNoteResource::transferCodeOptions('transfer')));
        $this->assertSame('ZJ', ConsignmentNoteResource::withBoundCode([])['transfer_code']);
        ConsignmentNoteResource::withTransferCode(collect([$free, $other]), null);
        $this->assertSame((int) $zj->id, (int) $free->fresh()->transfer_code_id);
        $this->assertSame((int) $zo->id, (int) $other->fresh()->transfer_code_id);
    }
}
