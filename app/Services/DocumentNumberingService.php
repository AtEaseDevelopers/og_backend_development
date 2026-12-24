<?php

namespace App\Services;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\DocumentNumberSequence;
use App\Domains\MasterData\Models\SaLocation;
use App\Enums\DocumentType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Document numbers in O&G's format (client's list, user 11 Nov 2026). XX = the location code (Master Data → Branches:
 * KL, SA, MK, KG, PK, PP, PA, JB, MR), YYMM = the year and month the number is issued, then a running number that
 * keeps growing (it never restarts with the month; past 9999 / 99999 it simply gets longer) - but the job sheet's,
 * which restarts from 0001 every month (client, 8 Dec 2026; nextJob):
 *
 *   Job sheet          XX####            KL0001            (restarts every month, by the job's date)
 *   Order quotation    QXX########       QKL00000001
 *   Order form         OFXXYYMM#####     OFKL261200001
 *   Consignment note   XXYYMM#####       KL261200001       (nextCsn)
 *   Proforma invoice   PIXXYYMM#####     PIKL261200001
 *   Cash bill          CBXXYYMM#####     CBKL261200001
 *   Invoice            IVYYMM#####       IV261200001       (per company: the letterhead tells them apart)
 *   COD invoice        CODXXYYMM#####    CODKL261200001
 *   COD payment voucher PVXXYYMMDD###    PVKL261231001
 *   Official receipt   ORYYMM#####       OR261200001       (per company)
 *   Refund note        RN########        RN00000001        (per company)
 *   Goods return slip  GRXXYYMM#####     GRKL261200001     (6 Dec 2026; not on the client's list)
 *   Credit note        CNYYMM#####       CN261200001       (per company, as the invoice)
 *
 * The quotation with exclusive prices (QXX/DebtorCode/YYMM) and the commission purchase order (YYMM/XX/lorry no) carry
 * no running number (Quote::nextNumber, GenerateCommissionPurchaseOrders). The documents not on the client's list
 * (subsheet, delivery order, break bulk, commission batch / slip / PI) keep ZZ-EE-YYMM#####.
 *
 * Each company keeps its own counters. A new counter starts after the highest number its document type reached
 * before (the earlier monthly counters), so a new number never repeats an older one.
 */
class DocumentNumberingService
{
    /**
     * The O&G formats: [prefix, with the location code, date part, running number width].
     *
     * @var array<string, array{0: string, 1: bool, 2: string, 3: int}>
     */
    public const FORMATS = [
        'JS' => ['', true, '', 4],
        'QT' => ['Q', true, '', 8],
        'ORD' => ['OF', true, 'ym', 5],
        'PI' => ['PI', true, 'ym', 5],
        'CBL' => ['CB', true, 'ym', 5],
        'INV' => ['IV', false, 'ym', 5],
        'CIV' => ['COD', true, 'ym', 5],
        'PV' => ['PV', true, 'ymd', 3],
        'OR' => ['OR', false, 'ym', 5],
        'RN' => ['RN', false, '', 8],
        'GRS' => ['GR', true, 'ym', 5],
        'CN' => ['CN', false, 'ym', 5],
        'DN' => ['DN', false, 'ym', 5],
    ];

    /**
     * The documents whose Next number may be keyed in on Settings (client's answer to proposal no. 26, via user
     * 25 Dec 2026: "only allow next number settings for CN & DN"); every other document's is shown only.
     */
    public const NEXT_EDITABLE = ['CN', 'DN'];

    /** The counters that never restart (one row per company and type, this period value). */
    public const RUNNING = 'all';

    /**
     * Next document number. $prefixOverride replaces the location code; $date is the date in the number (default today).
     */
    public function next(Branch|int $branch, DocumentType $type, ?string $prefixOverride = null, ?\DateTimeInterface $date = null): string
    {
        $branchId = $branch instanceof Branch ? $branch->id : $branch;
        $date = $date ? Carbon::instance($date) : now();

        if (! isset(self::FORMATS[$type->value])) {
            return $this->legacy($branch, $branchId, $type, $prefixOverride);
        }

        [$prefix, $withLocation, $datePart, $width] = self::FORMATS[$type->value];
        $location = $withLocation ? (filled($prefixOverride) ? strtoupper(trim($prefixOverride)) : static::locationCode($branchId)) : '';
        // a counter per company, type and (where the number has one) location code
        $key = $type->value.($withLocation ? ':'.$location : '');
        // Settings > Document Numbering (client's no. 26, 22 Dec 2026): Month = the number restarts every month
        $running = static::method($branchId, $type->value) === 'month'
            ? $this->incrementMonthly($branchId, $key, $date)
            : $this->increment($branchId, $key, $type->value);

        return $prefix.$location.($datePart !== '' ? $date->format($datePart) : '').str_pad((string) $running, $width, '0', STR_PAD_LEFT);
    }

