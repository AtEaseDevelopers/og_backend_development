<?php

namespace App\Domains\Commission\Actions;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\Dispatch\Models\Subsheet;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\TransferCode;
use App\Domains\MasterData\Models\Uom;
use App\Enums\DeliveryOrderStatus;
use App\Support\CharteredLorryFit;

/**
 * Driver commission of the KL company, from the client's sheet (user, 2 Dec 2026). The amount is the CSN's amount
 * before tax.
 *
 *   Step 1 - the transfer code's share (Master Data -> Transfer codes): the main lorry's % and the sub lorry's %
 *            (A 80 / -, E J K P 40 / 40, L 80 / -, T 50 / 50).
 *   Step 2 - the goods rate: what the goods leave after the company's cut - general / loose goods, a 10 FT, 15 FT or
 *            3 Ton lorry 73%; 20 FT 81%; 30 FT 82.7%; 40 FT 87.2%. Fixed, not a setting.
 *
 *   main lorry = amount x main % x 73% (general)   (no 73% for a code that says so: L and T)
 *   sub lorry  = amount x sub %                    (never the goods rate)
 *   no code    = each item x its own goods rate
 *
 * To 2 decimals, never rounded up.
 *
 * The goods rate by the kind of goods is for a CSN WITHOUT a transfer code only (user, 3 Dec 2026): there it is
 * counted from each item, not from the CSN as one - cartons of RM 400 and a 20 FT lorry of RM 600 = 400 x 73% + 600 x
 * 81% = 778. A CSN WITH a transfer code does not look at its items: step 2 is always the general 73% - RM 1,000,
 * code A, even a 20 FT lorry = 1,000 x 80% x 73% = 584 (the user's first example gave 648 with 81%; this later rule
 * replaces it). Commission only once the CSN is on its main lorry (a commission line comes from a lorry assignment).
 *
 * Still to be confirmed by the client - the rule used meanwhile is marked INTERIM below:
 *   - main and sub lorry with the same driver: the sub share is not paid, the driver has the main share only;
 *   - a Pickup leg: its driver is paid the fixed amount entered for it; it is not taken off the others' commission.
 *
 * Other companies keep the earlier rule (ResolveCommissionShares): one rate by the number of drivers.
 */
class TransferCodeCommission
{
    /** The companies paid by this sheet. */
    public const COMPANIES = ['KL'];

    /** Lorry size => goods rate %; everything else is general goods. */
    protected const LORRY_RATES = ['20 FT' => 81.0, '30 FT' => 82.7, '40 FT' => 87.2];

    public const GENERAL_RATE = 73.0;

    /** @var array<int, bool> */
    protected static array $applies = [];

    public static function appliesTo(?ConsignmentNote $csn): bool
    {
        if (! $csn?->company_id) {
            return false;
        }

        return static::$applies[$csn->company_id] ??= in_array((string) Company::query()->whereKey($csn->company_id)->value('code'), self::COMPANIES, true);
    }

