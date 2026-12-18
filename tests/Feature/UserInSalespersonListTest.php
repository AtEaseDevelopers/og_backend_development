<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Branch;
use App\Filament\Pages\CreateOrder;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use App\Support\Permissions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Master Data -> Users (user, 19 Dec 2026): a switch per user - off, the user is not offered in the Salesperson fields. */
class UserInSalespersonListTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_user_switched_off_is_not_offered_as_a_salesperson(): void
    {
        $this->seed();
        Permissions::flush();

        $admin = User::query()->where('is_hq', true)->firstOrFail();
        $kl = Branch::query()->where('code', 'KL')->firstOrFail();
        $sales = User::factory()->create(['name' => 'Sales One', 'login_id' => 'sales.one']);
        $sales->assignRole('salesperson');
        $sales->assignToBranch($kl, true);

        $this->actingAs($admin, 'web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($kl->defaultCompany());

        // on by default: offered on Create order and on the portal's registration page
        $this->assertTrue((bool) $sales->fresh()->in_salesperson_list);
        $this->assertArrayHasKey($sales->id, Livewire::test(CreateOrder::class)->instance()->salespersonOptions());
        $this->assertTrue(User::query()->role('salesperson')->inSalespersonList()->whereKey($sales->id)->exists());

        Livewire::test(ListUsers::class)
            ->set('tableSearch', 'sales.one')
            ->assertCanSeeTableRecords([$sales])
            ->call('updateTableColumnState', 'in_salesperson_list', (string) $sales->getKey(), false);

        $this->assertFalse((bool) $sales->fresh()->in_salesperson_list);
        $this->assertArrayNotHasKey($sales->id, Livewire::test(CreateOrder::class)->instance()->salespersonOptions());
        $this->assertFalse(User::query()->role('salesperson')->inSalespersonList()->whereKey($sales->id)->exists());
        // the one chosen already stays offered, so a saved order or customer keeps its salesperson
        $this->assertTrue(User::query()->role('salesperson')->inSalespersonList($sales->id)->whereKey($sales->id)->exists());
    }
}
