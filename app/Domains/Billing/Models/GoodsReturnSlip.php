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
        return self::reasonText((string) $this->reason);
    }

    /** A reason as words: the list's wording for one of its keys, else the reason as typed (Other). */
    public static function reasonText(string $reason): string
    {
        return self::REASONS[$reason] ?? $reason;
    }

    /**
     * The Reason of a window (end user via user, 24 Dec 2026: one drop-down, and typing only for Other): the list, and
     * a box for the reason in words that shows when Other is chosen. Used by Void order, the Goods Return Slip window
     * and the Goods return section of Billing > Refund Notes.
     *
     * @return list<\Filament\Forms\Components\Component>
     */
    public static function reasonFields(?\Closure $required = null): array
    {
        return [
            \Filament\Forms\Components\Select::make('reason')
                ->label('Reason')
                ->options(self::REASONS)
                ->required($required ?? true)
                ->live(),
            \Filament\Forms\Components\Textarea::make('reason_other')
                ->label('Other reason')
                ->rows(2)
                ->maxLength(250)
                ->required()
                ->visible(fn (\Filament\Forms\Get $get): bool => $get('reason') === 'other'),
        ];
    }

    /** The reason of a window's data: a key of the list, or the words typed for Other. */
    public static function reasonOf(array $data): string
    {
        $reason = (string) ($data['reason'] ?? '');

        return $reason === 'other' && filled($data['reason_other'] ?? null) ? trim((string) $data['reason_other']) : $reason;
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
