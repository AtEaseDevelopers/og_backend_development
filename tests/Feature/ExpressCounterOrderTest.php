<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\SaLocation;
use App\Domains\Quotation\Actions\CreateAdminOrder;
use App\Domains\Quotation\Actions\ExpressCounterOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Create order -> "Confirm, pay & print" for Term and COD, and a Customer Drop Off without the goods step (client, 17 Nov 2026). */
class ExpressCounterOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_term_and_cod_records_get_their_csn_at_once_also_on_a_customer_drop_off(): void
    {
        $this->seed();

        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $kl->id)->firstOrFail();
        $at = SaLocation::query()->firstOrCreate(['csn_prefix' => 'KL'], ['company_id' => $company->id, 'branch_id' => $kl->id, 'code' => 'KL', 'name' => 'KL Branch', 'is_active' => true]);
        $staff = User::query()->where('is_hq', true)->firstOrFail();
        $sales = User::factory()->create(['sa_location_id' => $at->id]);
        $sales->assignRole('salesperson');
        $customer = Customer::query()->where('company_id', $company->id)->firstOrFail();
        $customer->update(['is_credit' => true, 'credit_limit' => 1000000]);

        $pair = ['consignor_name' => 'A', 'consignee_name' => 'B', 'consignee_address' => 'Somewhere', 'service_type' => 'pickup', 'items' => [['item_name' => 'Box', 'uom' => 'Carton', 'quantity' => 1, 'unit_price' => 10]]];
        $order = fn (array $pair) => app(CreateAdminOrder::class)->execute(['customer_id' => $customer->id, 'salesperson_id' => $sales->id, 'pairs' => [$pair]], $staff, $kl, $company)['orders'];

        // COD, pickup: confirmed, Proforma issued, CSN created, nothing paid
        $cod = $order(['order_type' => 'cod'] + $pair);
        $result = app(ExpressCounterOrder::class)->execute($cod, $staff);
        $this->assertTrue($result[0]['ok'], $result[0]['message']);
        $record = $cod->first()->fresh();
        $this->assertNotNull($record->proformaInvoice);
        $this->assertSame(1, $record->consignmentNotes()->count());
        $this->assertSame(0, $record->payments()->count());

        // COD, Customer Drop Off: the goods are at the counter, so the CSN does not wait for "Ready for CSN"
        $drop = $order(['order_type' => 'cod', 'service_type' => 'store', 'store_id' => $at->store->id, 'store_branch_id' => $kl->id] + $pair);
        $result = app(ExpressCounterOrder::class)->execute($drop, $staff);
        $this->assertTrue($result[0]['ok'], $result[0]['message']);
        $this->assertNotNull($drop->first()->fresh()->item_received_at);
        $this->assertSame(1, $drop->first()->fresh()->consignmentNotes()->count());

        // Credit / Term: CSN at once
        $term = $order(['order_type' => 'term'] + $pair);
        $result = app(ExpressCounterOrder::class)->execute($term, $staff);
        $this->assertTrue($result[0]['ok'], $result[0]['message']);
        $this->assertSame(1, $term->first()->fresh()->consignmentNotes()->count());

        // one PDF to print (client, 23 Nov 2026): COD = Proforma Invoice + CSN, Credit / Term = the CSN twice
        $set = fn ($records) => array_map(fn (array $doc) => class_basename($doc['document']), \App\Support\OrderPrintSet::documents($records->map->fresh()));
        $this->assertSame(['ProformaInvoice', 'ConsignmentNote'], $set($cod));
        $this->assertSame(['ConsignmentNote', 'ConsignmentNote'], $set($term));
        // each copy named above its barcode (client, 26 Nov 2026)
        $copies = fn ($records) => array_column(\App\Support\OrderPrintSet::documents($records->map->fresh()), 'copy');
        $this->assertSame(['CUSTOMER COPY', 'OFFICE USE'], $copies($cod));
        $this->assertSame(['CUSTOMER USE', 'OFFICE USE'], $copies($term));
        $printed = (new \Smalot\PdfParser\Parser)->parseContent(\App\Support\OrderPrintSet::pdf(\App\Support\OrderPrintSet::documents($term->map->fresh())))->getPages();
        $this->assertStringContainsString('CUSTOMER USE', $printed[0]->getText());
        $this->assertStringContainsString('OFFICE USE', $printed[count($printed) - 1]->getText());
        $this->assertSame('Proforma Invoice ×1 · CSN ×1', \App\Support\OrderPrintSet::summary(\App\Support\OrderPrintSet::documents($cod->map->fresh())));

        $pages = fn (string $pdf) => (new \setasign\Fpdi\Fpdi)->setSourceFile(\setasign\Fpdi\PdfParser\StreamReader::createByString($pdf));
        $csnPages = $pages(\App\Http\Controllers\Admin\ConsignmentNotePdfController::build($term->first()->fresh()->consignmentNotes()->first())->output());
        $this->assertSame(2 * $csnPages, $pages(\App\Support\OrderPrintSet::pdf(\App\Support\OrderPrintSet::documents($term->map->fresh()))));

        // a document carries only the letters it prints, not the whole font (client, 24 Dec 2026: the set of 11 orders
        // ran out of the server's memory - each page was 870 KB): a page of the set stays far under 200 KB
        $this->assertTrue((bool) config('dompdf.options.enable_font_subsetting'));
        $set = \App\Support\OrderPrintSet::pdf(\App\Support\OrderPrintSet::documents($term->map->fresh()));
        $this->assertLessThan(200 * 1024, strlen($set) / max(1, $pages($set)));

        // the address the click's tab opens: both orders in one file
        $this->actingAs($staff, 'web');
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        \Filament\Facades\Filament::setTenant($company);
        $url = \App\Support\OrderPrintSet::url($cod->merge($term)->map->fresh());
        $this->assertNotNull($url);
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $response->getContent());
        $this->assertGreaterThanOrEqual(4, $pages($response->getContent()));

        // several CSNs in one PDF, each once (Bulk order processing, client 26 Nov 2026)
        $twoCsns = [$cod->first()->fresh()->consignmentNotes()->value('id'), $term->first()->fresh()->consignmentNotes()->value('id')];
        $csnsUrl = \App\Support\OrderPrintSet::csnsUrl($twoCsns);
        $this->assertStringContainsString('csns=', (string) $csnsUrl);
        $both = $this->get($csnsUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        // the COD CSN once (OFFICE USE) after its Proforma Invoice (CUSTOMER COPY; client, 17 Dec 2026), the Credit /
        // Term CSN in its two copies (client, 18 Dec 2026)
        $this->assertGreaterThan(3 * $csnPages, $pages($both));

        // the job sheet's COD (RM) column (client, 23 Nov 2026): what a COD CSN still owes, nothing for Credit / Term
        $codCsn = $cod->first()->fresh()->consignmentNotes()->firstOrFail();
        $collect = fn ($csn) => \App\Http\Controllers\Admin\JobSheetPdfController::toCollect($csn->fresh());
        $this->assertSame(10.6, $collect($codCsn)); // RM 10 + 6% SST (a new customer pays SST)
        $this->assertNull($collect($term->first()->fresh()->consignmentNotes()->firstOrFail()));
        $codCsn->update(['payment_status' => 'cod_collected']);
        $this->assertSame(0.0, $collect($codCsn));

        // the lorry chosen when the order is keyed in (client, 23 Nov 2026): the CSN goes on its job sheet of the pickup date
        $lorry = \App\Domains\MasterData\Models\Lorry::query()->where('is_active', true)->firstOrFail();
        $in3 = today()->addDays(3)->toDateString();
        $withLorry = $order(['order_type' => 'term', 'lorry_id' => $lorry->id, 'pickup_date' => $in3] + $pair);
        $this->assertSame($lorry->id, $withLorry->first()->fresh()->lorry_id);
        $result = app(ExpressCounterOrder::class)->execute($withLorry, $staff);
        $this->assertTrue($result[0]['ok'], $result[0]['message']);
        $delivery = $withLorry->first()->fresh()->consignmentNotes()->firstOrFail()->deliveryOrder()->with('jobSheet')->firstOrFail();
        $this->assertSame($lorry->id, $delivery->lorry_id);
        $this->assertSame($in3, $delivery->jobSheet->operating_date->toDateString());
        // without a lorry the CSN waits, as before
        $this->assertNull($term->first()->fresh()->consignmentNotes()->firstOrFail()->deliveryOrder()->first());

        // a Pickup order (client, 26 Nov 2026): its CSN comes with a Pickup task, not on a lorry; a Customer Drop Off has none
        $pickupCsn = $term->first()->fresh()->consignmentNotes()->firstOrFail();
        $task = $pickupCsn->subsheets()->firstOrFail();
        $this->assertSame('incoming_psi', $task->task_type);
        $this->assertNull($task->delivery_order_id);
        $this->assertSame(0, $drop->first()->fresh()->consignmentNotes()->firstOrFail()->subsheets()->where('task_type', 'incoming_psi')->count());
        // with a lorry chosen on the order, that lorry collects and delivers: no separate pickup task
        $this->assertSame(0, $withLorry->first()->fresh()->consignmentNotes()->firstOrFail()->subsheets()->count());

        // a DO number used before (client, 26 Nov 2026): each number between the commas is checked; a warning, not a refusal
        $cod->first()->update(['customer_do_number' => 'DO-7374, DO-8000']);
        \Livewire\Livewire::test(\App\Filament\Pages\CreateOrder::class)
            ->set('orders.0.form.customer_id', (string) $customer->id)
            ->set('orders.0.pairs.0.customer_do_number', '12345, DO-7374')
            ->assertSeeText('Used before: DO-7374')
            ->assertDontSeeText('Used before: 12345')
            ->set('orders.0.pairs.0.customer_do_number', '12345')
            ->assertDontSeeText('Used before');

        // View CSN on a record with one CSN opens that CSN's page
        $this->assertStringContainsString('/consignment-notes/'.$pickupCsn->id, (string) app(\App\Support\OrderDetailData::class)->for('order', $term->first()->id)['banner']['cta_value']);

        // a Cash record is left to its payment
        $cash = $order(['order_type' => 'cash'] + $pair);
        $this->assertSame([], app(ExpressCounterOrder::class)->execute($cash, $staff));
        $this->assertSame(0, $cash->first()->fresh()->consignmentNotes()->count());
    }
}
