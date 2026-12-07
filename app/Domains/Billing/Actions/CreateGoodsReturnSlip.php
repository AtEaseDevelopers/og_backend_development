<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\GoodsReturnSlip;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Enums\DocumentType;
use App\Models\User;
use App\Services\DocumentNumberingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A Goods Return Slip from a CSN (client, 6 Dec 2026): some of the items or all of them, the reason, the date and who
 * collects them. Nothing about the invoice changes here; that is the Credit Note's job (IssueCreditNote).
 */
class CreateGoodsReturnSlip
{
    public function __construct(private DocumentNumberingService $numbering) {}

    /**
     * @param  array{items: array<int|string, mixed>, return_date?: ?string, reason: string, collected_by?: ?string, remarks?: ?string}  $data
     *                                                                                                                                     items: CSN line id => quantity returned
     */
    public function execute(ConsignmentNote $csn, array $data, User $actor): GoodsReturnSlip
    {
        $left = static::remaining($csn);
        $items = [];

        foreach ($left as $lineId => $line) {
            $qty = round((float) ($data['items'][$lineId] ?? 0), 3);

            if ($qty <= 0) {
                continue;
            }

            if ($qty > $line['left'] + 0.0005) {
                throw new InvalidArgumentException($line['item_name'].': only '.static::qty($line['left']).' '.$line['uom'].' can still be returned.');
            }

            $items[] = [
                'line_id' => $lineId,
                'item_name' => $line['item_name'],
                'uom' => $line['uom'],
                'quantity' => $qty,
                'of' => $line['quantity'],
                // the line's amount (before tax) by the share returned: 2 of 10 cartons for RM 100 is RM 20
                'amount' => $line['quantity'] > 0 ? round($line['line_total'] * $qty / $line['quantity'], 2) : 0.0,
            ];
            $left[$lineId]['left'] = round($line['left'] - $qty, 3);
        }

        if ($items === []) {
            throw new InvalidArgumentException('Enter the quantity returned for at least one item.');
        }

        if (blank($data['reason'] ?? null)) {
            throw new InvalidArgumentException('Choose the reason of the return.');
        }

        return DB::transaction(function () use ($csn, $data, $actor, $items, $left) {
            $slip = GoodsReturnSlip::query()->create([
                'number' => $this->numbering->nextAt($csn->saLocation, (int) $csn->source_branch_id, DocumentType::GoodsReturn),
                'company_id' => $csn->company_id,
                'source_branch_id' => $csn->source_branch_id,
                'consignment_note_id' => $csn->id,
                'customer_id' => $csn->customer_id,
                'return_date' => Carbon::parse($data['return_date'] ?? now())->toDateString(),
                'reason' => $data['reason'],
                'collected_by' => $data['collected_by'] ?? null,
                'remarks' => $data['remarks'] ?? null,
                'items' => $items,
                // nothing left on the CSN to return
                'is_full' => collect($left)->every(fn (array $line) => $line['left'] <= 0.0005),
                'created_by' => $actor->id,
            ]);

            activity()->performedOn($csn)->causedBy($actor)->log('Goods Return Slip '.$slip->number.' issued: '.$slip->itemsSummary());

            return $slip;
        });
    }

    /**
     * What may still be returned of each CSN line: its quantity less what earlier slips returned.
     *
     * @return array<int, array{item_name: string, uom: string, quantity: float, line_total: float, left: float}>
     */
    public static function remaining(ConsignmentNote $csn): array
    {
        $returned = [];

        foreach (GoodsReturnSlip::query()->where('consignment_note_id', $csn->id)->get() as $slip) {
            foreach ($slip->items ?? [] as $item) {
                $returned[(int) ($item['line_id'] ?? 0)] = ($returned[(int) ($item['line_id'] ?? 0)] ?? 0) + (float) ($item['quantity'] ?? 0);
            }
        }

        return $csn->lines()->orderBy('id')->get()->mapWithKeys(fn ($line) => [(int) $line->id => [
            // named and counted as the CSN page shows the line
            'item_name' => (string) \App\Support\ItemLabel::of($line),
            'uom' => (string) \App\Support\QuantityLabel::unit($line->uom),
            'quantity' => (float) $line->quantity,
            'line_total' => (float) $line->line_total,
            'left' => max(0.0, round((float) $line->quantity - ($returned[(int) $line->id] ?? 0), 3)),
        ]])->all();
    }

    /** "Returned to customer" or "Part returned to customer" for a CSN with a slip; null without one. */
    public static function statusOf(ConsignmentNote $csn): ?string
    {
        if (! GoodsReturnSlip::query()->where('consignment_note_id', $csn->id)->exists()) {
            return null;
        }

        return collect(static::remaining($csn))->every(fn (array $line) => $line['left'] <= 0.0005)
            ? 'Returned to customer'
            : 'Part returned to customer';
    }

    public static function qty(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');
    }
}