    /**
     * Next job number: XX####, e.g. KL0001. The running number restarts from 0001 every month (client, 8 Dec 2026),
     * the month being the job's date - a job keyed today for next month takes next month's number. A month already
     * under way goes on after the highest number its jobs carry (so December 2026 continued after KL0088).
     */
    public function nextJob(Branch|int $branch, ?\DateTimeInterface $jobDate = null): string
    {
        $branchId = $branch instanceof Branch ? $branch->id : $branch;
        $date = $jobDate ? Carbon::instance($jobDate) : now();
        $code = static::locationCode($branchId);
        $key = 'JSM:'.$code;

        return DB::transaction(function () use ($branchId, $key, $code, $date) {
            $sequence = DocumentNumberSequence::query()
                ->where('branch_id', $branchId)->where('document_type', $key)->where('period', $date->format('ym'))
                ->lockForUpdate()->first()
                ?? DocumentNumberSequence::query()->create(['branch_id' => $branchId, 'document_type' => $key, 'period' => $date->format('ym'), 'last_number' => 0]);
            // the highest number the month's jobs carry (also the ones keyed by hand)
            $inUse = (int) DB::table('job_sheets')
                ->whereBetween('operating_date', [$date->copy()->startOfMonth()->toDateString(), $date->copy()->endOfMonth()->toDateString()])
                ->where('number', 'like', $code.'%')
                ->pluck('number')
                ->map(fn ($n) => preg_match('/^'.preg_quote($code, '/').'(\d+)$/', (string) $n, $m) ? (int) $m[1] : 0)
                ->max();
            $sequence->last_number = max((int) $sequence->last_number, $inUse) + 1;
            $sequence->save();

            return $code.str_pad((string) $sequence->last_number, 4, '0', STR_PAD_LEFT);
        });
    }

    /**
     * A number with the prefix of the order's branch (SaLocation), counted with that branch's own numbers so two
     * companies never issue the same number; no branch = the company's own prefix (client, 17 Nov 2026).
     */
    public function nextAt(?SaLocation $at, Branch|int $fallback, DocumentType $type): string
    {
        return $at && $at->branch_id && filled($at->csn_prefix)
            ? $this->next((int) $at->branch_id, $type, $at->csn_prefix)
            : $this->next($fallback, $type);
    }

    /**
     * Next CSN number: XXYYMM#####, e.g. KL261200001. XX = the branch's location code, YYMM = the year and month the
     * order was placed, ##### = a running number per location code that keeps growing. CSN numbers are unique across
     * companies: the counter continues after the highest number in use for the code (any company, either format).
     */
    public function nextCsn(Branch|int $branch, ?string $locationCode = null, ?\DateTimeInterface $orderedAt = null): string
    {
        $branchId = $branch instanceof Branch ? $branch->id : $branch;
        $code = strtoupper(trim((string) $locationCode)) ?: static::locationCode($branchId);
        $period = ($orderedAt ? Carbon::instance($orderedAt) : now())->format('ym');
        $type = DocumentType::Csn->value.':'.$code;

        $monthly = static::method($branchId, DocumentType::Csn->value) === 'month';

        return DB::transaction(function () use ($branchId, $type, $period, $code, $monthly) {
            $sequence = $monthly ? $this->monthlySequence($branchId, $type, $period) : $this->sequence($branchId, $type, $type);
            // the highest running number in use for the code: XX-YYMM##### (before) and XXYYMM##### - of the order's
            // month only when the number restarts every month
            $inUse = static::csnInUse($code, $monthly ? $period : null);
            $sequence->last_number = max((int) $sequence->last_number, $inUse) + 1;
            $sequence->save();

            return $code.$period.str_pad((string) $sequence->last_number, 5, '0', STR_PAD_LEFT);
        });
    }

    /**
     * The location code of a company: its first active branch's (Master Data → Branches: KL, JB, KG …), else the
     * company code.
     */
    public static function locationCode(int $branchId): string
    {
        static $codes = [];

        return $codes[$branchId] ??= strtoupper(trim((string) (
            SaLocation::query()->where('branch_id', $branchId)->where('is_active', true)->orderBy('id')->value('csn_prefix')
            ?: Branch::query()->whereKey($branchId)->value('code')
        )));
    }

