<?php

namespace Tests\Feature;

use App\Domains\Commission\Actions\GenerateCommissionBatch;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Delivery\Actions\RecordReturnedCsn;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\MasterData\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A returned CSN pays its driver even while its delivery order is still "assigned" (no driver app yet), and an order
 * with no driver pays its lorry's default driver.
 */
class CommissionBatchReturnedCsnTest extends TestCase
{
    use RefreshDatabase;

    public function test_returned_csn_pays_even_when_its_order_is_still_assigned(): void
    {
        $this->seed();

        $admin = User::query()->firstOrFail();
        $branch = Branch::query()->where('code', 'KL')->firstOrFail();

        // a KL order still "assigned", whose own driver is not the lorry's default driver (drivers change lorries)
        $do = DeliveryOrder::query()->where('status', 'assigned')
            ->whereHas('consignmentNote', fn ($q) => $q->where('source_branch_id', $branch->id))
            ->whereHas('lorry', fn ($q) => $q->whereNotNull('default_driver_id'))
            ->firstOrFail();
        $other = \App\Domains\MasterData\Models\Driver::query()->whereKeyNot($do->lorry->default_driver_id)->firstOrFail();
        $do->update(['driver_id' => $other->id]);
        $csn = ConsignmentNote::query()->findOrFail($do->consignment_note_id);

        app(RecordReturnedCsn::class)->execute($csn, ['returned_at' => now()], $admin);

        $batch = app(GenerateCommissionBatch::class)->execute($branch, now()->format('Y-m'), $admin);

        $line = $batch->slips->flatMap->lines->firstWhere('consignment_note_id', $csn->id);
        $this->assertNotNull($line, 'the returned CSN has a commission line');
        $this->assertSame((int) $do->lorry->default_driver_id, (int) $line->driver_id);
        $this->assertGreaterThan(0, (float) $line->amount);

        // Commission by lorry as PDFs (client, 8 Dec 2026): one per lorry, only the lorries asked for
        $lorryIds = $batch->slips->flatMap->lines->where('is_hidden', false)->pluck('lorry_id')->filter()->unique()->values();
        $all = \App\Http\Controllers\Admin\CommissionLorryPdfController::build($batch);
        $this->assertCount($lorryIds->count(), $all);
        $one = \App\Http\Controllers\Admin\CommissionLorryPdfController::build($batch, [(int) $line->lorry_id]);
        $this->assertCount(1, $one);
        $this->assertStringStartsWith('%PDF', reset($one));
        $this->assertStringContainsString(preg_replace('/[^A-Za-z0-9]+/', '', $do->lorry->registration_no), array_key_first($one));
    }
    /**
     * A pickup subsheet without a commission amount is not a row of the batch (client, 17 Dec 2026: the lorry picked
     * up and delivered the order itself; the batch listed a RM 0.00 pickup row beside the main job).
     */
    public function test_a_pickup_without_a_commission_amount_is_not_listed(): void
    {
        $this->seed();

        $admin = User::query()->firstOrFail();
        $branch = Branch::query()->where('code', 'KL')->firstOrFail();
        $do = DeliveryOrder::query()->where('status', 'assigned')
            ->whereHas('consignmentNote', fn ($q) => $q->where('source_branch_id', $branch->id))
            ->whereHas('lorry', fn ($q) => $q->whereNotNull('default_driver_id'))
            ->firstOrFail();
        $csn = ConsignmentNote::query()->findOrFail($do->consignment_note_id);

        // the same lorry also picks the goods up: a pickup subsheet on it, no commission amount
        $subsheets = app(\App\Domains\Dispatch\Actions\CreateSubsheet::class);
        $pickup = $subsheets->assignToLorry($subsheets->forCsn($csn, ['task_type' => 'incoming_psi']), $do->lorry);

        app(RecordReturnedCsn::class)->execute($csn, ['returned_at' => now()], $admin);
        $batch = app(GenerateCommissionBatch::class)->execute($branch, now()->format('Y-m'), $admin);

        $lines = $batch->slips->flatMap->lines->where('consignment_note_id', $csn->id);
        $hidden = $lines->firstWhere('delivery_order_id', $pickup->fresh()->delivery_order_id);

        $this->assertNotNull($hidden, 'the pickup leg has a line');
        $this->assertTrue((bool) $hidden->is_hidden);
        $this->assertSame(GenerateCommissionBatch::UNPAID_PICKUP, $hidden->hidden_reason);
        $this->assertSame(0.0, (float) $hidden->amount);
        // the main job is the only row of the CSN, with its commission
        $shown = $lines->where('is_hidden', false);
        $this->assertCount(1, $shown);
        $this->assertSame((int) $do->id, (int) $shown->first()->delivery_order_id);
        $this->assertGreaterThan(0, (float) $shown->first()->amount);
    }

