<?php

namespace App\Console\Commands;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Delivery\Actions\CompleteDelivery;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\MasterData\Models\Driver;
use App\Enums\DeliveryOrderStatus;
use Illuminate\Console\Command;

/**
 * For testing COD Reconciliation before the driver app is ready (user, 12 Dec 2026): does what the driver app does on
 * delivery - each COD CSN already on a lorry is marked delivered and its COD is recorded as collected in full by the
 * lorry's driver. The collections then wait on Billing > COD Reconciliation; verified with a smaller amount there, a
 * Payment Voucher of the shortage is made. Real records: run it only where test data is wanted.
 */
class DemoCodCollectionsCommand extends Command
{
    protected $signature = 'og:demo-cod-collections {--limit=5 : how many COD CSNs to deliver} {--csn= : one CSN number only}';

    protected $description = 'Test data: mark COD CSNs on a lorry as delivered with their COD collected (as the driver app will)';

    public function handle(CompleteDelivery $complete): int
    {
        $jobs = DeliveryOrder::query()->withoutGlobalScopes()
            ->whereNotIn('status', [DeliveryOrderStatus::Delivered->value, DeliveryOrderStatus::Failed->value, DeliveryOrderStatus::Cancelled->value])
            ->whereHas('consignmentNote', fn ($q) => $q->withoutGlobalScopes()->where('billing_type', 'cod')
                ->when($this->option('csn'), fn ($w, $number) => $w->where('number', $number)))
            ->with(['consignmentNote' => fn ($q) => $q->withoutGlobalScopes(), 'jobSheet', 'lorry'])
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->get();

        if ($jobs->isEmpty()) {
            $this->warn('No COD CSN on a lorry waits for delivery. Create a COD order, confirm it and assign its CSN to a lorry first.');

            return self::SUCCESS;
        }

        foreach ($jobs as $job) {
            $csn = $job->consignmentNote;
            $driverId = $job->driver_id ?: $job->jobSheet?->driver_id ?: $job->lorry?->default_driver_id;
            $driver = $driverId ? Driver::query()->withoutGlobalScopes()->find($driverId) : null;
            // test data: a lorry without a driver takes any driver of the company
            $driver ??= Driver::query()->withoutGlobalScopes()->when($csn?->company_id, fn ($q, $id) => $q->where('company_id', $id))->orderBy('id')->first()
                ?? Driver::query()->withoutGlobalScopes()->orderBy('id')->first();

            if (! $csn instanceof ConsignmentNote || ! $driver) {
                $this->warn(($csn?->number ?? 'DO '.$job->number).': skipped, there is no driver.');

                continue;
            }

            try {
                $due = $complete->codDue($csn);
                $complete->execute($job, $driver, [
                    'recipient_name' => 'TEST RECIPIENT',
                    'cod_amount_collected' => $due,
                    'cod_payment_method' => 'Cash',
                    'remarks' => 'Test data (og:demo-cod-collections)',
                    'client_uuid' => 'demo-cod-'.$job->id,
                ], \App\Models\User::query()->where('driver_id', $driver->id)->first() ?? \App\Models\User::query()->orderBy('id')->first());
                $this->info($csn->number.': delivered by '.$driver->name.', COD RM '.number_format($due, 2).' collected');
            } catch (\Throwable $e) {
                $this->error($csn->number.': '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
