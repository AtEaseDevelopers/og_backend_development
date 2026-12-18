<?php

namespace App\Support;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Delivery\Models\FailedDelivery;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\Dispatch\Models\Subsheet;
use App\Enums\CsnStatus;
use App\Enums\DeliveryOrderStatus;

/**
 * Section P: what a customer (portal) or consignee (public tracking link) sees of a consignment: its progress
 * from approval to completion, and each delivery order with its proof of delivery or failure details.
 */
class PortalDeliveryView
{
    public const RELATIONS = [
        'quotation:id,number,portal_enquiry_id,confirmed_at,created_at', 'quotation.portalEnquiry:id,order_number',
        'deliveryOrders.lorry', 'deliveryOrders.driver', 'deliveryOrders.subsheet',
        'deliveryOrders.proofOfDelivery', 'deliveryOrders.failedDelivery',
    ];

    /**
     * The steps of a consignment, in order (user, 3 Dec 2026: as a shopping site shows an order - every step, the one
     * it is on, and what happened at each): done = reached, current = where it is now, detail = a line about it, at =
     * when. A delivery that failed ends on a red "Delivery failed" with its reason.
     *
     * @return list<array{key: string, label: string, done: bool, current: bool, failed: bool, at: ?string, detail: ?string}>
     */
    public function timeline(ConsignmentNote $csn): array
    {
        $dos = $csn->deliveryOrders;
        $main = $dos->first(fn (DeliveryOrder $do) => ! $do->parent_do_id && ! $do->subsheet_id);
        $status = $csn->status instanceof CsnStatus ? $csn->status : CsnStatus::tryFrom((string) $csn->status);
        $delivered = $status === CsnStatus::Delivered || $main?->status === DeliveryOrderStatus::Delivered;
        $failed = ! $delivered && $main?->status === DeliveryOrderStatus::Failed;
        $moving = $delivered || $status === CsnStatus::InTransit
            || $dos->contains(fn (DeliveryOrder $do) => in_array($do->status, [DeliveryOrderStatus::InTransit, DeliveryOrderStatus::Delivered, DeliveryOrderStatus::Failed], true));
        $assigned = $moving || $status === CsnStatus::Assigned || $main?->lorry_id;
        $pod = $main?->proofOfDelivery;
        // the driver's and the attendant's phone too, to call from here (client, 17 Dec 2026)
        $person = fn (?string $role, $name, $phone) => filled($name) ? $role.' '.trim((string) $name).(filled($phone) ? ' ('.trim((string) $phone).')' : '') : null;
        $lorry = collect([
            $main?->lorry?->registration_no,
            $person('Driver', $main?->driver?->name, $main?->driver?->phone),
            $person('Attendant', $main?->driver?->attendant_name, $main?->driver?->attendant_phone),
        ])->filter()->implode(' · ');

        $steps = [
            ['key' => 'order', 'label' => 'Order confirmed', 'done' => true, 'at' => $this->fmt($csn->quotation?->confirmed_at ?? $csn->quotation?->created_at),
                'detail' => $csn->quotation ? 'Order '.$csn->quotation->orderNumber().' was confirmed.' : 'Your order was confirmed.'],
            ['key' => 'issued', 'label' => 'Consignment ready', 'done' => true, 'at' => $this->fmt($csn->issued_at ?? $csn->created_at),
                'detail' => 'Consignment note '.$csn->number.' was issued.'],
            ['key' => 'assigned', 'label' => 'Lorry assigned', 'done' => (bool) $assigned, 'at' => $assigned ? $this->fmt($main?->created_at) : null,
                'detail' => $assigned ? ($lorry !== '' ? 'Assigned to '.$lorry.'.' : 'A lorry was assigned.') : 'A lorry will be assigned to this consignment.'],
            ['key' => 'transit', 'label' => 'On the way', 'done' => $moving, 'at' => null,
                'detail' => $moving ? 'The goods are with the driver, on the way to the receiver.' : 'The driver will set off with the goods.'],
            $failed
                ? ['key' => 'failed', 'label' => 'Delivery failed', 'done' => true, 'failed' => true, 'at' => $this->fmt($main?->failedDelivery?->failed_at ?? $main?->failed_at),
                    'detail' => collect([FailedDelivery::REASONS[$main?->failedDelivery?->reason] ?? $main?->failedDelivery?->reason, $main?->failedDelivery?->remarks])->filter()->implode(' · ') ?: 'The delivery could not be completed. O&G will arrange it again.']
                : ['key' => 'delivered', 'label' => 'Delivered', 'done' => $delivered, 'at' => $delivered ? $this->fmt($pod?->delivered_at ?? $main?->delivered_at) : null,
                    'detail' => $delivered ? ($pod?->recipient_name ? 'Received by '.$pod->recipient_name.'.' : 'The goods were delivered.') : 'The goods will be handed to the receiver.'],
        ];

        // the step it is on now: the last one reached
        $current = collect($steps)->keys()->last(fn (int $n) => $steps[$n]['done']);

        return array_map(fn (array $step, int $n) => $step + ['failed' => false, 'current' => $n === $current], $steps, array_keys($steps));
    }

