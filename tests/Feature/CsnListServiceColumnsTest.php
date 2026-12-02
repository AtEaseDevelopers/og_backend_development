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
 * The CSN list filtered by Pick Up or by Store shows the columns of the client's sheet "CSN Pick Up & Store" (user,
 * 2 Dec 2026); a Store list is by CSN date, a Pick Up list by pickup date. Without that filter the list is as it was.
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

        $page = Livewire::test(ListConsignmentNotes::class);
        foreach (['issued_at', 'quotation.number', 'order_type', 'status', 'delivery_status', 'customer_name', 'total_amount'] as $column) {
            $page->assertTableColumnVisible($column);
        }
        $page->assertTableColumnHidden('sa_prefix')->assertTableColumnHidden('remarks')->assertSee('Pickup date');
        $this->assertSame('pickup_date', $page->instance()->stripColumn());

        foreach (['pickup' => 'pickup_date', 'store' => 'issued_at'] as $service => $date) {
            $page->set('serviceType', $service)->assertHasNoErrors();
            foreach (['sa_prefix', 'number', 'customer_name', 'consignor_name', 'consignee_name', 'route', 'items_summary', 'total_amount', 'remarks'] as $column) {
                $page->assertTableColumnVisible($column);
            }
            foreach (['issued_at', 'quotation.number', 'order_type', 'status', 'delivery_status'] as $column) {
                $page->assertTableColumnHidden($column);
            }
            $page->assertSee($date === 'issued_at' ? 'CSN date' : 'Pickup date');
            $this->assertSame('Billing customer', $page->instance()->getTable()->getColumn('customer_name')->getLabel());
            $this->assertSame('Transport charges (RM)', $page->instance()->getTable()->getColumn('total_amount')->getLabel());
            $this->assertSame($date, $page->instance()->stripColumn());
        }

        $page->set('serviceType', '')->assertTableColumnVisible('status')->assertTableColumnHidden('remarks');
    }
}
