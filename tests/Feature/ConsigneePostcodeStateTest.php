<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\ConsignorConsignee;
use App\Domains\MasterData\Models\Customer;
use App\Filament\Pages\CreateOrder;
use App\Support\OrderFormOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Postcode and State are fields of a customer and of a consignor / consignee, and end the address on an order (client, 21 Dec 2026). */
class ConsigneePostcodeStateTest extends TestCase
{
    use RefreshDatabase;

    public function test_postcode_and_state_are_kept_as_fields_and_end_the_address(): void
    {
        $this->seed();

        $party = ConsignorConsignee::query()->create(['name' => 'Test Consignee', 'type' => 'both', 'address' => '12 Jalan Besi', 'postcode' => '43000', 'state' => 'Selangor', 'is_active' => true]);
        $this->assertSame('43000', $party->fresh()->postcode);
        $this->assertSame('12 Jalan Besi, 43000 Selangor', $party->fullAddress());

        // a part the address names already is not written twice
        $this->assertSame('12 Jalan Besi, 43000 Kajang, Selangor', CreateOrder::addressWithPostcodeState('12 Jalan Besi, 43000 Kajang, Selangor', '43000', 'Selangor'));
        $this->assertSame('12 Jalan Besi, Kajang, 43000', CreateOrder::addressWithPostcodeState('12 Jalan Besi, Kajang', '43000', null));

        // an order's address with the postcode and state at its end is this record's address: no second record
        $same = ConsignorConsignee::remember(null, 'Test Consignee', '12 Jalan Besi, 43000 Selangor');
        $this->assertSame($party->id, $same?->id);

        // a customer's State (Master Data → Customers) reaches its own consignor / consignee row and the order's billing address
        $customer = Customer::query()->firstOrFail();
        $customer->update(['address' => '8 Jalan Demo', 'postcode' => '50450', 'state' => 'Kuala Lumpur']);
        $this->assertSame('Kuala Lumpur', $customer->fresh()->state);
        $this->assertStringEndsWith('50450 Kuala Lumpur', CreateOrder::addressWithPostcodeState($customer->address, $customer->postcode, $customer->state));
        $this->assertContains(ConsignorConsignee::query()->where('customer_id', $customer->id)->value('state'), ['Kuala Lumpur']);
    }
}
