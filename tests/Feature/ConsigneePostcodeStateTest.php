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

    /** A record that looks like a saved one is named before it is made (client, 23 Dec 2026). */
    public function test_a_similar_consignee_is_warned_about(): void
    {
        $this->seed();
        $company = \App\Domains\MasterData\Models\Company::query()->firstOrFail();
        $saved = \App\Domains\MasterData\Models\ConsignorConsignee::query()->create(['company_id' => $company->id, 'name' => 'Zenith Hardware Sdn Bhd', 'type' => 'both', 'address' => 'Lot 12, Jalan Perusahaan 3, Taman Industri', 'is_active' => true]);
        $similar = fn (?string $name, ?string $address, ?int $except = null) => \App\Domains\MasterData\Models\ConsignorConsignee::similarTo($company->id, $name, $address, $except)->pluck('id')->all();

        // the same name written another way; the same address under another name
        $this->assertContains($saved->id, $similar('ZENITH HARDWARE SDN. BHD', 'Somewhere else'));
        $this->assertContains($saved->id, $similar('Another Company', 'LOT 12 JALAN PERUSAHAAN 3 TAMAN INDUSTRI'));
        // a different place; the record itself when it is edited; nothing keyed yet
        $this->assertNotContains($saved->id, $similar('Another Company', '88 Jalan Lain, Shah Alam'));
        $this->assertNotContains($saved->id, $similar('Zenith Hardware Sdn Bhd', 'Lot 12, Jalan Perusahaan 3, Taman Industri', $saved->id));
        $this->assertSame([], $similar('', ''));
    }
}