    /** @return list<array<string, mixed>> */
    public function deliveryOrders(ConsignmentNote $csn, bool $withTrackingLinks = true): array
    {
        return $csn->deliveryOrders
            ->sortBy(fn (DeliveryOrder $do) => [$do->subsheet_id || $do->parent_do_id ? 1 : 0, $do->id])
            ->values()
            ->map(fn (DeliveryOrder $do) => $this->deliveryOrder($do, $withTrackingLinks))
            ->all();
    }

    /** @return array<string, mixed> */
    public function deliveryOrder(DeliveryOrder $do, bool $withTrackingLink = true): array
    {
        $status = $do->status instanceof DeliveryOrderStatus ? $do->status : DeliveryOrderStatus::tryFrom((string) $do->status);
        $pod = $do->proofOfDelivery;
        $failed = $do->failedDelivery;
        $trackingUrl = $withTrackingLink && $do->tracking_token ? route('tracking.show', $do->tracking_token) : null;

        return [
            'id' => $do->id,
            'number' => $do->number,
            'kind' => match (true) {
                (bool) $do->subsheet_id => (Subsheet::TYPES[$do->subsheet?->task_type] ?? 'Subsheet').' leg',
                (bool) $do->is_duplicate => 'Re-delivery',
                (bool) $do->parent_do_id => 'Additional leg',
                default => 'Main delivery',
            },
            'status' => $status?->getLabel() ?? ucfirst((string) $do->status),
            'tone' => match ($status) {
                DeliveryOrderStatus::Delivered => 'green',
                DeliveryOrderStatus::Failed, DeliveryOrderStatus::Cancelled => 'red',
                DeliveryOrderStatus::InTransit => 'amber',
                default => 'blue',
            },
            'lorry' => $do->lorry?->registration_no,
            'driver' => $do->driver?->name,
            // the driver's own number, for the receiver to call (user, 3 Dec 2026)
            'driver_phone' => filled($do->driver?->phone) ? trim((string) $do->driver->phone) : null,
            // the attendant who goes with the driver, as the admin's CSN page shows them (user, 3 Dec 2026)
            'attendant' => filled($do->driver?->attendant_name) ? trim((string) $do->driver->attendant_name) : null,
            'attendant_phone' => filled($do->driver?->attendant_phone) ? trim((string) $do->driver->attendant_phone) : null,
            'pod' => $pod ? [
                'recipient' => $pod->recipient_name,
                'delivered_at' => $this->fmt($pod->delivered_at),
                'remarks' => $pod->remarks,
                'photos' => collect($pod->photo_paths ?? [])->map(fn ($p) => DriverTaskPayload::url($p))->filter()->values()->all(),
                'signature' => DriverTaskPayload::url($pod->signature_path),
                'document' => DriverTaskPayload::url($pod->pod_document_path),
            ] : null,
            'failure' => $failed ? [
                'reason' => FailedDelivery::REASONS[$failed->reason] ?? $failed->reason,
                'remarks' => $failed->remarks,
                'failed_at' => $this->fmt($failed->failed_at ?? $do->failed_at),
                'photos' => collect($failed->photo_paths ?? [])->map(fn ($p) => DriverTaskPayload::url($p))->filter()->values()->all(),
            ] : null,
            'tracking_url' => $trackingUrl,
            'qr' => $trackingUrl ? QrCodeImage::dataUri($trackingUrl, 4) : null,
        ];
    }

    private function fmt($date): ?string
    {
        return $date ? $date->timezone(config('app.timezone'))->format('d M Y, H:i') : null;
    }
}
