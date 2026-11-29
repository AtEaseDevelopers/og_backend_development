<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\MasterData\Models\Uom;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\CreateOrderFromEnquiry;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Domains\Quotation\Models\PortalEnquiry;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Models\User;
use App\Support\CsnDocumentData;
use App\Support\ItemLabel;
use App\Support\Permissions;
use App\Support\QuotationMatrix;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The order, its CSN and documents show the size the customer or the admin entered, not the size band's range of the
 * price list (client, 29 Nov 2026). Dummy names only.
 */
class EnteredMeasurementTest extends TestCase
{
    use RefreshDatabase;

    private const BAND = 'Carton · L+W+H ≤ 149 cm · L ≤ 60 cm · up to 30 kg';

    private const ENTERED = 'Carton · L 40 × W 30 × H 20 cm · 12 kg';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Permissions::flush();
        ItemLabel::flush();
    }

    public function test_an_admin_order_and_its_csn_show_the_size_entered(): void
    {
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

        // a size band of the price list
        $band = Uom::query()->withoutGlobalScopes()->create([
            'code' => 'TEST_CARTON_149_30KG', 'name' => self::BAND, 'category' => Uom::MEASUREMENT, 'sub_category' => 'Carton',
            'max_lwh' => 149, 'max_length' => 60, 'max_weight' => 30, 'is_active' => true,
        ]);
        ItemLabel::flush();

        // Create order: the row is the band (its price), with the L, W, H and weight typed on it
        $item = ['item_name' => self::BAND, 'uom' => $band->code, 'catalog_key' => 'uom:'.$band->id, 'line_type' => 'uom', 'quantity' => 2, 'unit_price' => 10,
            'weight' => 12, 'dimensions' => ItemLabel::size(['length' => 40, 'width' => '30', 'height' => 20.0])];
        $this->assertSame('L 40 × W 30 × H 20 cm', $item['dimensions']);

        $pair = ['order_type' => 'term', 'consignor_name' => 'ACME INDUSTRIES', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'store', 'items' => [$item]];
        $order = app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $admin, $kl, $company)['orders']->first();

        // the order line is still the band (pricing, special price), and keeps the size entered
        $line = $order->lines()->where('item_name', self::BAND)->firstOrFail();
        $this->assertSame('L 40 × W 30 × H 20 cm', $line->dimensions);
        $this->assertSame(self::ENTERED, ItemLabel::of($line));

        // writing the lines again (a pricing save) keeps it
        $state = app(QuotationMatrix::class)->toFormState($order->fresh());
        app(QuotationMatrix::class)->sync($order, $state['matrix_columns'], $state['matrix_rows']);
        $this->assertSame('L 40 × W 30 × H 20 cm', $order->lines()->where('item_name', self::BAND)->value('dimensions'));

        // its CSN carries it: the CSN document and the CSN list read the size entered, not the range
        app(ExpressCounterOrder::class)->execute(collect([$order->fresh()]), $admin);
        $csn = ConsignmentNote::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->firstOrFail();
        $this->assertSame('L 40 × W 30 × H 20 cm', $csn->lines()->first()->dimensions);

        $document = json_encode(app(CsnDocumentData::class)->fromConsignmentNote($csn), JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('L 40 × W 30 × H 20 cm', $document);
        $this->assertStringNotContainsString('≤ 149', $document);

        $summary = implode(' ', array_map('strval', \Illuminate\Support\Arr::flatten(ConsignmentNoteResource::itemsSummary($csn->fresh('lines')))));
        $this->assertStringContainsString('L 40 × W 30 × H 20 cm', $summary);
        $this->assertStringNotContainsString('≤ 149', $summary);

        // the CSN PDF opens
        $this->get('/admin/'.$company->code.'/consignment-notes/'.$csn->id.'/pdf')->assertOk();

        // a band line saved before the size was kept: its product and weight, never the range
        $this->assertSame('Carton · 12 kg', ItemLabel::name(self::BAND, $band->code, null, 12));
        // a product that is not a size band keeps its name
        $this->assertSame('10 FT Lorry', ItemLabel::name('10 FT Lorry', '10_FT_LORRY', null, null));
    }

    public function test_a_portal_order_carries_the_size_the_customer_entered(): void
    {
        $user = User::query()->where('email', 'portal@demo.local')->firstOrFail();
        $customer = Customer::query()->findOrFail($user->approvedCustomerIds()->first());
        $this->actingAs($user, 'portal');
        $this->get('/portal/select-company')->assertRedirect('/portal');

        $this->post('/portal/enquiry', [
            'branch_id' => $customer->branch_id,
            'order_type' => 'cash',
            'service_type' => 'pickup',
            'payment_method' => 'bank_transfer',
            'pickup_address' => 'No. 1, Jalan Test',
            'pickup_date' => today()->addDays(2)->toDateString(),
            'destinations' => [['consignee_name' => 'Contoh', 'address' => 'No. 8, Jalan Contoh', 'drop_off_type' => 'other']],
            'items' => [['kind' => 'measurement', 'sub_category' => 'Carton', 'item_name' => 'Carton', 'quantity' => 2, 'length' => 35, 'width' => 25.5, 'height' => 20, 'weight' => 8]],
            'contacts' => [['name' => 'Ali', 'phone' => '012']],
            'declaration' => 1,
        ])->assertSessionHasNoErrors();

        $enquiry = PortalEnquiry::query()->latest('id')->firstOrFail();
        $item = app(CreateOrderFromEnquiry::class)->pairsFromPayload($enquiry)[0]['items'][0];

        // what the customer typed, as the order's line will show it
        $this->assertSame('L 35 × W 25.5 × H 20 cm', $item['dimensions']);
        $this->assertSame('Carton · L 35 × W 25.5 × H 20 cm · 8 kg', ItemLabel::name($item['item_name'], $item['uom'], $item['dimensions'], $item['weight']));
    }
}
