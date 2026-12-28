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
        // another role is offered by the switch "Show in salesperson list" alone (user, 28 Dec 2026)
        $counter = User::factory()->create(['name' => 'Counter Two', 'login_id' => 'counter.two', 'is_active' => true, 'in_salesperson_list' => false]);
        $counter->assignRole('counter');
        $marked = User::factory()->create(['name' => 'Counter Three', 'login_id' => 'counter.three', 'is_active' => true, 'in_salesperson_list' => true]);
        $marked->assignRole('counter');
        $driver = User::factory()->create(['name' => 'Driver Two', 'login_id' => 'driver.two', 'is_active' => true, 'in_salesperson_list' => true]);
        $driver->assignRole('driver');

        $options = (new CreateOrder)->salespersonOptions();

        $this->assertStringContainsString('Sales Two', $options[$sales->id]);
        $this->assertStringEndsWith('[Salesperson]', $options[$sales->id]);
        $this->assertStringEndsWith('[Storekeeper]', $options[$store->id]);
        $this->assertArrayNotHasKey($counter->id, $options);
        $this->assertStringContainsString('Counter Three', $options[$marked->id]);
        $this->assertArrayNotHasKey($driver->id, $options);

        // a new user's switch starts with the role; a role of the same kind keeps the admin's choice
        $role = fn (string $name) => \Spatie\Permission\Models\Role::findByName($name, 'web')->id;
        $new = User::factory()->create(['name' => 'Counter Four', 'login_id' => 'counter.four']);
        \App\Filament\Resources\UserResource::syncStaffRole($new, $role('counter'));
        $this->assertFalse((bool) $new->fresh()->in_salesperson_list);
        $new->forceFill(['in_salesperson_list' => true])->save();
        \App\Filament\Resources\UserResource::syncStaffRole($new, $role('counter'));
        $this->assertTrue((bool) $new->fresh()->in_salesperson_list);
        \App\Filament\Resources\UserResource::syncStaffRole($sales, $role('salesperson'));
        $this->assertTrue((bool) $sales->fresh()->in_salesperson_list);

        // the portal's register page: salespersons only
        $this->assertFalse(User::query()->role('salesperson')->whereKey($store->id)->exists());
        $this->assertTrue(User::query()->orderHandlers()->whereKey($store->id)->exists());
    }
}
