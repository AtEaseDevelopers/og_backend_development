<?php

namespace App\Console\Commands;

use App\Domains\Billing\Actions\RecordCodHandIn;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Test data for the Daily COD Closing report and its PDF (user, 22 Dec 2026): for each of the last days it makes test
 * COD orders with dummy names, puts their CSNs on lorries (dated a day or two before, as CSNs of several days are
 * handed in on one day) and saves the lorries' COD hand-ins of that day - cash and bank in, one lorry a day short
 * (a Payment Voucher). Real records: run it only where test data is wanted; --dry-run shows the result and keeps
 * nothing.
 */
class DemoCodHandInsCommand extends Command
{
    protected $signature = 'og:demo-cod-hand-ins
        {--company=KL : the company code}
        {--days=5 : how many days, ending today}
        {--customer= : the customer code the test orders are for (default: the first customer of the company)}
        {--dry-run : show what would be made and keep nothing}
        {--force : do not ask before making the records}';

    protected $description = 'Test data: COD orders on lorries and their COD hand-ins over the last days, for the Daily COD Closing report';

    private const CONSIGNEES = ['ACME INDUSTRIES', 'BETA SUPPLIES', 'ZEBRA HARDWARE'];

    public function handle(): int
    {
        $company = Company::query()->where('code', strtoupper((string) $this->option('company')))->first();
        if (! $company) {
            $this->error('No company with the code '.$this->option('company').'.');

            return self::FAILURE;
        }

        $branch = $company->branch;
        $admin = User::query()->where('is_hq', true)->orderBy('id')->first();
        $customer = Customer::query()->where('company_id', $company->id)
            ->when($this->option('customer'), fn ($q, $code) => $q->where('code', $code))
            ->orderBy('id')->first();
        $lorries = Lorry::query()->withoutGlobalScopes()->where('is_active', true)->where('company_id', $company->id)->orderBy('id')->limit(3)->get();
        $driver = Driver::query()->withoutGlobalScopes()->where('company_id', $company->id)->orderBy('id')->first()
            ?? Driver::query()->withoutGlobalScopes()->orderBy('id')->first();

        foreach (['a branch' => $branch, 'an HQ user' => $admin, 'a customer' => $customer, 'an active lorry' => $lorries->first(), 'a driver' => $driver] as $what => $found) {
            if (! $found) {
                $this->error('The company '.$company->code.' has no '.substr($what, strpos($what, ' ') + 1).': nothing made.');

                return self::FAILURE;
            }
        }

        $days = max(1, min(14, (int) $this->option('days')));
        $dry = (bool) $this->option('dry-run');
        $this->line('Company '.$company->code.' · customer '.$customer->code.' '.$customer->company_name.' · '.$lorries->count().' lorr'.($lorries->count() > 1 ? 'ies' : 'y').' · '.$days.' day(s)'.($dry ? ' · DRY RUN' : ''));

        if (! $dry && ! $this->option('force') && ! $this->confirm('This makes real test COD orders, CSNs and COD hand-ins. Go on?')) {
            return self::SUCCESS;
        }

        // the order pages' actions read the signed-in user and the company worked in
        Auth::guard('web')->login($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $today = Carbon::now()->startOfDay();
        DB::beginTransaction();

        try {
            for ($back = $days - 1; $back >= 0; $back--) {
                $day = $today->copy()->subDays($back);
                $groups = [];

                foreach ($lorries as $index => $lorry) {
                    $csnIds = [];
                    // two CSNs a lorry, the second one of an earlier day
                    foreach ([0, 1 + ($index % 2)] as $n => $daysBefore) {
                        Carbon::setTestNow($day->copy()->subDays($daysBefore)->setTime(9 + $index, 10 * $n));
                        $csnIds[] = $this->codCsn($lorry, 40 + 15 * (($back + $index + $n) % 5), $customer, $admin, $branch, $company, self::CONSIGNEES[($index + $n) % 3])->id;
                    }
                    $groups[] = ['lorry' => $lorry, 'csn_ids' => $csnIds];
                }

                // the hand-ins of the day: bank in for every second lorry, the first lorry RM 10 short
                Carbon::setTestNow($day->copy()->setTime(16, 30));
                $lines = [];
                foreach ($groups as $index => $group) {
                    $due = round((float) ConsignmentNote::query()->withoutGlobalScopes()->whereIn('id', $group['csn_ids'])->get()
                        ->sum(fn (ConsignmentNote $csn) => RecordCodHandIn::lookup((string) $csn->number, $company->id)['due']), 2);
                    $lines[] = [
                        'csn_ids' => $group['csn_ids'],
                        'received' => $index === 0 ? max(0, $due - 10) : $due,
                        'driver_id' => $driver->id,
                        'method' => $index % 2 === 1 ? 'bank_in' : 'cash',
                    ];
                }

                $records = app(RecordCodHandIn::class)->execute($lines, $admin, $company->id, 'Test data (og:demo-cod-hand-ins)');
                foreach ($records as $record) {
                    $this->info($day->format('d/m/Y').' · '.$record->lorry_no.' · '.$record->methodLabel().' · '.$record->csn_count.' CSNs · should RM '.number_format((float) $record->expected_amount, 2)
                        .' · received RM '.number_format((float) $record->received_amount, 2).((float) $record->shortage_amount > 0 ? ' · short RM '.number_format((float) $record->shortage_amount, 2).' (Payment Voucher)' : ''));
                }
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Carbon::setTestNow();
            $this->error('Nothing made: '.$e->getMessage());

            return self::FAILURE;
        }

        Carbon::setTestNow();

        if ($dry) {
            DB::rollBack();
            $this->warn('Dry run: nothing was kept.');

            return self::SUCCESS;
        }

        DB::commit();
        $this->info('Done. Open Reports > Daily COD Closing and pick a date.');

        return self::SUCCESS;
    }

    private function codCsn(Lorry $lorry, float $price, Customer $customer, User $admin, $branch, Company $company, string $consignee): ConsignmentNote
    {
        $pair = [
            'order_type' => 'cod', 'consignor_name' => $customer->company_name, 'consignee_name' => $consignee, 'consignee_address' => 'Testville', 'service_type' => 'pickup',
            'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => $price]],
        ];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $admin->id, 'pairs' => [$pair]], $admin, $branch, $company)['orders'];
        app(ExpressCounterOrder::class)->execute($records, $admin);
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
        ConsignmentNoteResource::runAssignAndSubsheets($csn, ['lorry_id' => $lorry->id], notify: false);

        return $csn->fresh();
    }
}
