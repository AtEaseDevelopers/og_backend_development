<?php

namespace Tests\Feature;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\MasterData\Models\Company;
use App\Domains\MasterData\Models\Customer;
use App\Domains\Quotation\Models\Quotation;
use App\Filament\Pages\EditOrder;
use App\Filament\Pages\OrderDetail;
use App\Filament\Pages\ReportDetail;
use App\Filament\Pages\ReportsHub;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * A full scan (user, 18 Dec 2026): every page, PDF and export of the admin panel, every page of the customer portal
 * and every read call of the driver app is opened on the seeded data. A page may refuse (403) or not exist for the
 * record (404), but it must never crash (500).
 */
class EveryPageOpensTest extends TestCase
{
    use RefreshDatabase;

    /** route parameter of an admin PDF / export route => its table */
    private const ROUTE_TABLES = [
        'quotation' => 'quotations', 'quote' => 'quotes', 'customer' => 'customers', 'batch' => 'commission_batches',
        'jobSheet' => 'job_sheets', 'consignmentNote' => 'consignment_notes', 'invoice' => 'invoices',
        'creditNote' => 'credit_notes', 'refundNote' => 'refund_notes', 'paymentVoucher' => 'payment_vouchers',
        'otherInvoice' => 'other_invoices', 'proformaInvoice' => 'proforma_invoices',
        'paymentSubmission' => 'payment_submissions', 'ocrUpload' => 'ocr_uploads',
    ];

