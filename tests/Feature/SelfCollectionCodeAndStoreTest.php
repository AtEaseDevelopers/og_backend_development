<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\Store;
use App\Domains\MasterData\Models\TransferCode;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Models\User;
use App\Support\CsnDocumentData;
use App\Support\Permissions;
use App\Support\PortalOrderRow;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Self Collection (client, 29 Dec 2026): the CSN takes the own collection code O by itself, shown beside its number,
 * and the CSN and the bill print "SELF COLLECTION: <store>" under the consignee. Portal: an order has "View order form" in
 * its menu.
 */
class SelfCollectionCodeAndStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_self_collection_csn_has_code_o_and_prints_its_store(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000, 'default_order_type' => 'term']);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $own = TransferCode::query()->firstOrCreate(['code' => 'O'], ['name' => 'Own collection', 'type' => 'transfer', 'is_active' => true]);
        $store = Store::query()->withoutGlobalScopes()->create(['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'TS1', 'name' => 'Test Store One', 'address' => '1 Jalan Test, Testville', 'is_active' => true]);

        $make = function (array $more) use ($customer, $sales, $admin, $kl, $company): ConsignmentNote {
            $pair = ['order_type' => 'term', 'consignor_name' => 'ACME INDUSTRIES', 'consignee_name' => 'BETA SUPPLIES', 'consignee_address' => 'Testville', 'service_type' => 'store',
                'items' => [['item_name' => 'Test Carton', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 100]]] + $more;
            $records = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders'];
            app(ExpressCounterOrder::class)->execute($records, $admin);

            return ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $records->first()->id)->firstOrFail();
        };

        // Self Collection: code O on the CSN itself
        $collect = $make(['consignee_mode' => 'store', 'consignee_store_id' => $store->id]);
        $this->assertSame($own->id, (int) $collect->transfer_code_id);
        $this->assertSame('O', $collect->transferCode->code);
        // no subsheet beside the code (client, 31 Dec 2026); an older CSN's O subsheet without a lorry is not listed
        $this->assertFalse($collect->subsheets()->exists());
        $old = \App\Domains\Dispatch\Models\Subsheet::query()->create(['consignment_note_id' => $collect->id, 'number' => $collect->number.'O', 'transfer_code' => 'O', 'task_type' => 'transfer']);
        $this->assertSame('', \App\Filament\Resources\ConsignmentNoteResource::subsheetLines($collect->fresh()->load('subsheets', 'transferCode')));

        // a store with its own collection code (client, 31 Dec 2026: JB Store JO ...): the CSN takes that code, not O;
        // the migration made KL's JO with the sheet's shares - 40 / 40, and 80 / 20 for more than RM 200
        ob_start();
        (require database_path('migrations/2026_12_31_100000_own_collection_codes.php'))->up(); // the companies are seeded after the migrations
        ob_end_clean();
        $jo = TransferCode::query()->where('code', 'JO')->firstOrFail();
        $this->assertSame(['main' => 40.0, 'sub' => 40.0, 'over' => false], $jo->sharesFor(200));
        $this->assertSame(['main' => 80.0, 'sub' => 20.0, 'over' => true], $jo->sharesFor(200.01));
        $this->assertSame(80.0, TransferCode::query()->where('code', 'MO')->firstOrFail()->sharesFor(50)['main']);
        $store->update(['own_collection_code' => 'JO']);
        $byStore = $make(['consignee_mode' => 'store', 'consignee_store_id' => $store->id]);
        $this->assertSame('JO', $byStore->transferCode->code);
        $this->assertFalse($byStore->subsheets()->exists());
        // a code the company does not have: O
        $store->update(['own_collection_code' => 'ZZ']);
        $this->assertSame('O', $make(['consignee_mode' => 'store', 'consignee_store_id' => $store->id])->transferCode->code);

        // the CSN and the bill line name the store
        $consignees = app(CsnDocumentData::class)->consignees($collect);
        $this->assertSame('SELF COLLECTION: TEST STORE ONE', $consignees[0]['collect_at']);
        $this->assertStringContainsString('SELF COLLECTION: TEST STORE ONE', view('documents.consignment-note', app(CsnDocumentData::class)->fromConsignmentNote($collect))->render());

        // a Deliver order: no code, no line
        $deliver = $make([]);
        $this->assertNull($deliver->transfer_code_id);
        $this->assertArrayNotHasKey('collect_at', app(CsnDocumentData::class)->consignees($deliver)[0]);

        // portal menu: the order's own order form opens from its row, and its page renders
        $order = $deliver->quotation;
        $link = collect(PortalOrderRow::forQuotation($order)['actions'])->firstWhere('label', 'View order form');
        $this->assertNotNull($link);
        $this->assertTrue($link['new_tab']);
        $this->assertStringContainsString('/enquiry/'.$order->portal_enquiry_id.'/pdf', $link['url']);

        // ... and as a button at the top right of the order's and the delivery's page
        $buttons = view('portal.partials.document-buttons', ['order' => $order, 'back' => '/back'])->render();
        $this->assertStringContainsString('View order form', $buttons);
        $this->assertStringContainsString('/enquiry/'.$order->portal_enquiry_id.'/pdf', $buttons);
        $this->assertStringContainsString('Back', view('portal.partials.document-buttons', ['order' => null, 'back' => '/back'])->render());

        $enquiry = $order->portalEnquiry;
        $html = view('pdf.portal-enquiry', ['enquiry' => $enquiry, 'payload' => (array) $enquiry->payload, 'number' => $enquiry->order_number,
            'kinds' => \App\Domains\MasterData\Models\Uom::CATEGORIES, 'dropOffTypes' => \App\Support\DropOffTypes::options()])->render();
        $this->assertStringContainsString('BETA SUPPLIES', $html);
    }
}
