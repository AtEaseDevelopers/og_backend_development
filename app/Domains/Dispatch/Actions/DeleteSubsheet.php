<?php

namespace App\Domains\Dispatch\Actions;

use App\Domains\Dispatch\Models\ProfitSharingTransaction;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\Dispatch\Models\JobSheetTask;
use App\Domains\Dispatch\Models\Subsheet;
use App\Enums\DeliveryOrderStatus;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Delete a subsheet made by mistake (client, 17 Dec 2026). A subsheet on a lorry goes with its own delivery order, job
 * sheet task and pending profit sharing. Not once its leg has started or anything was recorded against it.
 */
class DeleteSubsheet
{
    /** What was recorded against the leg: any of it keeps the subsheet. */
    private const RECORDS = [
        'proof_of_deliveries' => 'a proof of delivery',
        'failed_deliveries' => 'a failed delivery',
        'driver_task_proofs' => 'a driver proof',
        'payments' => 'a payment',
        'commission_line_items' => 'a commission line',
    ];

    /** Why it cannot be deleted; null when it can. */
    public static function blocked(Subsheet $subsheet): ?string
    {
        $do = $subsheet->delivery_order_id ? DeliveryOrder::query()->withoutGlobalScopes()->find($subsheet->delivery_order_id) : null;

        if (! $do) {
            return null;
        }

        $status = $do->status instanceof DeliveryOrderStatus ? $do->status : DeliveryOrderStatus::tryFrom((string) $do->status);

        if (in_array($status, [DeliveryOrderStatus::InTransit, DeliveryOrderStatus::Delivered, DeliveryOrderStatus::Failed], true)) {
            return 'Its lorry has already started or finished this leg ('.str_replace('_', ' ', $status->value).').';
        }

        foreach (self::RECORDS as $table => $what) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'delivery_order_id') && DB::table($table)->where('delivery_order_id', $do->id)->exists()) {
                return 'It already has '.$what.'.';
            }
        }

        return null;
    }

    public function execute(Subsheet $subsheet, User $actor): void
    {
        if ($reason = static::blocked($subsheet)) {
            throw new InvalidArgumentException('Subsheet '.$subsheet->number.' cannot be deleted. '.$reason);
        }

        DB::transaction(function () use ($subsheet, $actor): void {
            $csn = $subsheet->consignmentNote;
            $do = $subsheet->delivery_order_id ? DeliveryOrder::query()->withoutGlobalScopes()->find($subsheet->delivery_order_id) : null;

            if ($do) {
                ProfitSharingTransaction::query()->where('delivery_order_id', $do->id)->delete();
                JobSheetTask::query()->where('delivery_order_id', $do->id)->delete();

                // the CSN no longer lists the leg's delivery order
                if ($csn && is_array($csn->other_do_numbers)) {
                    $csn->update(['other_do_numbers' => array_values(array_filter($csn->other_do_numbers, fn ($n) => $n !== $do->number)) ?: null]);
                }

                $subsheet->forceFill(['delivery_order_id' => null, 'profit_sharing_transaction_id' => null])->saveQuietly();
                $do->forceFill(['subsheet_id' => null])->saveQuietly();
                $do->delete();
            }

            if ($csn) {
                activity()->performedOn($csn)->causedBy($actor)->log('Subsheet '.$subsheet->number.' deleted');
            }

            $subsheet->delete();
        });
    }
}