    /** The documents of Settings > Document Numbering, in the order of the page: type => name. */
    public const SETTINGS = [
        'ORD' => 'Order Form', 'CSN' => 'Consignment Note', 'JS' => 'Job', 'PI' => 'Proforma Invoice', 'CBL' => 'Cash Bill', 'CIV' => 'COD Invoice',
        'INV' => 'Invoice', 'CN' => 'Credit Note', 'DN' => 'Debit Note', 'OR' => 'Official Receipt', 'RN' => 'Refund Note', 'GRS' => 'Goods Return Slip',
        'PV' => 'Payment Voucher', 'QT' => 'Order Quotation',
    ];

    /** The documents sent to AutoCount: their "Link to A/C" can be switched off. */
    public const LINKED = ['CBL', 'CIV', 'INV', 'CN', 'DN', 'OR'];

    /** A number can restart every month only when the month is in the number (else two months would repeat). */
    public static function canRestartMonthly(string $type): bool
    {
        return $type === 'CSN' || $type === 'JS' || (self::FORMATS[$type][2] ?? '') !== '';
    }

    /** "number" (keeps growing) or "month" (restarts every month); the job number always restarts (client, 8 Dec 2026). */
    public static function method(int $branchId, string $type): string
    {
        if ($type === 'JS') {
            return 'month';
        }

        $method = rescue(fn () => DB::table('document_number_settings')->where('branch_id', $branchId)->where('document_type', $type)->value('method'), null, false);

        return $method === 'month' && static::canRestartMonthly($type) ? 'month' : 'number';
    }

    /** Is the document sent to AutoCount ("Link to A/C": Yes unless switched off)? */
    public static function linksToAutoCount(?int $branchId, string $type): bool
    {
        if (! $branchId) {
            return true;
        }

        $link = rescue(fn () => DB::table('document_number_settings')->where('branch_id', $branchId)->where('document_type', $type)->value('link_to_ac'), null, false);

        return $link === null ? true : (bool) $link;
    }

    /** The highest CSN running number in use for a location code, of one month (YYMM) or of all. */
    private static function csnInUse(string $code, ?string $period): int
    {
        $pattern = '/^'.preg_quote($code, '/').'-?'.($period !== null ? preg_quote($period, '/') : '\d{4}').'(\d+)$/';

        return (int) DB::table('consignment_notes')->where('number', 'like', $code.'%')->pluck('number')
            ->map(fn ($n) => preg_match($pattern, (string) $n, $m) ? (int) $m[1] : 0)
            ->max();
    }

    /**
     * The month's counter (locked). The first month after "Month" is switched on goes on after the growing counter
     * when that one issued numbers in the same month, so no number of the month repeats.
     */
    private function monthlySequence(int $branchId, string $key, string $period): DocumentNumberSequence
    {
        $sequence = DocumentNumberSequence::query()
            ->where('branch_id', $branchId)->where('document_type', $key)->where('period', $period)
            ->lockForUpdate()->first();

        if ($sequence) {
            return $sequence;
        }

        $running = DocumentNumberSequence::query()->where('branch_id', $branchId)->where('document_type', $key)->where('period', self::RUNNING)->first();
        $start = $running && $running->updated_at?->format('ym') === $period ? (int) $running->last_number : 0;

        return DocumentNumberSequence::query()->create(['branch_id' => $branchId, 'document_type' => $key, 'period' => $period, 'last_number' => $start]);
    }

    private function incrementMonthly(int $branchId, string $key, Carbon $date): int
    {
        return DB::transaction(function () use ($branchId, $key, $date) {
            $sequence = $this->monthlySequence($branchId, $key, $date->format('ym'));
            $sequence->last_number++;
            $sequence->save();

            return (int) $sequence->last_number;
        });
    }

