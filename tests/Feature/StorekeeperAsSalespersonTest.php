<?php

namespace Tests\Feature;

use App\Filament\Pages\CreateOrder;
use App\Http\Controllers\Portal\AuthController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A storekeeper may be an order's salesperson (client, 8 Dec 2026): the admin's Salesperson fields list the
 * salespersons and the storekeepers, the role behind the name; the customer portal keeps the salespersons only.
 */
class StorekeeperAsSalespersonTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_salesperson_field_lists_storekeepers_with_the_role(): void
    {
        $this->seed();

        $sales = User::factory()->create(['name' => 'Sales Two', 'login_id' => 'sales.two', 'is_active' => true]);
        $sales->assignRole('salesperson');
        $store = User::factory()->create(['name' => 'Store Two', 'login_id' => 'store.two', 'is_active' => true]);
        $store->assignRole('storekeeper');
        $counter = User::factory()->create(['name' => 'Counter Two', 'login_id' => 'counter.two', 'is_active' => true]);
        $counter->assignRole('counter');

        $options = (new CreateOrder)->salespersonOptions();

        $this->assertStringContainsString('Sales Two', $options[$sales->id]);
        $this->assertStringEndsWith('[Salesperson]', $options[$sales->id]);
        $this->assertStringEndsWith('[Storekeeper]', $options[$store->id]);
        $this->assertArrayNotHasKey($counter->id, $options);

        // the portal's register page: salespersons only
        $this->assertFalse(User::query()->role('salesperson')->whereKey($store->id)->exists());
        $this->assertTrue(User::query()->orderHandlers()->whereKey($store->id)->exists());
    }
}
