<?php

namespace App\Filament\Pages;

use App\Services\DocumentNumberingService;
use App\Support\CurrentCompany;
use App\Support\PeriodLock;
use App\Support\Permissions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Url;
use Throwable;

/**
 * Settings (client's no. 26, via user 22 Dec 2026; a card of Master Data > System Settings): everything on one page, as the
 * old system's Setup and Period Maintenance. Document Numbering - how each document's number counts (Number = keeps
 * growing, Month = restarts every month), its next number, and whether it goes to AutoCount. Period Lock - each
 * month Open or Close for each document, and the hard lock (set, moved or removed with the hard lock password).
 */
class Settings extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationGroup = 'Master Data';

    protected static ?string $navigationLabel = 'Settings';

    // opened from the Master Data page (System Settings), not from the side menu (user, 22 Dec 2026)
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'settings';

    protected static string $view = 'filament.pages.settings';

    #[Url]
    public string $tab = 'numbering';

    /** @var array<string, array{method: string, link: string}> */
    public array $numbering = [];

    /** @var array<string, string> the next number of each counter, by its key (dots are not allowed in a key) */
    public array $nextNumbers = [];

    public string $hardYear = '';

    public string $hardMonth = '';

    /** The hard lock password keyed in to set, move or remove the hard lock (cleared after every use). */
    public string $hardPassword = '';

    /** Making or changing the hard lock password: the new one twice, and the sign-in password the first time. */
    public string $hardNew = '';

    public string $hardRepeat = '';

    public string $hardSignIn = '';

    public bool $hardChange = false;

    public static function canAccess(): bool
    {
        return Permissions::screen(static::class);
    }

    public function getTitle(): string
    {
        return 'Settings';
    }

    public function mount(): void
    {
        if (! in_array($this->tab, ['numbering', 'lock'], true) || ! $this->mayOpen($this->tab)) {
            $this->tab = $this->mayOpen('numbering') ? 'numbering' : 'lock';
        }

        $this->fillNumbering();
        [$this->hardYear, $this->hardMonth] = array_pad(explode('-', (string) PeriodLock::hardUntil(CurrentCompany::id())), 2, '');
    }

    public function mayOpen(string $tab): bool
    {
        return $tab === 'numbering'
            ? Permissions::allows('settings.numbering')
            : (Permissions::allows('settings.period_lock') || Permissions::allows('settings.hard_lock'));
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, ['numbering', 'lock'], true) && $this->mayOpen($tab)) {
            $this->tab = $tab;
        }
    }

    // ---- Document Numbering ----

    private function fillNumbering(): void
    {
        $branchId = (int) CurrentCompany::branchId();
        $this->numbering = [];
        $this->nextNumbers = [];

        foreach (array_keys(DocumentNumberingService::SETTINGS) as $type) {
            $this->numbering[$type] = [
                'method' => DocumentNumberingService::method($branchId, $type),
                // '1' / '0': the values of the Yes / No radios
                'link' => DocumentNumberingService::linksToAutoCount($branchId, $type) ? '1' : '0',
            ];
        }

        foreach ($this->numberingRows() as $row) {
            foreach ($row['counters'] as $counter) {
                $this->nextNumbers[$counter['input']] = (string) $counter['next'];
            }
        }
    }

    /**
     * @return list<array{type: string, label: string, can_month: bool, fixed: bool, linked: bool, sample: string, counters: list<array{key: string, input: string, label: string, next: int}>}>
     */
    public function numberingRows(): array
    {
        $branchId = (int) CurrentCompany::branchId();
        $service = app(DocumentNumberingService::class);
        $code = $branchId ? DocumentNumberingService::locationCode($branchId) : 'XX';

        return collect(DocumentNumberingService::SETTINGS)->map(function (string $label, string $type) use ($branchId, $service, $code): array {
            $counters = collect($branchId ? $service->counters($branchId, $type) : [])
                ->map(fn (array $counter) => $counter + ['input' => str_replace(':', '_', $counter['key'])])->all();

            $own = collect($counters)->firstWhere('label', $code) ?? ($counters[0] ?? null);

            // the Sample follows the method chosen and the next number typed, before Save (user, 22 Dec 2026)
            $saved = DocumentNumberingService::method($branchId, $type);
            $chosen = $type === 'JS' ? 'month' : ((($this->numbering[$type]['method'] ?? $saved) === 'month' && DocumentNumberingService::canRestartMonthly($type)) ? 'month' : 'number');
            $next = (int) ($own['next'] ?? 1);
            $sampleCode = (string) ($own['label'] ?? '') ?: $code;

            if ($own && $chosen !== $saved) {
                $next = (int) (collect($service->counters($branchId, $type, $chosen))->firstWhere('key', $own['key'])['next'] ?? 1);
            } elseif ($own && in_array($type, DocumentNumberingService::NEXT_EDITABLE, true) && ctype_digit($typed = trim((string) ($this->nextNumbers[$own['input']] ?? ''))) && (int) $typed > $next) {
                $next = (int) $typed;
            }

            return [
                'type' => $type,
                'label' => $label,
                'can_month' => DocumentNumberingService::canRestartMonthly($type),
                // the job number always restarts every month (client, 8 Dec 2026)
                'fixed' => $type === 'JS',
                'linked' => in_array($type, DocumentNumberingService::LINKED, true),
                // only a Credit Note's and a Debit Note's next number is keyed in (client, 25 Dec 2026)
                'next_editable' => in_array($type, DocumentNumberingService::NEXT_EDITABLE, true),
                // of the company's own code when it has a counter, else of the first one
                'sample' => static::sample($type, $sampleCode, $next),
                // Month: the first number of next month
                'sample_next' => $chosen === 'month' && $type !== 'JS' ? static::sample($type, $sampleCode, 1, now()->startOfMonth()->addMonth()) : null,
                'sample_next_label' => now()->startOfMonth()->addMonth()->format('M Y'),
                'counters' => $counters,
            ];
        // A to Z by the document's name (user, 22 Dec 2026)
        })->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /** What the next number looks like. */
    public static function sample(string $type, string $code, int $next, ?Carbon $date = null): string
    {
        $date ??= now();

        if ($type === 'CSN') {
            return $code.$date->format('ym').str_pad((string) $next, 5, '0', STR_PAD_LEFT);
        }

        [$prefix, $withLocation, $datePart, $width] = DocumentNumberingService::FORMATS[$type];

        return $prefix.($withLocation ? $code : '').($datePart !== '' ? $date->format($datePart) : '').str_pad((string) $next, $width, '0', STR_PAD_LEFT);
    }

    public function saveNumbering(): void
    {
        abort_unless(Permissions::allows('settings.numbering'), 403);
        $branchId = (int) CurrentCompany::branchId();

        if (! $branchId) {
            Notification::make()->title('Select a company first')->danger()->send();

            return;
        }

        $service = app(DocumentNumberingService::class);

        try {
            DB::transaction(function () use ($branchId, $service): void {
                foreach (array_keys(DocumentNumberingService::SETTINGS) as $type) {
                    $method = ($this->numbering[$type]['method'] ?? 'number') === 'month' && DocumentNumberingService::canRestartMonthly($type) ? 'month' : 'number';
                    $before = DocumentNumberingService::method($branchId, $type);

                    DB::table('document_number_settings')->updateOrInsert(
                        ['branch_id' => $branchId, 'document_type' => $type],
                        ['method' => $method, 'link_to_ac' => (bool) (int) ($this->numbering[$type]['link'] ?? 1), 'updated_at' => now(), 'created_at' => now()],
                    );

                    // a next number keyed in belongs to the method it was shown for
                    if ($type === 'JS' || $method !== $before || ! in_array($type, DocumentNumberingService::NEXT_EDITABLE, true)) {
                        continue;
                    }

                    foreach ($service->counters($branchId, $type) as $counter) {
                        $typed = trim((string) ($this->nextNumbers[str_replace(':', '_', $counter['key'])] ?? ''));

                        if ($typed === '' || ! ctype_digit($typed) || (int) $typed === $counter['next']) {
                            continue;
                        }

                        $service->setNext($branchId, $type, $counter['key'], (int) $typed);
                    }
                }
            });
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        activity('settings')->causedBy(auth()->user())->withProperties(['numbering' => $this->numbering, 'next' => $this->nextNumbers])->log('Document numbering saved');
        $this->fillNumbering();
        Notification::make()->title('Document numbering saved')->success()->send();
    }

    // ---- Period Lock ----

    /**
     * The months of the page: from the month after the hard lock (at most 18 months back) to next month.
     *
     * @return list<array{year: int, month: int, label: string, cells: array<string, bool>}>
     */
    public function lockRows(): array
    {
        $companyId = (int) CurrentCompany::id();
        $closed = $companyId ? PeriodLock::closedCells($companyId) : [];
        $hard = PeriodLock::hardUntil($companyId);
        $first = now()->startOfMonth()->subMonths(17);

        if ($hard !== null && Carbon::parse($hard.'-01')->addMonth()->greaterThan($first)) {
            $first = Carbon::parse($hard.'-01')->addMonth();
        }

        $rows = [];
        for ($month = $first->copy(); $month->lessThanOrEqualTo(now()->startOfMonth()->addMonth()); $month->addMonth()) {
            $rows[] = [
                'year' => $month->year,
                'month' => $month->month,
                'label' => $month->format('M'),
                'cells' => collect(PeriodLock::DOCUMENTS)->map(fn ($label, $document) => isset($closed[$month->format('Y-m').':'.$document]))->all(),
            ];
        }

        return $rows;
    }

    public function toggleLock(int $year, int $month, string $document): void
    {
        abort_unless(Permissions::allows('settings.period_lock'), 403);
        $companyId = (int) CurrentCompany::id();

        if (! $companyId || ! isset(PeriodLock::DOCUMENTS[$document]) || $month < 1 || $month > 12 || PeriodLock::isHard($companyId, $year, $month)) {
            return;
        }

        $close = ! isset(PeriodLock::closedCells($companyId)[sprintf('%04d-%02d:%s', $year, $month, $document)]);
        PeriodLock::set($companyId, $year, $month, $document, $close, auth()->id());
        activity('settings')->causedBy(auth()->user())->withProperties(['year' => $year, 'month' => $month, 'document' => $document])->log($close ? 'Period closed' : 'Period opened');
    }

    /** Every document of a month at once. */
    public function setMonth(int $year, int $month, bool $close): void
    {
        abort_unless(Permissions::allows('settings.period_lock'), 403);
        $companyId = (int) CurrentCompany::id();

        if (! $companyId || $month < 1 || $month > 12 || PeriodLock::isHard($companyId, $year, $month)) {
            return;
        }

        foreach (array_keys(PeriodLock::DOCUMENTS) as $document) {
            PeriodLock::set($companyId, $year, $month, $document, $close, auth()->id());
        }

        activity('settings')->causedBy(auth()->user())->withProperties(['year' => $year, 'month' => $month])->log($close ? 'Period closed (all documents)' : 'Period opened (all documents)');
    }

    // ---- Hard lock: one person, with a password of her own (client, 25 Dec 2026) ----

    public function hasHardPassword(): bool
    {
        return filled(auth()->user()?->hard_lock_password);
    }

    public function toggleHardChange(): void
    {
        abort_unless(Permissions::allows('settings.hard_lock'), 403);
        $this->hardChange = ! $this->hardChange;
        $this->reset('hardPassword', 'hardNew', 'hardRepeat', 'hardSignIn');
    }

    /**
     * The hard lock password: made the first time with the sign-in password, changed later with the hard lock
     * password itself. It may not be the sign-in password.
     */
    public function saveHardPassword(): void
    {
        abort_unless(Permissions::allows('settings.hard_lock'), 403);
        $user = auth()->user();
        [$current, $new, $repeat, $signIn] = [$this->hardPassword, $this->hardNew, $this->hardRepeat, $this->hardSignIn];
        $this->reset('hardPassword', 'hardNew', 'hardRepeat', 'hardSignIn');

        if ($this->tooManyHardTries()) {
            return;
        }

        $known = $this->hasHardPassword() ? Hash::check($current, (string) $user->hard_lock_password) : Hash::check($signIn, (string) $user->password);

        if (! $known) {
            RateLimiter::hit($this->hardTriesKey(), 600);
            Notification::make()->title($this->hasHardPassword() ? 'The hard lock password is not correct.' : 'The sign-in password is not correct.')->danger()->send();

            return;
        }

        $problem = match (true) {
            mb_strlen($new) < 6 => 'The hard lock password needs 6 characters or more.',
            $new !== $repeat => 'The two new passwords are not the same.',
            Hash::check($new, (string) $user->password) => 'The hard lock password must not be the sign-in password.',
            default => null,
        };

        if ($problem) {
            Notification::make()->title($problem)->danger()->send();

            return;
        }

        RateLimiter::clear($this->hardTriesKey());
        $user->forceFill(['hard_lock_password' => Hash::make($new)])->saveQuietly();
        $this->hardChange = false;
        activity('settings')->causedBy($user)->log('Hard lock password saved');
        Notification::make()->title('Hard lock password saved')->success()->send();
    }

    private function hardTriesKey(): string
    {
        return 'hard-lock:'.auth()->id();
    }

    private function tooManyHardTries(): bool
    {
        if (! RateLimiter::tooManyAttempts($this->hardTriesKey(), 5)) {
            return false;
        }

        Notification::make()->title('Too many wrong passwords. Try again in '.(int) ceil(RateLimiter::availableIn($this->hardTriesKey()) / 60).' minutes.')->danger()->send();

        return true;
    }

    /** The hard lock password just keyed in is the user's own; a wrong one is told and counted. */
    private function hardPasswordGiven(): bool
    {
        $given = $this->hardPassword;
        $this->reset('hardPassword');

        if (! $this->hasHardPassword()) {
            Notification::make()->title('Make your hard lock password first.')->danger()->send();

            return false;
        }

        if ($this->tooManyHardTries()) {
            return false;
        }

        if (! Hash::check($given, (string) auth()->user()->hard_lock_password)) {
            RateLimiter::hit($this->hardTriesKey(), 600);
            Notification::make()->title('The hard lock password is not correct.')->danger()->send();

            return false;
        }

        RateLimiter::clear($this->hardTriesKey());

        return true;
    }

    private function hardBack(): void
    {
        [$this->hardYear, $this->hardMonth] = array_pad(explode('-', (string) PeriodLock::hardUntil(CurrentCompany::id())), 2, '');
    }

    /** Set the hard lock, or move it (forward closes more months, back opens some again). */
    public function saveHardLock(): void
    {
        abort_unless(Permissions::allows('settings.hard_lock'), 403);
        $companyId = (int) CurrentCompany::id();
        $year = (int) $this->hardYear;
        $month = (int) $this->hardMonth;

        if (! $companyId || $year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            $this->reset('hardPassword');
            Notification::make()->title('Choose the year and the month of the hard lock.')->danger()->send();

            return;
        }

        $new = sprintf('%04d-%02d', $year, $month);

        if ($new >= now()->format('Y-m')) {
            $this->reset('hardPassword');
            $this->hardBack();
            Notification::make()->title('The hard lock must be a month before this month.')->danger()->send();

            return;
        }

        if (! $this->hardPasswordGiven()) {
            $this->hardBack();

            return;
        }

        $before = PeriodLock::hardUntil($companyId);
        PeriodLock::setHard($companyId, $year, $month, auth()->id());
        $this->hardMonth = sprintf('%02d', $month);
        activity('settings')->causedBy(auth()->user())->withProperties(['until' => $new, 'before' => $before])->log($before !== null && $new < $before ? 'Hard lock moved back' : 'Hard lock set');
        Notification::make()->title('Hard lock set until '.Carbon::parse($new.'-01')->format('F Y'))->success()->send();
    }

    /** Open the hard lock: no month is hard locked; the months show on the page again, each as it was left. */
    public function removeHardLock(): void
    {
        abort_unless(Permissions::allows('settings.hard_lock'), 403);
        $companyId = (int) CurrentCompany::id();
        $before = PeriodLock::hardUntil($companyId);

        if (! $companyId || $before === null) {
            $this->reset('hardPassword');

            return;
        }

        if (! $this->hardPasswordGiven()) {
            return;
        }

        PeriodLock::clearHard($companyId);
        $this->hardBack();
        activity('settings')->causedBy(auth()->user())->withProperties(['before' => $before])->log('Hard lock removed');
        Notification::make()->title('Hard lock removed')->success()->send();
    }
}
