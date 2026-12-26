<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Actions\ResolveJobSheet;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** A lorry with Trip 1 and Trip 2 open: the user picks the trip, and the CSN shows which one (user, 26 Nov 2026). */
class TripChoiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_user_chooses_the_trip_and_the_csn_shows_it(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $lorry = Lorry::query()->where('is_active', true)->where('company_id', $company->id)->firstOrFail();
        $today = now()->toDateString();
        $trip1 = app(ResolveJobSheet::class)->forLorry($lorry, $today, null, $company->id);
        $trip2 = app(ResolveJobSheet::class)->forLorry($lorry, $today, null, $company->id, newTrip: true);

        // both trips offered, the latest first
        $this->assertSame([$trip2->id, $trip1->id], ConsignmentNoteResource::openTrips($lorry->id)->keys()->all());

        $pair = ['order_type' => 'term', 'consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 10]]];
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
        app(ExpressCounterOrder::class)->execute($records, $admin);
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();

        // put on Trip 1 though Trip 2 is the latest
        ConsignmentNoteResource::runAssignAndSubsheets($csn, ['lorry_id' => $lorry->id, 'job_sheet_id' => $trip1->id], notify: false);
        $this->assertSame($trip1->id, (int) $csn->deliveryOrder()->first()->job_sheet_id);

        // moved to Trip 2 on the same lorry
        ConsignmentNoteResource::assignSelection(collect([$csn->fresh()]), collect(), ['lorry_id' => $lorry->id, 'job_sheet_id' => $trip2->id]);
        $this->assertSame($trip2->id, (int) $csn->deliveryOrder()->first()->job_sheet_id);
        $this->assertSame(0, $trip1->tasks()->count());

        // the CSN page and the list show the trip
        $this->assertStringContainsString($trip2->tripLabel().' ', (string) app(\App\Support\CsnViewData::class)->for($csn->fresh())['delivery'][0]['job_sheet']);
        // and the job is a link to its page in Job Management (user, 25 Dec 2026)
        $this->assertStringEndsWith('/job-sheets/'.$trip2->id, (string) app(\App\Support\CsnViewData::class)->for($csn->fresh())['delivery'][0]['job_url']);
        // and on the job's page each CSN number is a link to the CSN's page (client, 26 Dec 2026)
        $jobRows = collect(app(\App\Support\JobSheetViewData::class)->for($trip2->fresh())['grouped_tasks'] ?? [])->flatMap(fn ($group) => $group['rows'] ?? []);
        $this->assertStringEndsWith('/consignment-notes/'.$csn->id, (string) $jobRows->firstWhere('csn_number', $csn->number)['csn_url']);
        // not for a user who may not open CSN management
        $this->actingAs(User::factory()->create(), 'web');
        Permissions::flush();
        $this->assertNull(\App\Support\CsnLink::url($csn));
        $this->actingAs($admin, 'web');
        Permissions::flush();
        // a Pickup order: its pickup task may go on the lorry that already carries the CSN (user, 28 Nov 2026)
        $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [['service_type' => 'pickup'] + $pair]], $admin, $kl, $company)['orders'];
        app(ExpressCounterOrder::class)->execute($records, $admin);
        $pickup = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
        $this->assertSame(1, $pickup->subsheets()->where('task_type', 'incoming_psi')->count());
        ConsignmentNoteResource::runAssignAndSubsheets($pickup, ['lorry_id' => $lorry->id], notify: false);
        ConsignmentNoteResource::assignSelection(collect(), $pickup->subsheets()->get(), ['lorry_id' => $lorry->id, 'task_type' => 'incoming_psi']);
        $this->assertSame($lorry->id, (int) $pickup->subsheets()->first()->sub_lorry_id);

        $this->assertStringContainsString('T'.$trip2->trip_no, (string) ConsignmentNoteResource::numberColumnNotes($csn->fresh()->load('deliveryOrder.lorry', 'deliveryOrder.jobSheet')));
    }
}
