<?php

namespace Tests\Feature;

use App\Domains\Integration\Services\QuotationOcrParser;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Models\OcrUpload;
use App\Filament\Pages\CreateOrder;
use App\Filament\Resources\OcrUploadResource\Pages\ListOcrUploads;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Upload Delivery Order (user, 26 Nov 2026): the customer's DO fills Create order. Dummy names only. */
class UploadDeliveryOrderTest extends TestCase
{
    use RefreshDatabase;

    private const DO_TEXT = "ACME INDUSTRIES SDN BHD\nNo. 1, Jalan Demo, 41000 Klang, Selangor\nDELIVERY ORDER\nDO No: DO-24017\nDate: 20/11/2026\nDeliver To: ZEBRA HARDWARE SDN BHD\nLot 5, Jalan Contoh\n47000 Sungai Buloh, Selangor\nAttn: Ali\nSteel Pipe 12 50.00\nCarton Box 3 10.00";

    public function test_the_do_number_and_deliver_to_are_read(): void
    {
        $data = app(QuotationOcrParser::class)->parse(self::DO_TEXT, 'x.pdf');

        $this->assertSame('ACME INDUSTRIES SDN BHD', $data['customer_name']);
        $this->assertSame('DO-24017', $data['do_number']);
        $this->assertSame('ZEBRA HARDWARE SDN BHD', $data['consignee_name']);
        $this->assertSame("Lot 5, Jalan Contoh\n47000 Sungai Buloh, Selangor", $data['deliver_to_address']);
        $this->assertSame(['Steel Pipe', 'Carton Box'], array_column($data['lines'], 'item_name'));
    }

    public function test_create_order_is_filled_from_the_delivery_order(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['company_name' => 'ACME INDUSTRIES SDN BHD']);
        $staff = User::query()->where('is_hq', true)->firstOrFail();

        $upload = OcrUpload::query()->create([
            'company_id' => $company->id, 'branch_id' => $kl->id, 'uploaded_by' => $staff->id, 'file_path' => 'ocr-uploads/x.pdf',
            'original_filename' => 'acme-do.pdf', 'status' => 'pending_review',
            'extracted_data' => app(QuotationOcrParser::class)->parse(self::DO_TEXT, 'ocr-uploads/x.pdf'),
        ]);

        $this->actingAs($staff, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // the upload page is the upload field only
        Livewire::test(ListOcrUploads::class)->assertSee('Upload Delivery Order')->assertDontSee('Active Queue');

        Livewire::withQueryParams(['from_do' => $upload->id])->test(CreateOrder::class)
            ->assertSee('Filled from the Delivery Order acme-do.pdf')
            ->assertSet('orders.0.form.customer_id', (string) $customer->id)
            ->assertSet('orders.0.pairs.0.consignee_name', 'ZEBRA HARDWARE SDN BHD')
            ->assertSet('orders.0.pairs.0.customer_do_number', 'DO-24017')
            // the postcode, town and state read off the document show in the boxes under the address
            ->assertSet('orders.0.pairs.0.drop_off_location', 'Lot 5, Jalan Contoh')->assertSet('orders.0.pairs.0.drop_off_postcode', '47000')
            ->assertSet('orders.0.pairs.0.drop_off_city', 'Sungai Buloh')->assertSet('orders.0.pairs.0.drop_off_state', 'Selangor')
            ->assertSet('orders.0.pairs.0.items.0.item_name', 'Steel Pipe')
            ->assertSet('orders.0.pairs.0.items.0.quantity', 12)
            ->assertSet('orders.0.pairs.0.items.1.item_name', 'Carton Box');
    }

    /** A consignee saved in Master Data is picked by its name on the DO: its PIC, telephone and address fill the block (client, 24 Dec 2026). */
    public function test_a_saved_consignee_is_picked_from_the_delivery_order(): void
    {
        $this->seed();
        Permissions::flush();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $staff = User::query()->where('is_hq', true)->firstOrFail();
        $saved = \App\Domains\MasterData\Models\ConsignorConsignee::query()->create([
            'company_id' => $company->id, 'name' => 'Zebra Hardware Sdn Bhd', 'type' => 'consignee', 'is_active' => true,
            'address' => '9 Jalan Demo', 'postcode' => '81800', 'city' => 'Testville', 'state' => 'Johor', 'pic_name' => 'Person A', 'phone' => '0123456789',
        ]);
        $upload = OcrUpload::query()->create([
            'company_id' => $company->id, 'branch_id' => $kl->id, 'uploaded_by' => $staff->id, 'file_path' => 'ocr-uploads/x.pdf',
            'original_filename' => 'acme-do.pdf', 'status' => 'pending_review',
            'extracted_data' => app(QuotationOcrParser::class)->parse(self::DO_TEXT, 'ocr-uploads/x.pdf'),
        ]);

        $this->actingAs($staff, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        Livewire::withQueryParams(['from_do' => $upload->id])->test(CreateOrder::class)
            ->assertSet('orders.0.pairs.0.consignee_party_id', (string) $saved->id)
            ->assertSet('orders.0.pairs.0.consignee_name', 'Zebra Hardware Sdn Bhd')
            ->assertSet('orders.0.pairs.0.consignee_pic_name', 'Person A')
            ->assertSet('orders.0.pairs.0.consignee_pic_phone', '0123456789')
            // the saved consignee's own address, not the one read off the DO
            ->assertSet('orders.0.pairs.0.drop_off_location', '9 Jalan Demo')->assertSet('orders.0.pairs.0.drop_off_postcode', '81800')
            ->assertSet('orders.0.pairs.0.drop_off_city', 'Testville')->assertSet('orders.0.pairs.0.drop_off_state', 'Johor')
            ->assertSet('orders.0.pairs.0.customer_do_number', 'DO-24017');
    }
}
