<?php

namespace App\Domains\Delivery\Actions;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Delivery\Models\FailedDelivery;
use App\Enums\DeliveryOrderStatus;
use App\Models\User;
use InvalidArgumentException;

/**
 * The goods of a failed delivery are back at the warehouse (client, 6 Dec 2026): the admin scans or types the CSN
 * number; the warehouse, who received them and the time are recorded. The delivery then waits for a lorry
 * ("At warehouse - waiting for a lorry") until it is reassigned.
 */
class ReceiveFailedDeliveryAtWarehouse
{
    public function execute(FailedDelivery $failed, User $actor, ?string $location = null): FailedDelivery
    {
        $failed->loadMissing('deliveryOrder.sourceBranch');

        if ($failed->replacement_do_id || $failed->deliveryOrder?->status !== DeliveryOrderStatus::Failed) {
            throw new InvalidArgumentException('This failed delivery was already reassigned to a lorry.');
        }

        if ($failed->received_at) {
            throw new InvalidArgumentException('Already received at '.($failed->received_location ?: 'the warehouse').' on '.$failed->received_at->format('d/m/Y H:i').'.');
        }

        $failed->update([
            'received_at' => now(),
            'received_by' => $actor->id,
            'received_location' => $location ?: static::warehouseOf($actor, $failed),
        ]);

        activity()->performedOn($failed)->causedBy($actor)->log('Failed delivery received at the warehouse');

        return $failed->fresh();
    }

    /** A scan by mistake: the goods are not back after all. */
    public function undo(FailedDelivery $failed, User $actor): FailedDelivery
    {
        if ($failed->replacement_do_id) {
            throw new InvalidArgumentException('This failed delivery was already reassigned to a lorry.');
        }

        $failed->update(['received_at' => null, 'received_by' => null, 'received_location' => null]);

        activity()->performedOn($failed)->causedBy($actor)->log('Failed delivery marked as not received at the warehouse');

        return $failed->fresh();
    }

    /** The failed delivery of a CSN that still waits for a lorry (the newest), if any. */
    public static function openFor(ConsignmentNote $csn): ?FailedDelivery
    {
        return FailedDelivery::query()
            ->whereNull('replacement_do_id')
            ->whereHas('deliveryOrder', fn ($do) => $do
                ->where('consignment_note_id', $csn->id)
                ->where('status', DeliveryOrderStatus::Failed->value))
            ->latest('failed_at')
            ->first();
    }

    /** The warehouse: the branch the staff works at, else the delivery's own company. */
    private static function warehouseOf(User $actor, FailedDelivery $failed): string
    {
        $branch = $actor->sa_location_id ? \App\Domains\MasterData\Models\SaLocation::query()->find($actor->sa_location_id) : null;

        return (string) ($branch?->name ?: $failed->deliveryOrder?->sourceBranch?->name ?: 'Warehouse');
    }
}
