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
}
