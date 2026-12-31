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
 *            3 Ton lorry 73%; 20 FT 81%; 30 FT 82.7%; 40 FT 87.2%. Set on Commission Rules (10 Dec 2026).
 *
 *   main lorry = amount x main % x 73% (general)   (no 73% for a code that says so: L and T)
 *   sub lorry  = amount x sub %                    (never the goods rate)
 *   no code    = each item x its own goods rate
 *
 * Rounded up to the whole ringgit (client, 31 Dec 2026; it was 2 decimals): the main lorry's and the sub lorry's amount.
 *
 * The goods rate by the kind of goods is for a CSN WITHOUT a transfer code only (user, 3 Dec 2026): there it is
 * counted from each item, not from the CSN as one - cartons of RM 400 and a 20 FT lorry of RM 600 = 400 x 73% + 600 x
 * 81% = 778. A CSN WITH a transfer code does not look at its items: step 2 is always the general 73% - RM 1,000,
 * code A, even a 20 FT lorry = 1,000 x 80% x 73% = 584 (the user's first example gave 648 with 81%; this later rule
 * replaces it). Commission only once the CSN is on its main lorry (a commission line comes from a lorry assignment).
 *
 * A Pickup leg (client, 3 Dec 2026 - answer C): its driver is paid the fixed amount entered for it, and that amount is
 * taken out of the other drivers' commission - they share what is left, each in proportion to its share. RM 1,000,
 * code J, a pickup of RM 50: main 292 and sub 400 = 692; less 50 = 642; main 270.90, sub 371.10, pickup 50.
 *
 * Main and sub lorry with the same driver (user, 3 Dec 2026): not blocked; the sub share is then not paid - the driver
 * has the main share only.
 *
 * Other companies keep the earlier rule (ResolveCommissionShares): one rate by the number of drivers.
 */
class TransferCodeCommission
{
    /** The companies paid by this sheet. */
    public const COMPANIES = ['KL'];

    /**
     * The goods rates are set on Commission Rules (user, 10 Dec 2026; fixed in the code before): the company's % by
     * lorry size and for general goods; the lorry's rate is the rest (company 19% = 81%). A size without a row is
     * general goods.
     *
     * @return array{general: float, sizes: array<string, float>} the lorry's rate %
     */
    protected function rates(?int $companyId): array
    {
        $set = \App\Domains\MasterData\Models\CommissionGoodsRate::forCompany($companyId);

        return ['general' => 100 - $set['general'], 'sizes' => array_map(fn (float $percent): float => 100 - $percent, $set['sizes'])];
    }

    /** An amount rounded up to the whole ringgit: 607.36 => 608 (to the cent first, so 292.0000001 stays 292). */
    public static function up(float $amount): float
    {
        return (float) ceil(round($amount, 2));
    }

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
        // the sales amount: the amount before tax less the additional charges (client, 31 Dec 2026: "AC amount -
        // expenses, then x 40%"; it was the amount before tax)
        $csn->loadMissing('lines');
        $amount = max(0.0, round($csn->amountBeforeTax() - $csn->extraChargesTotal(), 2));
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

        // a code may have a second set for a bigger CSN (JO: more than RM 200)
        $shares = $code?->sharesFor($amount);
        $mainPercent = $code ? $shares['main'] : 100.0;
        $subPercent = $code ? $shares['sub'] : 0.0;
        $withGoods = ! $code || $code->goods_rate_applies;

        // with a transfer code the items are not looked at: the general rate (user, 3 Dec 2026)
        if ($code) {
            $goods = ['rate' => $this->rates($csn->company_id)['general'], 'label' => 'general'];
        }

        // rounded up to the whole ringgit (client, 31 Dec 2026: "will round up to the whole ringgit - only for profit
        // sharing and cost adjustment"; it was 2 decimals, never rounded up)
        $mainTotal = self::up($amount * $mainPercent / 100 * ($withGoods ? $goods['rate'] / 100 : 1));
        $subTotal = self::up($amount * $subPercent / 100);