    /**
     * The counters of a document for Settings > Document Numbering: one a location code the document has numbers
     * for, with the number the next document takes.
     *
     * @return list<array{key: string, label: string, next: int}>
     */
    public function counters(int $branchId, string $type, ?string $as = null): array
    {
        if ($type === 'JS') {
            return [];
        }

        // $as: the counters as they would be under that method (the Sample of a choice not saved yet)
        $monthly = ($as ?? static::method($branchId, $type)) === 'month';
        $period = now()->format('ym');
        $keys = DocumentNumberSequence::query()->where('branch_id', $branchId)
            ->where(fn ($q) => $q->where('document_type', $type)->orWhere('document_type', 'like', $type.':%'))
            ->where(fn ($q) => $q->where('period', self::RUNNING)->orWhere('period', $period))
            ->pluck('document_type')->unique()->sort()->values();

        // a Credit / Debit Note not issued yet still has its Next number box (it starts at 1)
        if ($keys->isEmpty() && in_array($type, self::NEXT_EDITABLE, true) && ! (self::FORMATS[$type][1] ?? true)) {
            $keys = collect([$type]);
        }

        return $keys->map(function (string $key) use ($branchId, $type, $monthly, $period): array {
            $code = str_contains($key, ':') ? substr($key, strpos($key, ':') + 1) : '';
            $row = DocumentNumberSequence::query()->where('branch_id', $branchId)->where('document_type', $key)->where('period', $monthly ? $period : self::RUNNING)->first();
            $last = $row ? (int) $row->last_number : 0;

            if (! $row && $monthly) {
                $running = DocumentNumberSequence::query()->where('branch_id', $branchId)->where('document_type', $key)->where('period', self::RUNNING)->first();
                $last = $running && $running->updated_at?->format('ym') === $period ? (int) $running->last_number : 0;
            }

            if ($type === 'CSN') {
                $last = max($last, static::csnInUse($code, $monthly ? $period : null));
            }

            return ['key' => $key, 'label' => $code, 'next' => $last + 1];
        })->all();
    }

    /** The next number of a counter, keyed in on Settings: it can only go up (a lower one would repeat a number). */
    public function setNext(int $branchId, string $type, string $key, int $next): void
    {
        $current = collect($this->counters($branchId, $type))->firstWhere('key', $key);

        if (! $current) {
            throw new \InvalidArgumentException('This document has no running number yet.');
        }

        if ($next < $current['next']) {
            throw new \InvalidArgumentException((self::SETTINGS[$type] ?? $type).($current['label'] !== '' ? ' '.$current['label'] : '').': the next number cannot be lower than '.$current['next'].'.');
        }

        $period = static::method($branchId, $type) === 'month' ? now()->format('ym') : self::RUNNING;
        DocumentNumberSequence::query()->updateOrCreate(
            ['branch_id' => $branchId, 'document_type' => $key, 'period' => $period],
            ['last_number' => $next - 1],
        );
    }

    /** The next running number of a counter that never restarts. */
    private function increment(int $branchId, string $key, string $baseType): int
    {
        return DB::transaction(function () use ($branchId, $key, $baseType) {
            $sequence = $this->sequence($branchId, $key, $baseType);
            $sequence->last_number++;
            $sequence->save();

            return (int) $sequence->last_number;
        });
    }

    /**
     * The counter row (locked); a new one starts at the highest number the type reached in its earlier monthly
     * counters of the company, so the numbers keep growing.
     */
    private function sequence(int $branchId, string $key, string $baseType): DocumentNumberSequence
    {
        $sequence = DocumentNumberSequence::query()
            ->where('branch_id', $branchId)
            ->where('document_type', $key)
            ->where('period', self::RUNNING)
            ->lockForUpdate()
            ->first();

        if ($sequence) {
            return $sequence;
        }

        $start = (int) DocumentNumberSequence::query()
            ->where('branch_id', $branchId)
            ->whereIn('document_type', array_unique([$baseType, $key]))
            ->where('period', '!=', self::RUNNING)
            ->max('last_number');

        return DocumentNumberSequence::query()->create([
            'branch_id' => $branchId,
            'document_type' => $key,
            'period' => self::RUNNING,
            'last_number' => $start,
        ]);
    }

    /**
     * The documents not on the client's list keep ZZ-EE-YYMM##### (e.g. SS-KL-261000001): a 5-digit running number
     * per company, type and month.
     */
    private function legacy(Branch|int $branch, int $branchId, DocumentType $type, ?string $prefixOverride): string
    {
        $branchCode = $branch instanceof Branch ? $branch->code : Branch::query()->whereKey($branchId)->value('code');
        $prefix = strtoupper(filled($prefixOverride) ? trim($prefixOverride) : (string) $branchCode);
        $period = now()->format('ym');

        return DB::transaction(function () use ($branchId, $prefix, $type, $period) {
            $sequence = DocumentNumberSequence::query()
                ->where('branch_id', $branchId)
                ->where('document_type', $type->value)
                ->where('period', $period)
                ->lockForUpdate()
                ->first()
                ?? DocumentNumberSequence::query()->create(['branch_id' => $branchId, 'document_type' => $type->value, 'period' => $period, 'last_number' => 0]);

            $sequence->last_number++;
            $sequence->save();

            return sprintf('%s-%s-%s%05d', $type->value, $prefix, $period, $sequence->last_number);
        });
    }
}
