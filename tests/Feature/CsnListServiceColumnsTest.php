<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Filament\Resources\ConsignmentNoteResource\Pages\ListConsignmentNotes;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * The CSN list filtered by Store or by Pick Up shows the client's columns only (6 Dec 2026; the sheet's columns from
 * 2 Dec): Store - number, CSN date, consignor, consignee, route, items, status, CSN returned, payment status; Pick Up -
 * branch, number, billing customer, route, items, amount, remark. All and Store are by CSN date, Pick Up by pickup date.
 */
class CsnListServiceColumnsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_list_by_pick_up_or_store_shows_the_sheets_columns(): void
    {
        $this->seed();
        Permissions::flush();

        $company = Company::query()->where('branch_id', Branch::query()->where('code', 'KL')->firstOrFail()->id)->firstOrFail();
        $this->actingAs(User::query()->where('is_hq', true)->firstOrFail(), 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        // All: the list as it was, and its day strip and date box are by CSN date (client, 6 Dec 2026; it was the
        // pickup date)
        $page = Livewire::test(ListConsignmentNotes::class);
        foreach (['sa_prefix', 'issued_at', 'quotation.number', 'order_type', 'status', 'delivery_status', 'customer_name', 'total_amount', 'remarks'] as $column) {
            $page->assertTableColumnVisible($column);
        }
        $page->assertTableColumnHidden('store_return_status')->assertTableColumnHidden('store_payment_status');
        $page->assertSee('CSN date');
        $this->assertSame('issued_at', $page->instance()->stripColumn());
        $this->assertSame('CSN date', $page->instance()->stripLabel());

        // Store and Pick Up: the client's columns, in the client's order, and no other (6 Dec 2026)
        $views = [
            'store' => ['issued_at', ['number', 'issued_at', 'customer_name', 'consignor_name', 'consignee_name', 'route', 'items_summary', 'quotation.number', 'status', 'store_return_status', 'store_payment_status', 'total_amount', 'remarks']],
            'pickup' => ['pickup_date', ['sa_prefix', 'number', 'customer_name', 'route', 'items_summary', 'status', 'delivery_status', 'total_amount', 'remarks']],
        ];

        foreach ($views as $service => [$date, $columns]) {
            $page->set('serviceType', $service)->assertHasNoErrors();
            $shown = array_values(array_map(fn ($column) => $column->getName(), $page->instance()->getTable()->getVisibleColumns()));
            $this->assertSame($columns, $shown, $service);
            $this->assertSame($date, $page->instance()->stripColumn());
        }

        // the Pick Up view's own names
        $page->set('serviceType', 'pickup');
        $table = $page->instance()->getTable();
        $this->assertSame('Branch', $table->getColumn('sa_prefix')->getLabel());
        $this->assertSame('Billing customer', $table->getColumn('customer_name')->getLabel());
        $this->assertSame('Amount', $table->getColumn('total_amount')->getLabel());
        $this->assertSame('Remark', $table->getColumn('remarks')->getLabel());
        $page->assertSee('Pickup date');

        // the Store view's own names (client, via user 14 Dec 2026)
        $page->set('serviceType', 'store');
        $table = $page->instance()->getTable();
        $this->assertSame('Customer name', $table->getColumn('customer_name')->getLabel());
        $this->assertSame('Order', $table->getColumn('quotation.number')->getLabel());
        $this->assertSame('Total', $table->getColumn('total_amount')->getLabel());
        $this->assertSame('Remark', $table->getColumn('remarks')->getLabel());
        $this->assertSame('CSN returned', $table->getColumn('store_return_status')->getLabel());
        $this->assertSame('Payment status', $table->getColumn('store_payment_status')->getLabel());

        $page->set('serviceType', '')->assertTableColumnVisible('status')->assertTableColumnVisible('remarks');
    }
}
