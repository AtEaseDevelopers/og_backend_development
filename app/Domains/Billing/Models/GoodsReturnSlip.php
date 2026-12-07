<?php

namespace App\Domains\Billing\Models;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Customer;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Goods given back to the customer (client, 6 Dec 2026): the items returned, why, when and who collects them; a
 * numbered slip the customer signs. The invoice is unchanged; a Credit Note is issued from the slip when the amount
 * changes.
 */
class GoodsReturnSlip extends Model
{
    use BelongsToCompany;

    public const REASONS = [
        'refused' => 'Consignee refused the goods',
        'damaged' => 'Goods damaged',
        'wrong_goods' => 'Wrong goods',
        'undeliverable' => 'Could not be delivered',
        'customer_request' => 'Customer asked for the goods back',
        'other' => 'Other',
    ];

    protected $fillable = [
        'number', 'company_id', 'source_branch_id', 'consignment_note_id', 'customer_id', 'return_date', 'reason',
        'collected_by', 'remarks', 'items', 'is_full', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'return_date' => 'date',
            'items' => 'array',
            'is_full' => 'boolean',
        ];
    }

    public function consignmentNote(): BelongsTo
    {
        return $this->belongsTo(ConsignmentNote::class);
    }

    public function sourceBranch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'source_branch_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function creditNote(): HasOne
    {
        return $this->hasOne(CreditNote::class);
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason] ?? (string) $this->reason;
    }

    /** "2 Carton Box, 1 Pallet Drum". */
    public function itemsSummary(): string
    {
        return collect($this->items ?? [])
            ->map(fn (array $item) => implode(' ', array_filter([rtrim(rtrim(number_format((float) ($item['quantity'] ?? 0), 3, '.', ''), '0'), '.'), $item['uom'] ?? null, $item['item_name'] ?? null], 'filled')))
            ->implode(', ');
    }

    /** The value of the returned items before tax: each line's amount by the share of its quantity returned. */
    public function itemsAmount(): float
    {
        return round((float) collect($this->items ?? [])->sum(fn (array $item) => (float) ($item['amount'] ?? 0)), 2);
    }
}
