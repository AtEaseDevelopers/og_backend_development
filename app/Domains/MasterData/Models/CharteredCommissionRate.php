<?php

namespace App\Domains\MasterData\Models;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Support\CharteredLorryFit;
use Illuminate\Database\Eloquent\Model;

/**
 * Commission of a chartered lorry by its size, per company (client, 28 Nov 2026): for one load,
 * (price - deduction) x rate. JB: 40 FT = (price - RM 50) x 90%, 30 FT = (price - RM 50) x 89%.
 */
class CharteredCommissionRate extends Model
{
    protected $fillable = ['company_id', 'size_value', 'size_unit', 'deduction', 'rate_percent', 'is_active'];

    protected function casts(): array
    {
        return ['size_value' => 'float', 'deduction' => 'float', 'rate_percent' => 'float', 'is_active' => 'boolean'];
    }

    public function commissionFor(float $price): float
    {
        return round(max(0, $price - $this->deduction) * ($this->rate_percent / 100), 2);
    }

    /**
     * The chartered lorry lines of a CSN that have a rate for the CSN's company and their size.
     *
     * @return array{commission: float, covered: float, notes: list<string>} covered = the line totals paid by formula
     */
    public static function forCsn(?ConsignmentNote $csn): array
    {
        $none = ['commission' => 0.0, 'covered' => 0.0, 'notes' => []];

        if (! $csn) {
            return $none;
        }

        $rates = static::query()->where('company_id', $csn->company_id)->where('is_active', true)->get();

        if ($rates->isEmpty()) {
            return $none;
        }

        $csn->loadMissing('lines');
        $lorryCodes = Uom::query()->withoutGlobalScopes()->where('category', Uom::LORRY)->whereIn('code', $csn->lines->pluck('uom')->filter()->unique())->pluck('code')->flip();
        $result = $none;

        foreach ($csn->lines as $line) {
            $size = $lorryCodes->has((string) $line->uom) ? CharteredLorryFit::size($line->item_name) : null;
            $rate = $size ? $rates->first(fn (self $r) => abs($r->size_value - $size['value']) < 0.001 && $r->size_unit === $size['unit']) : null;

            if (! $rate) {
                continue;
            }

            // per load: a line of 2 loads pays the formula twice
            $loads = max(1.0, (float) $line->quantity);
            $price = (float) $line->unit_price;
            $amount = round($rate->commissionFor($price) * $loads, 2);
            $number = fn (float $v) => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');

            $result['commission'] += $amount;
            $result['covered'] += (float) $line->line_total;
            $result['notes'][] = sprintf(
                'Chartered %s · (RM %s − RM %s) × %s%%%s = RM %s',
                $size['label'], number_format($price, 2), $number($rate->deduction), $number($rate->rate_percent),
                $loads > 1 ? ' × '.$number($loads).' loads' : '', number_format($amount, 2),
            );
        }

        $result['commission'] = round($result['commission'], 2);
        $result['covered'] = round($result['covered'], 2);

        return $result;
    }
}