    /**
     * The CSN's commission and this delivery order's part of it, in the shape ResolveCommissionShares::splitFor gives.
     *
     * @return array<string, mixed>
     */
    public function splitFor(DeliveryOrder $do): array
    {
        $csn = $do->consignmentNote;
        $amount = $csn->amountBeforeTax();
        $goods = $this->goodsRate($csn);

        // the legs of the CSN that have a driver (not cancelled)
        $legs = Subsheet::query()
            ->where('consignment_note_id', $csn->id)
            ->whereNotNull('delivery_order_id')
            ->whereHas('deliveryOrder', fn ($q) => $q->whereNotNull('driver_id')->where('status', '!=', DeliveryOrderStatus::Cancelled->value))
            ->with('deliveryOrder:id,driver_id')
            ->orderBy('id')
            ->get(['id', 'delivery_order_id', 'task_type', 'transfer_code', 'psi_amount']);

        $pickups = $legs->where('task_type', 'incoming_psi');
        $transfers = $legs->reject(fn (Subsheet $leg) => $leg->task_type === 'incoming_psi');

        // the code of the CSN: its own (given on Assign to lorry, user 3 Dec 2026), else the first of its transfer
        // legs that has percentages (a code without them - C, S - is paid like no code)
        $own = $csn->transfer_code_id ? TransferCode::query()->withoutGlobalScopes()->whereKey($csn->transfer_code_id)->whereNotNull('main_lorry_percent')->first() : null;
        $code = $own;

        foreach ($own ? [] : $csn->subsheets()->whereNotNull('transfer_code')->where('task_type', '!=', 'incoming_psi')->orderBy('id')->pluck('transfer_code')->unique() as $letter) {
            $found = TransferCode::query()->withoutGlobalScopes()->where('company_id', $csn->company_id)->where('code', $letter)->whereNotNull('main_lorry_percent')->first();

            if ($found) {
                $code = $found;
                break;
            }
        }

        $mainPercent = $code ? (float) $code->main_lorry_percent : 100.0;
        $subPercent = $code ? (float) $code->sub_lorry_percent : 0.0;
        $withGoods = ! $code || $code->goods_rate_applies;

        // with a transfer code the items are not looked at: the general rate (user, 3 Dec 2026)
        if ($code) {
            $goods = ['rate' => self::GENERAL_RATE, 'label' => 'general'];
        }

        $mainTotal = round($amount * $mainPercent / 100 * ($withGoods ? $goods['rate'] / 100 : 1), 2);
        $subTotal = round($amount * $subPercent / 100, 2);

        $main = $csn->deliveryOrder;
        $mainDriver = $main?->driver_id;
        // INTERIM: the sub share is paid to the legs of the code driven by someone else than the main driver
        $subLegs = $code && $subPercent > 0
            ? $transfers->filter(fn (Subsheet $leg) => ($leg->transfer_code === $code->code || ($own && blank($leg->transfer_code))) && (int) $leg->deliveryOrder?->driver_id !== (int) $mainDriver)->values()
            : collect();
        $subPaid = $subLegs->isNotEmpty() ? $subTotal : 0.0;

        // INTERIM: a Pickup leg's fixed amount is paid on top
        $pickupAmounts = $pickups->mapWithKeys(fn (Subsheet $leg) => [(int) $leg->delivery_order_id => round(max(0, (float) $leg->psi_amount), 2)]);
        $pickupTotal = round((float) $pickupAmounts->sum(), 2);

        $isPickup = $pickupAmounts->has((int) $do->id);
        $subLeg = $subLegs->firstWhere('delivery_order_id', $do->id);
        $isMain = $main && (int) $main->id === (int) $do->id;

        $mine = match (true) {
            $isPickup => (float) $pickupAmounts[(int) $do->id],
            $subLeg !== null => round($subPaid / $subLegs->count(), 2),
            $isMain => $mainTotal,
            // a leg of the main lorry's own (the transfer job still on the main driver, a code without a sub share,
            // a subsheet without a code): the main share is paid once, on the CSN's own delivery order
            default => $main && $mainDriver ? 0.0 : ($transfers->first()?->delivery_order_id === $do->id ? $mainTotal : 0.0),
        };

        $base = round($mainTotal + $subPaid + $pickupTotal, 2);
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $what = $code ? 'Code '.$code->code : 'No transfer code';
        $mainFormula = sprintf('RM %s%s%s = RM %s', number_format($amount, 2), $code ? ' × '.$n($mainPercent).'%' : '', $withGoods ? ' × '.$n($goods['rate']).'% ('.$goods['label'].')' : '', number_format($mainTotal, 2));

        $formula = match (true) {
            $isPickup => sprintf('Pickup · fixed RM %s', number_format($mine, 2)),
            $subLeg !== null => sprintf('%s · sub lorry · RM %s × %s%% = RM %s%s', $what, number_format($amount, 2), $n($subPercent), number_format($subPaid, 2), $subLegs->count() > 1 ? ' · shared by '.$subLegs->count().' sub lorries' : ''),
            $mine > 0 => $what.' · main lorry · '.$mainFormula.($code && $subPercent > 0 && $subLegs->isEmpty() ? ' · sub lorry '.$n($subPercent).'% not paid (same driver or no sub lorry yet)' : ''),
            default => $what.' · paid on the main delivery ('.$mainFormula.')',
        };

        return [
            'rate' => $amount > 0 ? round($mine / $amount * 100, 2) : 0.0,
            'rule' => 'KL sheet · '.$what,
            'freight' => $amount,
            'base' => $base,
            'drivers' => 1 + $subLegs->count() + $pickups->count(),
            'share' => $base > 0 ? round($mine / $base * 100, 2) : 0.0,
            'amount' => $mine,
            'pickup' => $isPickup,
            'pickup_total' => $pickupTotal,
            'remaining' => round($mainTotal + $subPaid, 2),
            'chartered' => [],
            'other' => 0.0,
            'formula' => $formula,
        ];
    }

    /**
     * The goods rate of a CSN: a chartered lorry by its size, everything else general goods. A CSN with two kinds of
     * goods (client, 3 Dec 2026: counted from each item): each line by its own rate, in proportion to its amount.
     *
     * @return array{rate: float, label: string}
     */
    public function goodsRate(ConsignmentNote $csn): array
    {
        $csn->loadMissing('lines');
        $lorryCodes = Uom::query()->withoutGlobalScopes()->where('category', Uom::LORRY)->whereIn('code', $csn->lines->pluck('uom')->filter()->unique())->pluck('code')->flip();
        $byRate = [];

        foreach ($csn->lines as $line) {
            $size = $lorryCodes->has((string) $line->uom) ? CharteredLorryFit::size($line->item_name) : null;
            $label = $size && isset(self::LORRY_RATES[$size['label']]) ? $size['label'] : ($size ? $size['label'] : 'general');
            $rate = self::LORRY_RATES[$size['label'] ?? ''] ?? self::GENERAL_RATE;
            $byRate[(string) $rate] ??= ['rate' => $rate, 'total' => 0.0, 'labels' => []];
            $byRate[(string) $rate]['total'] += max(0, (float) $line->line_total);
            $byRate[(string) $rate]['labels'][$label] = true;
        }

        if ($byRate === []) {
            return ['rate' => self::GENERAL_RATE, 'label' => 'general'];
        }

        if (count($byRate) === 1) {
            $only = reset($byRate);

            return ['rate' => $only['rate'], 'label' => implode(' / ', array_keys($only['labels']))];
        }

        $total = array_sum(array_column($byRate, 'total'));

        if ($total <= 0) {
            return ['rate' => self::GENERAL_RATE, 'label' => 'general'];
        }

        $rate = array_sum(array_map(fn (array $row) => $row['rate'] * $row['total'] / $total, $byRate));

        return ['rate' => round($rate, 4), 'label' => 'mixed goods, by line'];
    }
}
