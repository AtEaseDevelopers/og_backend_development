<?php

namespace App\Domains\Billing\Actions;

use App\Domains\Billing\Models\CodHandIn;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentVoucher;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Delivery\Actions\CompleteDelivery;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\MasterData\Models\Driver;
use App\Enums\CsnBillingType;
use App\Enums\CsnStatus;
use App\Enums\DeliveryOrderStatus;
use App\Enums\DocumentType;
use App\Models\User;
use App\Services\DocumentNumberingService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * COD hand-in (client, via user 19 Dec 2026): the drivers come back with the COD money and their CSNs; staff scan
 * each CSN, the CSNs are grouped by lorry, and the money each lorry hands in is keyed in.
 *
 * - Any COD CSN on a lorry can be scanned, delivered or not: one the driver did not mark is marked delivered now.
 * - Money above what the lorry should bring is refused (staff check the amount).
 * - Less money: a Payment Voucher of the difference is made for the lorry's driver, always.
 * - Every CSN's COD collection is verified at its full amount (the customer paid; the shortage is the driver's).
 */
class RecordCodHandIn
{
    public function __construct(
        private DocumentNumberingService $numbering,
        private CompleteDelivery $completeDelivery,
        private VerifyCodCollection $verify,
    ) {}

    /**
     * A scanned CSN: its lorry, driver, what it should bring, or the reason it cannot be handed in.
     *
     * @return array{csn_id: int, number: string, customer: string, lorry_key: string, lorry_id: ?int, lorry_no: string, lorry_company: ?string, driver_id: ?int, due: float, delivered: bool}
     */
    public static function lookup(string $scanned, ?int $companyId): array
    {
        $text = trim($scanned);
        // a scanned link: its last part
        $text = str_contains($text, '/') ? trim((string) Str::afterLast(rtrim($text, '/'), '/')) : $text;

        if ($text === '') {
            throw new InvalidArgumentException('Scan or type a CSN number.');
        }

        $csn = ConsignmentNote::query()->withoutGlobalScopes()
            ->when($companyId, fn ($q, $id) => $q->where('company_id', $id))
            ->where('number', $text)
            ->first();

        if (! $csn) {
            throw new InvalidArgumentException($text.' is not a CSN of this company.');
        }

        if ($csn->billing_type !== CsnBillingType::Cod) {
            throw new InvalidArgumentException($csn->number.' is not a COD CSN.');
        }

        if ($csn->status === CsnStatus::Cancelled) {
            throw new InvalidArgumentException($csn->number.' is cancelled.');
        }

        $job = static::jobOf($csn);

        if (! $job) {
            throw new InvalidArgumentException($csn->number.' is not on a lorry yet.');
        }

        $pending = static::pendingPayments($csn);
        $delivered = $job->status === DeliveryOrderStatus::Delivered;
        $due = $pending->isNotEmpty()
            ? round((float) $pending->sum('amount'), 2)
            : ($delivered ? 0.0 : app(CompleteDelivery::class)->codDue($csn));

        if ($due <= 0) {
            throw new InvalidArgumentException($csn->number.' has no COD money to hand in (already verified or paid).');
        }

        $lorry = $job->lorry;

        return [
            'csn_id' => (int) $csn->id,
            'number' => (string) $csn->number,
            'customer' => (string) ($csn->customer?->company_name ?? ''),
            'lorry_key' => $lorry ? 'L'.$lorry->id : 'none',
            'lorry_id' => $lorry?->id,
            'lorry_no' => (string) ($lorry?->registration_no ?? 'No lorry'),
            'lorry_company' => $lorry?->lorryCompany?->name,
            'driver_id' => $pending->first()?->driver_id ?: ($job->driver_id ?: ($job->jobSheet?->driver_id ?: $lorry?->default_driver_id)),
            'due' => $due,
            'delivered' => $delivered,
        ];
    }

    /** The CSN's job on a lorry: the latest one that is not failed or cancelled. */
    private static function jobOf(ConsignmentNote $csn): ?DeliveryOrder
    {
        return DeliveryOrder::query()->withoutGlobalScopes()
            ->where('consignment_note_id', $csn->id)
            ->whereNotIn('status', [DeliveryOrderStatus::Failed->value, DeliveryOrderStatus::Cancelled->value])
            ->with(['lorry' => fn ($q) => $q->withoutGlobalScopes(), 'lorry.lorryCompany', 'jobSheet'])
            ->orderByDesc('id')
            ->first();
    }

