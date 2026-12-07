<?php

namespace App\Domains\Delivery\Models;

use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\MasterData\Models\Driver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FailedDelivery extends Model
{
    /** Predefined failure reasons offered in the driver app; "other" requires remarks. */
    public const REASONS = [
        'consignee_unavailable' => 'Consignee not available',
        'premises_closed' => 'Premises closed',
        'wrong_address' => 'Wrong / incomplete address',
        'refused' => 'Consignee refused delivery',
        'cod_not_ready' => 'COD payment not ready',
        'damaged_goods' => 'Goods damaged',
        'access_restricted' => 'No access to site',
        'reschedule_requested' => 'Customer requested reschedule',
        'vehicle_issue' => 'Vehicle breakdown / issue',
        'other' => 'Other',
    ];

    protected $fillable = [
        'delivery_order_id', 'driver_id', 'reason', 'remarks', 'photo_paths',
        'latitude', 'longitude', 'reassignment_option', 'replacement_do_id',
        'client_uuid', 'failed_at', 'synced_at',
        // the lorry and job that failed, the goods back at the warehouse, and who sent them out again (client, 6 Dec 2026)
        'lorry_id', 'job_sheet_id', 'received_at', 'received_by', 'received_location', 'reassigned_at', 'reassigned_by',
    ];

    protected function casts(): array
    {
        return [
            'photo_paths' => 'array',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'failed_at' => 'datetime',
            'synced_at' => 'datetime',
            'received_at' => 'datetime',
            'reassigned_at' => 'datetime',
        ];
    }

    public function deliveryOrder(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    /** The lorry that failed the delivery (the delivery itself moves to the new lorry on a reassignment). */
    public function lorry(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\MasterData\Models\Lorry::class);
    }

    public function jobSheet(): BelongsTo
    {
        return $this->belongsTo(\App\Domains\Dispatch\Models\JobSheet::class);
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'received_by');
    }

    public function reassigner(): BelongsTo
    {
        return $this->belongsTo(\App\Models\User::class, 'reassigned_by');
    }

    /** Back at the warehouse and not on a lorry again yet. */
    public function isWaitingAtWarehouse(): bool
    {
        return $this->received_at !== null && blank($this->replacement_do_id);
    }

    /** Failed, then 'At warehouse - waiting for a lorry' once the goods are scanned back, then Reassigned. */
    public function statusLabel(): string
    {
        return match (true) {
            filled($this->replacement_do_id) => 'Reassigned',
            $this->received_at !== null => 'At warehouse · waiting for a lorry',
            default => 'Failed',
        };
    }

    public function replacementDeliveryOrder(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class, 'replacement_do_id');
    }
}
