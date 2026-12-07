<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Location;
use App\Domains\Quotation\Models\Quote;
use App\Filament\Pages\CreateQuotation;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * A quotation edited or duplicated on a later day (user, 8 Dec 2026): saving said "6 fields need your attention,
 * marked in red" with nothing in red. Its rows keep a pickup date from the day they were made, the page has no box
 * for it, and the order's "today or later" check failed on each row. A quotation does not check that date.
 */
class QuotationPastPickupDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_quotation_made_on_an_earlier_day_is_not_stopped_by_its_rows_pickup_date(): void
    {
        $this->seed();

        $branch = Branch::query()->where('code', 'KL')->firstOrFail();
        $company = Company::query()->where('branch_id', $branch->id)->firstOrFail();
        $customer = Customer::query()->where('company_id', $company->id)->whereNotNull('code')->where('code', '!=', '')->firstOrFail();
        $johor = Location::query()->firstOrCreate(['name' => 'Johor'], ['type' => 'delivery', 'is_active' => true]);
        $admin = User::query()->where('is_hq', true)->firstOrFail();

        $quote = Quote::query()->create([
            'company_id' => $company->id, 'branch_id' => $branch->id, 'customer_id' => $customer->id,
            'quote_date' => now()->subDays(10)->toDateString(), 'status' => Quote::PENDING, 'type' => Quote::TYPE_CUSTOMER,
            'form' => ['customer_address' => 'Somewhere'], 'total_amount' => 45,
            'pairs' => [[
                'to_location_id' => $johor->id, 'drop_off_type' => 'default', 'pickup_date' => now()->subDays(10)->toDateString(),
                'items' => [['item_name' => 'Steel Drum', 'quantity' => 1, 'manual_price' => '45', 'special' => ['range_a_from' => '1', 'range_a_price' => '45']]],
            ]],
        ]);
        $copy = $quote->duplicate($admin->id);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($company);

        Livewire::withQueryParams(['quote' => $copy->id])
            ->test(CreateQuotation::class)
            ->call('save')
            ->assertHasNoErrors(['pairs.0.pickup_date']);
    }
}