    /** @return Collection<int, Payment> the CSN's COD collections not verified yet */
    private static function pendingPayments(ConsignmentNote $csn): Collection
    {
        return Payment::query()
            ->where('consignment_note_id', $csn->id)
            ->where('method', 'cod')
            ->where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->whereNull('reconciliation_status')->orWhere('reconciliation_status', 'pending'))
            ->get();
    }

    /**
     * @param  list<array{csn_ids: list<int>, received: float|int|string, driver_id?: int|string|null, method?: ?string}>  $lorries  one entry a lorry
     * @return Collection<int, CodHandIn> one record a lorry (they share a session code)
     */
    public function execute(array $lorries, User $actor, ?int $companyId, ?string $remarks = null): Collection
    {
        if ($lorries === []) {
            throw new InvalidArgumentException('Scan at least one CSN.');
        }

        return DB::transaction(function () use ($lorries, $actor, $companyId, $remarks): Collection {
            $session = now()->format('ymdHis').'-'.Str::lower(Str::random(6));
            $records = collect();

            foreach ($lorries as $group) {
                $rows = collect($group['csn_ids'] ?? [])->unique()->map(function ($id) use ($companyId): array {
                    $csn = ConsignmentNote::query()->withoutGlobalScopes()->findOrFail((int) $id);

                    return static::lookup((string) $csn->number, $companyId) + ['csn' => $csn];
                })->values();

                if ($rows->isEmpty()) {
                    continue;
                }

                $first = $rows->first();
                $lorryNo = $first['lorry_no'];

                if ($rows->pluck('lorry_key')->unique()->count() > 1) {
                    throw new InvalidArgumentException('The CSNs of '.$lorryNo.' are not all on the same lorry. Scan again.');
                }

                $driverId = (int) ($group['driver_id'] ?? 0) ?: (int) $first['driver_id'];
                $driver = $driverId ? Driver::query()->withoutGlobalScopes()->find($driverId) : null;

                if (! $driver) {
                    throw new InvalidArgumentException('Choose the driver of '.$lorryNo.'.');
                }

                if (! is_numeric($group['received'] ?? null)) {
                    throw new InvalidArgumentException('Key in the money received from '.$lorryNo.'.');
                }

                $expected = round((float) $rows->sum('due'), 2);
                $received = round((float) $group['received'], 2);

                if ($received < 0) {
                    throw new InvalidArgumentException('The money received from '.$lorryNo.' cannot be negative.');
                }

                // more than the lorry should bring: refused, staff check the amount (user, 19 Dec 2026)
                if ($received > $expected + 0.005) {
                    throw new InvalidArgumentException($lorryNo.' should hand in RM '.number_format($expected, 2).'. RM '.number_format($received, 2).' is more than that: check the amount.');
                }

                $shortage = max(0, round($expected - $received, 2));
                $csn = $first['csn'];

                $handIn = CodHandIn::query()->create([
                    'session_code' => $session,
                    'company_id' => $csn->company_id,
                    'source_branch_id' => $csn->source_branch_id,
                    'lorry_id' => $first['lorry_id'],
                    'lorry_no' => $lorryNo,
                    'lorry_company' => $first['lorry_company'],
                    'driver_id' => $driver->id,
                    'csn_count' => $rows->count(),
                    'expected_amount' => $expected,
                    'received_amount' => $received,
                    'method' => array_key_exists((string) ($group['method'] ?? ''), CodHandIn::METHODS) ? (string) $group['method'] : 'cash',
                    'shortage_amount' => $shortage,
                    'received_by' => $actor->id,
                    'remarks' => filled($remarks) ? trim((string) $remarks) : null,
                ]);

                foreach ($rows as $row) {
                    $note = $row['csn'];

                    // not marked delivered by the driver: marked now, with its COD collected
                    if (! $row['delivered'] && static::pendingPayments($note)->isEmpty()) {
                        $this->completeDelivery->execute(static::jobOf($note), $driver, [
                            'cod_amount_collected' => $row['due'],
                            'cod_payment_method' => 'Cash',
                            'remarks' => 'Marked delivered at the COD hand-in',
                        ], $actor);
                    }

                    foreach (static::pendingPayments($note->fresh()) as $payment) {
                        $this->verify->execute($payment, (float) $payment->amount, $actor, 'COD hand-in · lorry '.$lorryNo);
                        Payment::query()->whereKey($payment->id)->update(['cod_hand_in_id' => $handIn->id]);
                    }
                }

                // less than the lorry should bring: a Payment Voucher of the difference, always
                if ($shortage > 0) {
                    $voucher = PaymentVoucher::query()->create([
                        'number' => $this->numbering->next($csn->source_branch_id, DocumentType::PaymentVoucher),
                        'company_id' => $csn->company_id,
                        'source_branch_id' => $csn->source_branch_id,
                        'driver_id' => $driver->id,
                        'cod_hand_in_id' => $handIn->id,
                        'expected_amount' => $expected,
                        'received_amount' => $received,
                        'amount' => $shortage,
                        'reason' => 'COD shortage · lorry '.$lorryNo.' · '.$rows->count().' CSN'.($rows->count() > 1 ? 's' : ''),
                        'status' => 'issued',
                        'created_by' => $actor->id,
                    ]);
                    $handIn->update(['payment_voucher_id' => $voucher->id]);
                }

                $records->push($handIn->fresh());
            }

            if ($records->isEmpty()) {
                throw new InvalidArgumentException('Scan at least one CSN.');
            }

            return $records;
        });
    }
}