        $main = $csn->deliveryOrder;
        $mainDriver = $main?->driver_id;
        // INTERIM: the sub share is paid to the legs of the code driven by someone else than the main driver
        $subLegs = $code && $subPercent > 0
            ? $transfers->filter(fn (Subsheet $leg) => ($leg->transfer_code === $code->code || ($own && blank($leg->transfer_code))) && (int) $leg->deliveryOrder?->driver_id !== (int) $mainDriver)->values()
            : collect();
        $subPaid = $subLegs->isNotEmpty() ? $subTotal : 0.0;

        // a Pickup leg's fixed amount comes out of the others' commission (client, 3 Dec 2026): never more than there
        // is, and the main and the sub lorry each give in proportion to their share
        $left = round($mainTotal + $subPaid, 2);
        $pickupAmounts = collect();

        foreach ($pickups as $leg) {
            $fixed = round(min(max(0, (float) $leg->psi_amount), $left), 2);
            $pickupAmounts[(int) $leg->delivery_order_id] = $fixed;
            $left = round($left - $fixed, 2);
        }

        $pickupTotal = round((float) $pickupAmounts->sum(), 2);
        $before = round($mainTotal + $subPaid, 2);

        if ($pickupTotal > 0 && $before > 0) {
            // the sub share first, to the cent; the main share is the rest, so the three add up exactly
            $subPaid = round($subPaid * $left / $before, 2);
            $mainTotal = round($left - $subPaid, 2);
        }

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
        $less = $pickupTotal > 0 ? ' · less pickup RM '.number_format($pickupTotal, 2).', shared in proportion' : '';
        $n = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        $what = $code ? 'Code '.$code->code : 'No transfer code';
        $mainBefore = self::up($amount * $mainPercent / 100 * ($withGoods ? $goods['rate'] / 100 : 1));
        $mainFormula = sprintf('RM %s%s%s = RM %s', number_format($amount, 2), $code ? ' × '.$n($mainPercent).'%' : '', $withGoods ? ' × '.$n($goods['rate']).'% ('.$goods['label'].')' : '', number_format($mainBefore, 2))
            .($less !== '' ? $less.' = RM '.number_format($mainTotal, 2) : '');

        $formula = match (true) {
            $isPickup => sprintf('Pickup · fixed RM %s, taken out of the CSN\'s commission', number_format($mine, 2)),
            $subLeg !== null => sprintf('%s · sub lorry · RM %s × %s%% = RM %s%s', $what, number_format($amount, 2), $n($subPercent), number_format($subTotal, 2).($less !== '' ? $less.' = RM '.number_format($subPaid, 2) : ''), $subLegs->count() > 1 ? ' · shared by '.$subLegs->count().' sub lorries' : ''),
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
        $rates = $this->rates($csn->company_id);
        $general = $rates['general'];

        foreach ($csn->lines as $line) {
            $size = $lorryCodes->has((string) $line->uom) ? CharteredLorryFit::size($line->item_name) : null;
            $label = $size ? $size['label'] : 'general';
            $rate = $rates['sizes'][mb_strtoupper($size['label'] ?? '')] ?? $general;
            $byRate[(string) $rate] ??= ['rate' => $rate, 'total' => 0.0, 'labels' => []];
            // the additional charges are not part of the sales amount
            $byRate[(string) $rate]['total'] += ($line->charge_type ?? null) === 'extra' ? 0 : max(0, (float) $line->line_total);
            $byRate[(string) $rate]['labels'][$label] = true;
        }

        if ($byRate === []) {
            return ['rate' => $general, 'label' => 'general'];
        }

        if (count($byRate) === 1) {
            $only = reset($byRate);

            return ['rate' => $only['rate'], 'label' => implode(' / ', array_keys($only['labels']))];
        }

        $total = array_sum(array_column($byRate, 'total'));

        if ($total <= 0) {
            return ['rate' => $general, 'label' => 'general'];
        }

        $rate = array_sum(array_map(fn (array $row) => $row['rate'] * $row['total'] / $total, $byRate));

        return ['rate' => round($rate, 4), 'label' => 'mixed goods, by line'];
    }
}
