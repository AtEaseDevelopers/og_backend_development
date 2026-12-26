<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Month lock of the web documents (client's no. 26, via user 22 Dec 2026; their old system's Period Maintenance): a
 * month is Open or Close for each document. Close = a document dated in that month cannot be created (back-dated),
 * edited or voided; a user with the permission opens it again (soft lock). Every month up to the hard lock is closed
 * for every document and leaves the soft lock page; only the holder of the hard lock permission moves or removes it,
 * with the hard lock password (client, 25 Dec 2026). AutoCount keeps its own locks (G/L, cash book, payables).
 */
class PeriodLock
{
    /** The documents with a lock, in the order of the page: key => column heading. */
    public const DOCUMENTS = [
        'order' => 'Order', 'csn' => 'CSN', 'cash_bill' => 'Cash Bill', 'invoice' => 'Invoice', 'receipt' => 'Receipt',
        // client, 26 Dec 2026: a lock for each of these too (kept by the models themselves, GuardedByPeriodLock)
        'job' => 'Job', 'credit_note' => 'Credit Note', 'debit_note' => 'Debit Note', 'refund_note' => 'Refund Note',
        'payment_voucher' => 'Payment Voucher', 'commission' => 'Commission',
    ];

    public const HARD = 'hard';

    /** The last month closed for good, as "Y-m", or null. */
    public static function hardUntil(?int $companyId): ?string
    {
        if (! $companyId) {
            return null;
        }

        $row = rescue(fn () => DB::table('period_locks')->where('company_id', $companyId)->where('document', self::HARD)
            ->orderByDesc('year')->orderByDesc('month')->first(['year', 'month']), null, false);

        return $row ? sprintf('%04d-%02d', $row->year, $row->month) : null;
    }

    public static function isHard(?int $companyId, int $year, int $month): bool
    {
        $hard = static::hardUntil($companyId);

        return $hard !== null && sprintf('%04d-%02d', $year, $month) <= $hard;
    }

    /** Is the month of $date closed for the document? */
    public static function isClosed(string $document, mixed $date, ?int $companyId): bool
    {
        if (! $companyId || blank($date)) {
            return false;
        }

        $day = Carbon::parse($date);

        if (static::isHard($companyId, $day->year, $day->month)) {
            return true;
        }

        return (bool) rescue(fn () => DB::table('period_locks')->where('company_id', $companyId)->where('document', $document)
            ->where('year', $day->year)->where('month', $day->month)->exists(), false, false);
    }

    /** What the user is told. */
    public static function message(string $document, mixed $date): string
    {
        return Carbon::parse($date)->format('F Y').' is locked for '.(self::DOCUMENTS[$document] ?? $document).'. Open the month on Settings > Period Lock first.';
    }

    /**
     * A model under GuardedByPeriodLock is about to be created, changed or removed: refused while its month (now or
     * before the change) is locked. Only for a signed-in user of the admin site: the driver app and the system's own
     * scheduled work are not stopped.
     */
    public static function guard(\Illuminate\Database\Eloquent\Model $model): void
    {
        if (! auth('web')->check() || ! ($document = $model->periodLockDocument())) {
            return;
        }

        $companyId = $model->periodLockCompanyId() ?: CurrentCompany::id();

        foreach (array_filter($model->periodLockDates()) as $date) {
            if ($message = static::blocked($document, $date, $companyId)) {
                throw new PeriodLockedException($message);
            }
        }
    }

    /** The closed message when the month is closed, else null. */
    public static function blocked(string $document, mixed $date, ?int $companyId): ?string
    {
        return static::isClosed($document, $date, $companyId) ? static::message($document, $date) : null;
    }

    /**
     * An order's own month, and the months of its Cash Bills / invoices.
     */
    public static function blockedForOrder(\App\Domains\Quotation\Models\Quotation $order): ?string
    {
        $companyId = (int) $order->company_id ?: CurrentCompany::id();

        if ($message = static::blocked('order', $order->created_at, $companyId)) {
            return $message;
        }

        foreach (BillWindow::billsOf($order) as $bill) {
            $document = $bill->type === 'cash_bill' ? 'cash_bill' : 'invoice';

            if ($message = static::blocked($document, $bill->invoice_date ?? $bill->created_at, $companyId)) {
                return $message;
            }
        }

        return null;
    }

    /** @return array<string, true> the closed cells of a company, keyed "Y-m:document" */
    public static function closedCells(int $companyId): array
    {
        return rescue(fn () => DB::table('period_locks')->where('company_id', $companyId)->where('document', '!=', self::HARD)->get(['year', 'month', 'document'])
            ->mapWithKeys(fn ($row) => [sprintf('%04d-%02d:%s', $row->year, $row->month, $row->document) => true])->all(), [], false);
    }

    public static function set(int $companyId, int $year, int $month, string $document, bool $closed, ?int $userId = null): void
    {
        $key = ['company_id' => $companyId, 'year' => $year, 'month' => $month, 'document' => $document];

        if ($closed) {
            DB::table('period_locks')->updateOrInsert($key, ['closed_by' => $userId, 'updated_at' => now(), 'created_at' => now()]);
        } else {
            DB::table('period_locks')->where($key)->delete();
        }
    }

    /** The hard lock up to a month (forward or back: the page asks for the hard lock password first). */
    public static function setHard(int $companyId, int $year, int $month, ?int $userId = null): void
    {
        DB::table('period_locks')->where('company_id', $companyId)->where('document', self::HARD)->delete();
        DB::table('period_locks')->insert(['company_id' => $companyId, 'year' => $year, 'month' => $month, 'document' => self::HARD, 'closed_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** No hard lock: its months are back on the soft lock page, each as it was left there. */
    public static function clearHard(int $companyId): void
    {
        DB::table('period_locks')->where('company_id', $companyId)->where('document', self::HARD)->delete();
    }
}
