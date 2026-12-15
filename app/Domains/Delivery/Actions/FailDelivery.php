<?php

namespace App\Domains\Delivery\Actions;

use App\Domains\Delivery\Models\FailedDelivery;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\MasterData\Models\Driver;
use App\Enums\DeliveryOrderStatus;
use App\Enums\JobSheetStatus;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The driver reports that a delivery could not be made. Nothing else happens by itself (client, 16 Dec 2026): no
 * reassignment, no Sub Job Sheet. The delivery stays the driver's - they can deliver it on a later day (CompleteDelivery
 * takes a failed delivery; the driver's jobs of a day show it, JobSheetController), fail it again, or raise a Break-Bulk
 * for another lorry (CreateBreakBulk). Admin's own ways stay: Receive at warehouse and Reassign on Failed Delivery.
 */
class FailDelivery
{
    public function execute(DeliveryOrder $do, Driver $driver, array $data): FailedDelivery
    {
        if (! empty($data['client_uuid'])) {
            $existing = FailedDelivery::query()->where('client_uuid', $data['client_uuid'])->first();
            if ($existing) {
                return $existing;
            }
        }

        if ($do->status === DeliveryOrderStatus::Delivered) {
            throw new InvalidArgumentException('Cannot fail a delivered order.');
        }

        // failed before and tried again (client, 16 Dec 2026): the same record takes the new attempt, the earlier one
        // is kept in its remarks. Not once the goods are back at the warehouse or sent out on another lorry
        if ($do->status === DeliveryOrderStatus::Failed && ($earlier = FailedDelivery::query()->where('delivery_order_id', $do->id)->latest('id')->first())) {
            if ($earlier->received_at || $earlier->replacement_do_id) {
                throw new InvalidArgumentException('This failed delivery is already back at the warehouse or reassigned.');
            }

            $earlier->update([
                'reason' => $data['reason'],
                'remarks' => trim(($data['remarks'] ?? '')."\nEarlier attempt ".$earlier->failed_at?->format('d/m/Y H:i').': '.$earlier->reason.($earlier->remarks ? ' · '.$earlier->remarks : '')),
                'photo_paths' => $data['photo_paths'] ?? $earlier->photo_paths,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'client_uuid' => $data['client_uuid'] ?? $earlier->client_uuid,
                'failed_at' => $data['failed_at'] ?? now(),
                'synced_at' => now(),
            ]);
            $do->update(['failed_at' => $earlier->failed_at]);

            return $earlier->fresh();
        }

        return DB::transaction(function () use ($do, $driver, $data) {
            $failed = FailedDelivery::query()->create([
                'delivery_order_id' => $do->id,
                'driver_id' => $driver->id,
                'lorry_id' => $do->lorry_id,
                'job_sheet_id' => $do->job_sheet_id,
                'reason' => $data['reason'],
                'remarks' => $data['remarks'] ?? null,
                'photo_paths' => $data['photo_paths'] ?? null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'client_uuid' => $data['client_uuid'] ?? null,
                'failed_at' => $data['failed_at'] ?? now(),
                'synced_at' => now(),
            ]);

            $do->update([
                'status' => DeliveryOrderStatus::Failed,
                'failed_at' => $failed->failed_at,
            ]);

            $jobSheet = $do->jobSheet;
            if ($jobSheet && ! $jobSheet->deliveryOrders()
                ->whereNotIn('status', [
                    DeliveryOrderStatus::Delivered->value,
                    DeliveryOrderStatus::Failed->value,
                    DeliveryOrderStatus::Cancelled->value,
                ])->exists()) {
                $jobSheet->update(['status' => JobSheetStatus::Completed, 'completed_at' => now()]);
            }

            return $failed;
        });
    }
}