    /**
     * The commission pages by job (client, 23 Dec 2026): the batch lists each lorry with its Expenses (the additional
     * charges), PSO, PSI and Total cost - no CSNs, Commission rule or Company column; the lorry page has one row per
     * job, whose commission is shared over the job's CSNs; the job page shows the customer's DO number.
     */
    public function test_the_lorry_page_lists_jobs_with_their_expenses(): void
    {
        $this->seed();

        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $branch = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = \App\Domains\MasterData\Models\Company::query()->where('branch_id', $branch->id)->firstOrFail();
        $this->actingAs($admin, 'web');
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        \Filament\Facades\Filament::setTenant($company);

        $do = DeliveryOrder::query()->where('status', 'assigned')->whereNotNull('job_sheet_id')
            ->whereHas('consignmentNote', fn ($q) => $q->where('source_branch_id', $branch->id))
            ->whereHas('lorry', fn ($q) => $q->whereNotNull('default_driver_id'))
            ->firstOrFail();
        $csn = ConsignmentNote::query()->findOrFail($do->consignment_note_id);
        $csn->update(['do_number' => 'DO-KL-SYSTEM-1', 'customer_do_number' => 'CUST-DO-77', 'other_do_numbers' => ['CUST-DO-78']]);
        $csn->lines()->create(['item_name' => 'Forklift', 'charge_type' => 'extra', 'quantity' => 1, 'unit_price' => 50, 'line_total' => 50]);
        $this->assertSame(50.0, $csn->fresh()->extraChargesTotal());

        app(RecordReturnedCsn::class)->execute($csn, ['returned_at' => now()], $admin);
        $batch = app(GenerateCommissionBatch::class)->execute($branch, now()->format('Y-m'), $admin);
        $lines = $batch->slips->flatMap->lines->where('is_hidden', false)->where('lorry_id', $do->lorry_id)
            ->filter(fn ($line) => (int) $line->deliveryOrder?->job_sheet_id === (int) $do->job_sheet_id)->values();
        $this->assertNotEmpty($lines);

        // the batch: the new columns, the old ones gone
        \Livewire\Livewire::test(\App\Filament\Resources\CommissionBatchResource\Pages\ViewCommissionBatch::class, ['record' => $batch->getKey()])
            // client, 31 Dec 2026: from Sales Amount on, the columns of the lorry's page
            ->assertSee('Sales Amount')->assertSee('Master Cost')->assertSee('PSO')->assertSee('PSI')->assertSee('Lorry Income')->assertSee('Cost Adjustment')
            ->assertDontSee('Expenses')->assertDontSee('Total cost')
            ->assertDontSee('Commission rule')->assertDontSee('Drivers (earned)');

        // the lorry: a row per job, not per CSN; a job's commission is shared over its lines
        $page = \Livewire\Livewire::test(\App\Filament\Resources\CommissionBatchResource\Pages\LorryCommission::class, ['record' => $batch->getKey(), 'lorry' => $do->lorry_id])
            ->assertSee($do->jobSheet->number)
            ->assertSee('Open the CSNs of this job')
            ->assertSeeHtml('cms-job-'.$do->job_sheet_id)
            ->assertDontSee($csn->number)
            ->call('setJobAmount', $lines->pluck('id')->all(), '99.99');
        $this->assertEqualsWithDelta(99.99, collect($page->get('amounts'))->only($lines->pluck('id')->map(fn ($id) => (string) $id)->all())->sum(fn ($v) => (float) $v), 0.001);

        // the lorry's page on paper (client, 28 Dec 2026): a Print button; the PDF has a row a job in the page's columns
        $page->assertSee('Print')->assertSeeHtml('/lorries/'.$do->lorry_id.'/print');
        $sheet = \App\Http\Controllers\Admin\CommissionLorrySheetPdfController::data($batch, (int) $do->lorry_id);
        $this->assertContains($do->jobSheet->number, array_column($sheet['rows'], 'job'));
        $html = view('pdf.commission-lorry-sheet', $sheet)->render();
        $this->assertStringContainsString('Adjustment', $html);
        // the client's layout of 30 Dec 2026: Sales Amount, Master Cost, Lorry Income, Cost Adjustment; no Total Cost
        foreach (['AC Amount', 'Sales Amount', 'Master Cost', 'Lorry Income', 'Cost Adjustment'] as $column) {
            $this->assertStringContainsString($column, $html);
            $page->assertSee($column);
        }
        $this->assertStringNotContainsString('Total Cost', $html);
        $page->assertDontSee('Total Cost');

        // the adjustment above: "25" % leaves 75% of the job's Lorry Income as its cost; a fixed amount is the cost
        $ids = $lines->pluck('id')->map(fn ($id) => (string) $id)->all();
        $figures = \App\Support\CommissionJobFigures::of(\App\Domains\Commission\Models\CommissionLineItem::query()->whereIn('id', $ids)->with(['deliveryOrder.jobSheet', 'consignmentNote.lines'])->get());
        $this->assertGreaterThan(0, $figures['income']);
        $this->assertEqualsWithDelta($figures['ac'] - $figures['expenses'], $figures['sales'], 0.001);
        $page->set('ticked', [$ids[0]])->set('adjustType', 'percent')->set('adjustValue', '25')->call('applyAdjustment');
        $this->assertEqualsWithDelta(ceil(round($figures['income'] * 0.75, 2)), collect($page->get('amounts'))->only($ids)->sum(fn ($v) => (float) $v), 0.011); // rounded up to the whole ringgit (client, 31 Dec 2026)
        $page->set('ticked', [$ids[0]])->set('adjustType', 'fixed')->set('adjustValue', '300')->call('applyAdjustment');
        $this->assertEqualsWithDelta(300, collect($page->get('amounts'))->only($ids)->sum(fn ($v) => (float) $v), 0.001);
        // a job of a transfer code: Master Cost is its Sales Amount x the code's main lorry %, and that is its Lorry Income
        $coded = \App\Support\CommissionJobFigures::of(collect([tap(clone $lines->first()->load(['deliveryOrder.jobSheet', 'consignmentNote.lines']), function ($line): void {
            \App\Domains\MasterData\Models\TransferCode::query()->firstOrCreate(['code' => 'ZM'], ['name' => 'Test ZM', 'type' => 'transfer', 'is_active' => true, 'main_lorry_percent' => 40, 'sub_lorry_percent' => 40, 'company_percent' => 20]);
            $line->deliveryOrder->jobSheet->transfer_code = 'ZM';
        })]));
        $this->assertEqualsWithDelta(ceil(round($coded['sales'] * 0.4, 2)), $coded['master'], 0.001);
        $this->assertSame($coded['master'], $coded['income']);
        $this->assertNull($figures['master']);
        // a code with a second set for a CSN of more than an amount: that set's main lorry %
        \App\Domains\MasterData\Models\TransferCode::query()->where('code', 'ZM')->update(['over_amount' => 0.5, 'over_main_lorry_percent' => 80, 'over_sub_lorry_percent' => 20]);
        \App\Support\CommissionJobFigures::flush();
        $over = \App\Support\CommissionJobFigures::of(collect([tap(clone $lines->first()->load(['deliveryOrder.jobSheet', 'consignmentNote.lines']), fn ($line) => $line->deliveryOrder->jobSheet->transfer_code = 'ZM')]));
        $this->assertEqualsWithDelta(ceil(round($over['sales'] * 0.8, 2)), $over['master'], 0.001);
        // a code without percentages (C, S): the agency's fee keyed in as a fixed amount is x 0.73, rounded up
        \App\Domains\MasterData\Models\TransferCode::query()->where('code', 'ZM')->update(['main_lorry_percent' => null, 'sub_lorry_percent' => null, 'over_amount' => null]);
        \App\Support\CommissionJobFigures::flush();
        $fee = \App\Support\CommissionJobFigures::of(collect([tap(clone $lines->first()->load(['deliveryOrder.jobSheet', 'consignmentNote.lines']), fn ($line) => $line->deliveryOrder->jobSheet->transfer_code = 'ZM')]));
        $this->assertNull($fee['master']);
        $this->assertSame(219.0, \App\Support\CommissionJobFigures::adjusted($fee, 'fixed', 300));
        $this->assertSame(74.0, \App\Support\CommissionJobFigures::adjusted($fee, 'fixed', 100.5));
        $this->assertSame(300.0, \App\Support\CommissionJobFigures::adjusted($figures, 'fixed', 300));
        $this->assertSame(608.0, \App\Domains\Commission\Actions\TransferCodeCommission::up(607.36));
        // the Items column: a unit that repeats the item, or is a product code, is not printed (client, 31 Dec 2026)
        $this->assertSame('1 20 FT LORRY', \App\Support\QuantityLabel::withItem(1, '20_FT_LORRY', '20 FT LORRY'));
        $this->assertSame('1 PALLET', \App\Support\QuantityLabel::withItem(1, 'Pallet', 'PALLET'));
        $this->assertSame('2 CTN Test Carton', \App\Support\QuantityLabel::withItem(2, 'ctn', 'Test Carton'));
        $this->assertSame('3 Test Carton', \App\Support\QuantityLabel::withItem(3, 'EXTRA_LONG_CARTON_40KG_60KG', 'Test Carton'));
        $this->assertSame('1.5 Test Carton', \App\Support\QuantityLabel::withItem(1.5, null, 'Test Carton'));
        $this->assertSame(292.0, \App\Domains\Commission\Actions\TransferCodeCommission::up(1000 * 0.4 * 0.73));
        $this->get(route('filament.admin.commission-batches.lorry.print', ['tenant' => $company, 'batch' => $batch->id, 'lorry' => $do->lorry_id]))
            ->assertOk()->assertHeader('content-type', 'application/pdf');

        // the job: its CSNs, with the customer's DO number
        \Livewire\Livewire::test(\App\Filament\Resources\CommissionBatchResource\Pages\JobSheetCommission::class, ['record' => $batch->getKey(), 'jobSheet' => $do->job_sheet_id])
            ->assertSee($csn->number)->assertSee('Sales Amount')->assertSee('Cost Adjustment')->assertSee('CUST-DO-77, CUST-DO-78')->assertDontSee('DO-KL-SYSTEM-1');
        // the number of a subsheet's delivery order, kept beside the customer's further DO numbers, is not shown either
        $csn->update(['other_do_numbers' => [...(array) $csn->other_do_numbers, $do->number]]);
        \Livewire\Livewire::test(\App\Filament\Resources\CommissionBatchResource\Pages\JobSheetCommission::class, ['record' => $batch->getKey(), 'jobSheet' => $do->job_sheet_id])
            ->assertSee('CUST-DO-77, CUST-DO-78')->assertDontSee('CUST-DO-78, '.$do->number);

        // the job's page: the CSN number opens the CSN's page; the Adjustment box works on the whole job (client,
        // 30 Dec 2026) and the adjustment made is a row of its own under the CSNs
        $first = $lines->first();
        $job = \Livewire\Livewire::test(\App\Filament\Resources\CommissionBatchResource\Pages\JobSheetCommission::class, ['record' => $batch->getKey(), 'jobSheet' => $do->job_sheet_id])
            ->assertSeeHtml('href="'.\App\Filament\Resources\ConsignmentNoteResource::getUrl('view', ['record' => $csn]).'"')
            ->assertSee('Adjustment')->assertSee('Lorry income')->assertDontSee('Apply to ticked rows')
            ->set('adjustType', 'fixed')->set('adjustValue', '10')
            ->call('applyAdjustment', true);
        $this->assertEqualsWithDelta(10, collect($job->get('amounts'))->only($ids)->sum(fn ($v) => (float) $v), 0.001);

        // Save keeps the amounts and generates no PO (client, 28 Dec 2026); the batch page's Generate PO does
        $job->assertSee('Save')->assertDontSee('generate PO')->call('save');
        $this->assertEqualsWithDelta(10, (float) \App\Domains\Commission\Models\CommissionLineItem::query()->whereIn('id', $ids)->sum('amount'), 0.001);
        $this->assertSame('draft', $first->slip->fresh()->status);
        \Livewire\Livewire::test(\App\Filament\Resources\CommissionBatchResource\Pages\ViewCommissionBatch::class, ['record' => $batch->getKey()])
            ->call('generateLorryPos', [$do->lorry_id]);
        $this->assertSame('generated', $first->slip->fresh()->status);
    }
}
