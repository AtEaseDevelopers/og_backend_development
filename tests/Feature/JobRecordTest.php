<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Actions\AssignCsnToLorry;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use setasign\Fpdi\Fpdi;
use setasign\Fpdi\PdfParser\StreamReader;
use Tests\TestCase;

/** A job is a hard record (client, 26 Nov 2026): its lorry, driver and attendant stay as they were; jobs print together. */
class JobRecordTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_job_keeps_its_crew_and_several_jobs_print_in_one_pdf(): void
    {
        $this->seed();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $staff = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);
        $lorries = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->take(2)->get();
        $this->assertCount(2, $lorries);
        $driver = Driver::query()->create(['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'TD1', 'name' => 'ALI DRIVER', 'phone' => '0100000001', 'attendant_name' => 'ABU HELPER', 'attendant_phone' => '0100000002', 'is_active' => true]);

        $this->actingAs($staff, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $job = function (Lorry $lorry, ?int $driverId) use ($customer, $sales, $staff, $kl, $company) {
            $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 10]]];
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $staff, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $staff);
            $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();

            return app(AssignCsnToLorry::class)->execute($csn, $lorry, today()->toDateString(), $driverId, $staff)->jobSheet;
        };

        $first = $job($lorries[0], $driver->id);
        $this->assertSame('ALI DRIVER', $first->driver_name);
        $this->assertSame('0100000001', $first->driver_phone);
        $this->assertSame('ABU HELPER', $first->attendant_name);
        $this->assertSame($lorries[0]->registration_no, $first->lorry_no);

        // Master Data changes: the job made before keeps what it had
        $driver->update(['name' => 'ALI RENAMED', 'attendant_phone' => '0199999999']);
        $this->assertSame('ALI DRIVER', $first->fresh()->driver_name);
        $this->assertSame('0100000002', $first->fresh()->attendant_phone);

        // the next job takes the new details
        $second = $job($lorries[1], $driver->id);
        $this->assertSame('ALI RENAMED', $second->driver_name);

        // ticked jobs print in one PDF
        $pages = fn (string $pdf) => (new Fpdi)->setSourceFile(StreamReader::createByString($pdf));
        $one = $this->get(route('filament.admin.job-sheets.pdf', ['tenant' => $company, 'jobSheet' => $first->id]))->assertOk()->getContent();
        $both = $this->get(route('filament.admin.job-sheets.pdf', ['tenant' => $company, 'jobSheet' => $first->id, 'ids' => $first->id.','.$second->id]))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertSame(2 * $pages($one), $pages($both));
    }
}