    /** the redirector of a plain request: a Livewire page that stops half way leaves its own behind in a test */
    private mixed $redirector = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
        Mail::fake();
        $this->redirector = app('redirect');
    }

    public function test_every_admin_page_pdf_and_export_opens(): void
    {
        $company = $this->signInAdmin(User::query()->role('super_admin')->firstOrFail());
        $urls = $this->adminUrls($company, withRecords: true);

        $this->assertGreaterThan(120, count($urls), 'the scan lost most of its pages');
        $this->assertNoCrash($urls);
        // and no page writes a part of an address or an item twice (client, 24 Dec 2026 - full scan)
        $this->assertSame([], $this->twice, implode("\n", $this->twice));
    }

    public function test_every_admin_list_and_menu_page_opens_for_every_role(): void
    {
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        $problems = [];

        foreach (['branch_admin', 'branch_manager', 'counter', 'finance', 'dispatcher', 'salesperson', 'storekeeper'] as $role) {
            $user = User::query()->role($role)->whereHas('companies', fn ($q) => $q->whereKey($company->id))->first();

            if (! $user) {
                $user = User::factory()->create(['name' => 'Scan '.$role, 'email' => $role.'@scan.test', 'is_active' => true]);
                $user->assignRole($role);
                $user->branches()->attach($company->branch_id, ['is_default' => true]);
                $user->companies()->attach($company->id, ['is_default' => true]);
            }

            $this->signInAdmin($user);

            foreach ($this->crashes($this->adminUrls($company, withRecords: false)) as $line) {
                $problems[] = $role.' · '.$line;
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_every_customer_portal_page_opens(): void
    {
        foreach (['/portal/login', '/portal/register', '/portal/forgot-password'] as $url) {
            $this->get($url)->assertOk();
        }

        $user = User::query()->where('email', 'portal@demo.local')->firstOrFail();
        $customer = Customer::query()->findOrFail($user->approvedCustomerIds()->first());
        $this->actingAs($user, 'portal');
        $this->get('/portal/select-company')->assertRedirect('/portal');

        $urls = [];

        foreach (['/portal', '/portal/orders', '/portal/deliveries', '/portal/documents', '/portal/statement', '/portal/profile', '/portal/enquiry/create',
            '/portal/statement/pdf?month='.now()->format('Y-m'), '/portal/orders?status=all', '/portal/orders?q=zzz', '/portal/deliveries?q=zzz'] as $url) {
            $urls[$url] = $url;
        }

        foreach (Quotation::query()->where('customer_id', $customer->id)->get()->unique('status') as $quotation) {
            $urls['quotation '.$quotation->status?->value] = '/portal/quotations/'.$quotation->id;
        }

        // every delivery status the seeded data has, shown as this customer's own delivery
        foreach (ConsignmentNote::query()->whereHas('deliveryOrders')->get()->unique('status')->take(8) as $csn) {
            $csn->update(['customer_id' => $customer->id]);
            $urls['delivery '.(is_object($csn->status) ? $csn->status->value : $csn->status)] = '/portal/deliveries/'.$csn->id;
        }

        foreach (['invoices' => 'invoices', 'proforma_invoices' => 'proformas'] as $table => $segment) {
            if ($id = DB::table($table)->where('customer_id', $customer->id)->max('id')) {
                $urls[$segment] = "/portal/documents/{$segment}/{$id}";
            }
        }

        $this->assertNoCrash($urls);

        // the tracking link of a delivery order opens without a login
        auth('portal')->logout();
        $token = Schema::hasColumn('delivery_orders', 'tracking_token') ? DB::table('delivery_orders')->whereNotNull('tracking_token')->value('tracking_token') : null;

        if ($token) {
            $this->get('/track/'.$token)->assertOk();
        }

        $this->get('/track/not-a-real-token')->assertNotFound();

        // a page behind the login sends a guest to the login page
        foreach (['/portal', '/portal/orders', '/portal/deliveries', '/portal/documents', '/portal/statement', '/portal/profile', '/portal/enquiry/create'] as $url) {
            $this->get($url)->assertRedirect();
        }
    }

    public function test_every_read_call_of_the_driver_app_answers(): void
    {
        foreach (['/api/v1/driver/meta', '/api/v1/driver/job-sheet', '/api/v1/driver/job-sheets'] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }

        $driver = User::query()->where('email', 'driver.kl@og.local')->firstOrFail();
        Sanctum::actingAs($driver);

        $urls = [];

        foreach (['meta', 'job-sheet', 'job-sheets', 'failed-deliveries', 'break-bulks', 'csn/not-a-real-token'] as $path) {
            $urls[$path] = '/api/v1/driver/'.$path;
        }

        foreach (DB::table('job_sheets')->where('driver_id', $driver->driver_id)->orderByDesc('id')->limit(5)->pluck('id') as $id) {
            $urls['job sheet '.$id] = '/api/v1/driver/job-sheets/'.$id;
        }

        if ($token = DB::table('consignment_notes')->whereNotNull('qr_token')->value('qr_token')) {
            $urls['csn by QR'] = '/api/v1/driver/csn/'.$token;
        }

        $problems = [];

        foreach ($urls as $label => $url) {
            $response = $this->getJson($url);

            if ($response->getStatusCode() >= 500) {
                $problems[] = "{$label} · {$url} · ".$response->getStatusCode().' · '.mb_substr((string) $response->exception?->getMessage(), 0, 200);
            }
        }

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    private function signInAdmin(User $user): Company
    {
        $company = Company::query()->where('code', 'KL')->firstOrFail();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($user, 'web');

        return $company;
    }

    /** @return array<string, string> label => URL */
    private function adminUrls(Company $company, bool $withRecords): array
    {
        $panel = Filament::getPanel('admin');
        $urls = [];

        foreach ($panel->getResources() as $resource) {
            $record = null;

            if ($withRecords) {
                $model = $resource::getModel();
                $query = $model::query();

                if (Schema::hasColumn((new $model)->getTable(), 'company_id')) {
                    $query->where('company_id', $company->id);
                }

                $record = $query->latest('id')->first() ?? $model::query()->latest('id')->first();
            }

            foreach (array_keys($resource::getPages()) as $name) {
                try {
                    if (in_array($name, ['index', 'create'], true)) {
                        if ($name === 'index' || $withRecords) {
                            $urls[class_basename($resource).':'.$name] = $resource::getUrl($name, tenant: $company);
                        }
                    } elseif ($record instanceof Model) {
                        $urls[class_basename($resource).':'.$name] = $resource::getUrl($name, ['record' => $record], tenant: $company);
                    }
                } catch (\Throwable) {
                    // a page that needs more than the record (a lorry of a batch): opened from its own tests
                }
            }
        }

        foreach ($panel->getPages() as $page) {
            try {
                $urls[class_basename($page)] = $page::getUrl(tenant: $company);
            } catch (\Throwable) {
            }
        }

        foreach (ReportsHub::REPORTS as $key => $report) {
            if (! isset($report['page'])) {
                $urls['Report:'.$key] = ReportDetail::getUrl(['report' => $key], tenant: $company);
            }
        }

        if (! $withRecords) {
            return $urls;
        }

        foreach (Quotation::query()->where('company_id', $company->id)->latest('id')->get()->unique('status') as $order) {
            $status = $order->status?->value;
            $urls['OrderDetail:'.$status] = OrderDetail::getUrl(['type' => 'order', 'id' => $order->id], tenant: $company);
            $urls['EditOrder:'.$status] = EditOrder::getUrl(['type' => 'order', 'id' => $order->id], tenant: $company);
        }

        foreach (app('router')->getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'admin/{tenant}') || ! in_array('GET', $route->methods(), true) || str_contains((string) $route->getActionName(), 'Filament\\')) {
                continue;
            }

            $names = array_values(array_diff($route->parameterNames(), ['tenant']));
            $replace = ['{tenant}' => $company->code];

            if ($names) {
                $table = $names[0] === 'slip'
                    ? (str_contains($uri, 'goods-return') ? 'goods_return_slips' : 'commission_slips')
                    : (self::ROUTE_TABLES[$names[0]] ?? null);

                if (! $table || ! Schema::hasTable($table)) {
                    continue;
                }

                $query = DB::table($table);

                if (Schema::hasColumn($table, 'company_id')) {
                    $query->where('company_id', $company->id);
                }

                if (! ($id = $query->max('id'))) {
                    continue;
                }

                $replace['{'.$names[0].'}'] = $id;
            }

            $urls['route:'.$uri] = '/'.strtr($uri, $replace);
        }

        return $urls;
    }

    /** @var list<string> what a page wrote twice, by the page */
    private array $twice = [];

    /**
     * What a page says twice in one text (client, 24 Dec 2026: an address with its postcode and town written again
     * behind it, an item with its size behind its name again): the same postcode twice within a few words, the unit
     * of a size twice ("cm cm"), the same size twice. Texts of different cells are apart and are not compared.
     *
     * @return list<string>
     */
    private function writtenTwice(string $html): array
    {
        $text = (string) preg_replace(['/<script\b.*?<\/script>/is', '/<style\b.*?<\/style>/is', '/<[^>]*>/s'], "\x1f", $html);
        $text = html_entity_decode((string) preg_replace('/[ \t\r\n]+/', ' ', $text), ENT_QUOTES);
        $found = [];

        foreach ([
            'postcode twice' => '/(?<!\d)(\d{5})(?!\d)[^\x1f\d]{0,30}(?<!\d)\1(?!\d)/u',
            'unit twice' => '/\b(cm|kg)\s+\1\b/iu',
            'size twice' => '/(L \d[\d.]* × W \d[\d.]* × H \d[\d.]*)[^\x1f]{0,40}\1/u',
        ] as $what => $pattern) {
            if (preg_match($pattern, $text, $m)) {
                $found[] = $what.': '.mb_substr($m[0], 0, 80);
            }
        }

        return $found;
    }

    /** @param array<string, string> $urls */
    private function assertNoCrash(array $urls): void
    {
        $problems = $this->crashes($urls);

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * @param array<string, string> $urls
     * @return list<string>
     */
    private function crashes(array $urls): array
    {
        $problems = [];

        foreach ($urls as $label => $url) {
            app()->instance('redirect', $this->redirector);
            $response = $this->get($url);

            if ($response->getStatusCode() === 200 && str_contains((string) $response->headers->get('content-type'), 'text/html')) {
                foreach ($this->writtenTwice((string) $response->getContent()) as $found) {
                    $this->twice[] = "{$label} · {$url} · {$found}";
                }
            }

            if ($response->getStatusCode() >= 500) {
                $e = $response->exception;
                $problems[] = "{$label} · {$url} · ".$response->getStatusCode().' · '.mb_substr((string) $e?->getMessage(), 0, 220)
                    .($e ? ' @ '.str_replace(base_path().DIRECTORY_SEPARATOR, '', $e->getFile()).':'.$e->getLine() : '');
            }
        }

        return $problems;
    }
}
