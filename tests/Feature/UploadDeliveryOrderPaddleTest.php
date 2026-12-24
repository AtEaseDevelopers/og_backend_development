<?php

namespace Tests\Feature;

use App\Domains\Integration\Services\PaddleOcrReader;
use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\Quotation\Models\OcrUpload;
use App\Filament\Pages\CreateOrder;
use App\Filament\Resources\OcrUploadResource\Pages\ListOcrUploads;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Upload Delivery Order with PaddleOCR (user, 2 Dec 2026): the upload is read in the background while the page waits,
 * what was read is shown to check - with the box read again on request - and Create order opens with it.
 */
class UploadDeliveryOrderPaddleTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_scanned_delivery_order_is_read_checked_and_opens_create_order(): void
    {
        $this->seed();
        Permissions::flush();
        Storage::fake('local');
        // PaddleOCR alone, whatever this computer's .env says about Google Vision
        config(['og.ocr.paddle_command' => 'reader {script} {input} {output}', 'og.ocr.google_vision_key' => null]);

        // the reader itself is not run here: it answers with what PaddleOCR gives for a page, and for the box
        $reader = new class extends PaddleOcrReader
        {
            public array $started = [];

            public function start(string $input, string $output): void
            {
                $this->started[] = $output;
            }

            public function result(string $output): ?array
            {
                $line = fn (string $text, float $x, float $y, float $score = 1.0) => ['text' => $text, 'score' => $score, 'box' => [$x, $y, $x + 0.2, $y + 0.012]];

                return $this->started === [] ? null : ['width' => 1000, 'height' => 1400, 'image' => 'read.jpg', 'lines' => [
                    $line('ACME INDUSTRIES SDN BHD', 0.3, 0.05),
                    $line('DELIVERY ORDER', 0.6, 0.15),
                    $line('Ship To:', 0.1, 0.19),
                    $line('ZED RECEIVER ENTERPRISE', 0.1, 0.21),
                    $line('12 Jalan Contoh, 81100 Johor Bahru', 0.1, 0.225),
                    $line('D/O No.', 0.6, 0.2),
                    $line('DO-5521', 0.8, 0.2),
                    $line('Total=12', 0.3, 0.55, 0.9),
                ]];
            }

            public function run(string $input, string $output, int $seconds = 240): array
            {
                return ['width' => 300, 'height' => 100, 'image' => 'box.jpg', 'lines' => [['text' => '3 PLT', 'score' => 0.8, 'box' => [0.1, 0.1, 0.5, 0.5]]]];
            }
        };
        $this->app->instance(PaddleOcrReader::class, $reader);

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        $page = Livewire::test(ListOcrUploads::class)
            ->set('uploadFile', UploadedFile::fake()->create('do.pdf', 200, 'application/pdf'))
            ->call('processUpload')
            ->assertHasNoErrors()
            ->assertSee('Reading the Delivery Order');

        $upload = OcrUpload::query()->latest('id')->firstOrFail();
        $this->assertCount(1, $reader->started);
        $page->assertSet('readingId', $upload->id)
            // the result is there: Create order opens at once, filled with it (client, 24 Dec 2026: no check screen)
            ->call('pollReading')
            ->assertSet('readingId', null)
            ->assertSet('reviewId', $upload->id)
            // neither company is in Master Data: asked first (client, 24 Dec 2026); "no" goes on without adding them
            ->assertNoRedirect()
            ->assertSee('Not in Master Data yet')
            ->assertSet('newParties.0.role', 'consignor')->assertSet('newParties.0.name', 'ACME INDUSTRIES SDN BHD')
            ->assertSet('newParties.1.role', 'consignee')->assertSet('newParties.1.name', 'ZED RECEIVER ENTERPRISE')
            ->call('answerNewParties', false)
            ->assertSet('newParties', [])
            ->assertRedirect(CreateOrder::getUrl(['from_do' => $upload->id]))
            ->assertSet('review.customer_name', 'ACME INDUSTRIES SDN BHD')
            ->assertSet('review.consignee_name', 'ZED RECEIVER ENTERPRISE')
            ->assertSet('review.address', '12 Jalan Contoh, 81100 Johor Bahru')
            ->assertSet('review.do_number', 'DO-5521')
            ->assertSet('review.quantity', '12');

        $this->assertFalse(\App\Domains\MasterData\Models\ConsignorConsignee::query()->where('name', 'like', 'ZED RECEIVER%')->exists());

        // "yes": both are added to Master Data → Consignor / Consignee, and Create order picks them
        $yes = OcrUpload::query()->create(array_merge($upload->only(['company_id', 'branch_id', 'uploaded_by', 'file_path', 'original_filename']), ['status' => 'pending_review', 'extracted_data' => $upload->extracted_data]));
        Livewire::test(ListOcrUploads::class)
            ->set('reviewId', $yes->id)
            ->set('review', ['customer_name' => 'BETA SUPPLIES SDN BHD', 'consignee_name' => 'ZEBRA HARDWARE TRADING', 'consignee_phone' => '0123456789', 'address' => '9 Jalan Demo, 81800 Testville, Johor', 'do_number' => 'DO-77', 'quantity' => '2', 'note' => ''])
            ->set('newParties', [
                ['role' => 'consignor', 'name' => 'BETA SUPPLIES SDN BHD', 'address' => '', 'phone' => ''],
                ['role' => 'consignee', 'name' => 'ZEBRA HARDWARE TRADING', 'address' => '9 Jalan Demo, 81800 Testville, Johor', 'phone' => '0123456789'],
            ])
            ->call('answerNewParties', true)
            ->assertRedirect(CreateOrder::getUrl(['from_do' => $yes->id]));

        $consignor = \App\Domains\MasterData\Models\ConsignorConsignee::query()->where('name', 'BETA SUPPLIES SDN BHD')->firstOrFail();
        $consignee = \App\Domains\MasterData\Models\ConsignorConsignee::query()->where('name', 'ZEBRA HARDWARE TRADING')->firstOrFail();
        $this->assertSame(['consignor', 'consignee'], [$consignor->type, $consignee->type]);
        $this->assertSame(['9 Jalan Demo', '81800', 'Testville', 'Johor', '0123456789'], [$consignee->address, $consignee->postcode, $consignee->city, $consignee->state, $consignee->phone]);

        Livewire::withQueryParams(['from_do' => $yes->id])->test(CreateOrder::class)
            ->assertSet('orders.0.pairs.0.consignor_party_id', (string) $consignor->id)
            ->assertSet('orders.0.pairs.0.consignee_party_id', (string) $consignee->id)
            ->assertSet('orders.0.pairs.0.consignee_name', 'ZEBRA HARDWARE TRADING')
            ->assertSet('orders.0.pairs.0.drop_off_location', '9 Jalan Demo')
            ->assertSet('orders.0.pairs.0.drop_off_postcode', '81800');

        // "Read inside the box": the piece cut out by the browser is read, its text and quantity fill the boxes
        $pixel = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
        $page->call('readBox', $pixel, [0.2, 0.5, 0.3, 0.1])
            ->assertSet('review.note', '3 PLT')
            ->assertSet('review.quantity', '3')
            ->assertSet('reviewArea', [0.2, 0.5, 0.3, 0.1])
            // something that is not a picture is refused
            ->call('readBox', 'data:image/png;base64,'.base64_encode('not a picture'), [0, 0, 1, 1])
            ->assertSet('review.note', '3 PLT')
            // corrected by the user, then opened
            ->set('review.consignee_name', 'ZED RECEIVER SDN BHD')
            ->call('openOrderFromReview')
            ->assertRedirect(CreateOrder::getUrl(['from_do' => $upload->id]));

        $data = $upload->fresh()->extracted_data;
        $this->assertSame('ZED RECEIVER SDN BHD', $data['consignee_name']);
        $this->assertSame('3 PLT', $data['lines'][0]['item_name']);
        $this->assertEquals(3, $data['lines'][0]['quantity']);

        // Create order: filled from it (no such customer here: named as missing)
        Livewire::withQueryParams(['from_do' => $upload->id])->test(CreateOrder::class)
            ->assertSet('orders.0.pairs.0.consignee_name', 'ZED RECEIVER SDN BHD')
            ->assertSet('orders.0.pairs.0.customer_do_number', 'DO-5521')
            ->assertSet('orders.0.pairs.0.items.0.item_name', '3 PLT')
            ->assertSet('orders.0.pairs.0.items.0.quantity', 3);

        // the rows of the item table, one item a row (user, 19 Dec 2026): they are the order's items, not the note
        Livewire::test(ListOcrUploads::class)
            ->set('reviewId', $upload->id)
            ->set('review.consignee_name', 'ZED RECEIVER SDN BHD')
            ->set('review.note', '3 PLT')
            ->set('reviewItems', [['item_name' => 'Test Carton (CTN)', 'quantity' => '10'], ['item_name' => '', 'quantity' => '5'], ['item_name' => 'Test Drum', 'quantity' => '2']])
            ->assertSee('Items (3)')
            ->call('addReviewItem')
            ->call('removeReviewItem', 3)
            ->call('openOrderFromReview')
            ->assertRedirect(CreateOrder::getUrl(['from_do' => $upload->id]));

        $this->assertSame(['Test Carton (CTN)', 'Test Drum'], array_column($upload->fresh()->extracted_data['lines'], 'item_name'));

        Livewire::withQueryParams(['from_do' => $upload->id])->test(CreateOrder::class)
            ->assertSet('orders.0.pairs.0.items.0.item_name', 'Test Carton (CTN)')
            ->assertSet('orders.0.pairs.0.items.0.quantity', 10)
            ->assertSet('orders.0.pairs.0.items.1.item_name', 'Test Drum')
            ->assertSet('orders.0.pairs.0.items.1.quantity', 2);
    }
}
