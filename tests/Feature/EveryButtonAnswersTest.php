<?php

namespace Tests\Feature;

use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Models\Quotation;
use App\Filament\Pages\EditOrder;
use App\Filament\Pages\OrderDetail;
use App\Filament\Pages\ReportDetail;
use App\Filament\Pages\ReportsHub;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

/**
 * The button pass of the full scan (user, 18 Dec 2026): every button a page of the admin panel shows is pressed once
 * on the seeded data (a row action, a header action, a tab, a toggle ...), each on a fresh copy of the page and then
 * undone. A button may refuse, ask for missing input or open its window, but it must never crash. The forms of the
 * customer portal and the calls of the driver app are sent empty: they must answer with their own message.
 * A window that opens is not filled in and confirmed here; the tests of each feature do that.
 */
class EveryButtonAnswersTest extends TestCase
{
    use RefreshDatabase;

    private const PER_PAGE = 45;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Mail::fake();
        Http::fake();
    }

    public function test_every_button_of_the_list_pages_answers(): void
    {
        $this->pressPages(fn (string $label) => str_ends_with($label, ':index') || str_ends_with($label, ':create'));
    }

    public function test_every_button_of_the_record_pages_answers(): void
    {
        $this->pressPages(fn (string $label) => str_contains($label, ':') && ! str_ends_with($label, ':index') && ! str_ends_with($label, ':create') && ! str_starts_with($label, 'Order') && ! str_starts_with($label, 'Report'));
    }

    public function test_every_button_of_the_menu_pages_orders_and_reports_answers(): void
    {
        $this->pressPages(fn (string $label) => ! str_contains($label, ':') || str_starts_with($label, 'Order') || str_starts_with($label, 'Report'));
    }

    public function test_every_form_of_the_customer_portal_answers_when_sent_empty(): void
    {
        $user = User::query()->where('email', 'portal@demo.local')->firstOrFail();
        $customer = Customer::query()->findOrFail($user->approvedCustomerIds()->first());
        $this->actingAs($user, 'portal');
        $this->get('/portal/select-company');

        $ids = [
            'quotation' => Quotation::query()->where('customer_id', $customer->id)->max('id'),
            'address' => Schema::hasTable('customer_addresses') ? DB::table('customer_addresses')->where('customer_id', $customer->id)->max('id') : null,
            'pic' => Schema::hasTable('customer_pics') ? DB::table('customer_pics')->where('customer_id', $customer->id)->max('id') : null,
            'party' => null,
            'reference' => 'NOT-A-REFERENCE',
        ];

        $problems = [];
        $sent = 0;

        foreach (app('router')->getRoutes() as $route) {
            $uri = $route->uri();
            $method = collect($route->methods())->first(fn ($m) => in_array($m, ['POST', 'PUT', 'DELETE'], true));

            if (! str_starts_with($uri, 'portal/') || ! $method || in_array($uri, ['portal/logout', 'portal/login', 'portal/register', 'portal/select-branch', 'portal/select-branch/reset'], true)) {
                continue;
            }

            foreach ($route->parameterNames() as $name) {
                $uri = str_replace('{'.$name.'}', (string) ($ids[$name] ?? 999999), $uri);
            }

            DB::beginTransaction();
            $response = $this->call($method, '/'.$uri, []);
            DB::rollBack();
            $sent++;

            if ($response->getStatusCode() >= 500) {
                $problems[] = "{$method} /{$uri} · ".$response->getStatusCode().' · '.$this->describe($response->exception);
            }
        }

        $this->assertGreaterThan(20, $sent);
        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_every_call_of_the_driver_app_answers_when_sent_empty(): void
    {
        $driver = User::query()->where('email', 'driver.kl@og.local')->firstOrFail();
        Sanctum::actingAs($driver);

        $ids = [
            'jobSheet' => DB::table('job_sheets')->where('driver_id', $driver->driver_id)->max('id') ?? DB::table('job_sheets')->max('id'),
            'deliveryOrder' => DB::table('delivery_orders')->max('id'),
        ];

        $problems = [];

        foreach (app('router')->getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v1/driver/') || ! in_array('POST', $route->methods(), true) || str_ends_with($uri, '/logout') || str_ends_with($uri, '/login')) {
                continue;
            }

            foreach ($route->parameterNames() as $name) {
                $uri = str_replace('{'.$name.'}', (string) ($ids[$name] ?? 999999), $uri);
            }

            DB::beginTransaction();
            $response = $this->postJson('/'.$uri, []);
            DB::rollBack();

            if ($response->getStatusCode() >= 500) {
                $problems[] = "POST /{$uri} · ".$response->getStatusCode().' · '.$this->describe($response->exception);
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    private function pressPages(\Closure $only): void
    {
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs(User::query()->role('super_admin')->firstOrFail(), 'web');
        Filament::setTenant($company);

        $problems = [];
        $pressed = 0;

        foreach ($this->pages($company) as $label => [$class, $params, $query]) {
            if (! $only($label)) {
                continue;
            }

            try {
                $html = $this->page($class, $params, $query)->html();
            } catch (\Throwable $e) {
                if (! $this->isAnAnswer($e)) {
                    $problems[] = "{$label} · opening · ".$this->describe($e);
                }

                continue;
            }

            foreach ($this->buttons($html) as [$method, $args, $text]) {
                DB::beginTransaction();

                try {
                    $this->page($class, $params, $query)->call($method, ...$args);
                    $pressed++;
                } catch (\Throwable $e) {
                    if (! $this->isAnAnswer($e)) {
                        $problems[] = "{$label} · {$text} · ".$this->describe($e);
                    }
                } finally {
                    DB::rollBack();
                }
            }
        }

        $this->assertGreaterThan(10, $pressed, 'the scan pressed almost nothing');
        $this->assertSame([], $problems, implode("\n", $problems));
    }

    private function page(string $class, array $params, array $query)
    {
        return Livewire::withQueryParams($query)->test($class, $params);
    }

    /** @return array<string, array{0: class-string, 1: array, 2: array}> label => [page, mount parameters, query] */
    private function pages(Company $company): array
    {
        $panel = Filament::getPanel('admin');
        $pages = [];

        foreach ($panel->getResources() as $resource) {
            $model = $resource::getModel();
            $query = $model::query();

            if (Schema::hasColumn((new $model)->getTable(), 'company_id')) {
                $query->where('company_id', $company->id);
            }

            $record = $query->latest('id')->first() ?? $model::query()->latest('id')->first();

            foreach ($resource::getPages() as $name => $registration) {
                $class = $registration->getPage();

                if (in_array($name, ['index', 'create'], true)) {
                    $pages[class_basename($resource).':'.$name] = [$class, [], []];
                } elseif ($record instanceof Model && ! in_array($name, ['lorry', 'job-sheet'], true)) {
                    $pages[class_basename($resource).':'.$name] = [$class, ['record' => $record->getRouteKey()], []];
                }
            }
        }

        foreach ($panel->getPages() as $page) {
            if (! in_array($page, [OrderDetail::class, EditOrder::class, ReportDetail::class], true)) {
                $pages[class_basename($page)] = [$page, [], []];
            }
        }

        foreach (Quotation::query()->where('company_id', $company->id)->latest('id')->get()->unique('status') as $order) {
            $pages['OrderDetail '.$order->status?->value] = [OrderDetail::class, ['type' => 'order', 'id' => $order->id], []];
            $pages['OrderEdit '.$order->status?->value] = [EditOrder::class, ['type' => 'order', 'id' => $order->id], []];
        }

        foreach (ReportsHub::REPORTS as $key => $report) {
            if (! isset($report['page'])) {
                $pages['Report '.$key] = [ReportDetail::class, [], ['report' => $key]];
            }
        }

        return $pages;
    }

    /**
     * The buttons of a page: each wire:click it shows, once per button (the same row action of every row is one).
     *
     * @return list<array{0: string, 1: array, 2: string}> [method, arguments, as written]
     */
    private function buttons(string $html): array
    {
        preg_match_all('/wire:click(?:\.[a-z.]+)?="([^"]+)"/', $html, $found);
        $buttons = [];

        foreach ($found[1] as $written) {
            $written = trim(html_entity_decode($written, ENT_QUOTES));

            if (! preg_match('/^([A-Za-z_]\w*)(?:\((.*)\))?$/s', $written, $m) || in_array($m[1], ['logout'], true)) {
                continue; // $set / $toggle / $dispatch: the browser's own, no call of the page
            }

            $args = json_decode('['.str_replace("'", '"', $m[2] ?? '').']', true);

            if (! is_array($args)) {
                continue;
            }

            // the same action of another row is the same button; another action name is another button
            $key = $m[1].'|'.(str_starts_with($m[1], 'mount') && is_scalar($args[0] ?? null) ? $args[0] : '');
            $buttons[$key] ??= [$m[1], $args, mb_substr($written, 0, 80)];

            if (count($buttons) >= self::PER_PAGE) {
                break;
            }
        }

        return array_values($buttons);
    }

    /** A page or button that refuses, asks for input or is not there for this record has answered. */
    private function isAnAnswer(\Throwable $e): bool
    {
        return $e instanceof ValidationException
            || $e instanceof AuthorizationException
            || $e instanceof ModelNotFoundException
            || ($e instanceof HttpExceptionInterface && $e->getStatusCode() < 500)
            || $e instanceof \Filament\Support\Exceptions\Halt
            || $e instanceof \Filament\Support\Exceptions\Cancel;
    }

    private function describe(?\Throwable $e): string
    {
        return $e
            ? class_basename($e).': '.mb_substr($e->getMessage(), 0, 230).' @ '.str_replace(base_path().DIRECTORY_SEPARATOR, '', $e->getFile()).':'.$e->getLine()
            : 'no exception recorded';
    }
}
