<?php

namespace App\Filament\Pages;

use App\Domains\MasterData\Models\Company;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

/**
 * Master Data → Organisation Chart: each company's own organisation chart, as the client's paper charts (user,
 * 14 Dec 2026) - see Concerns\HasCompanyOrgChart. The list of users by company and branch that was this page
 * (16 Nov 2026) is off: Users under Master Data has the same users.
 */
class OrganisationChartPage extends Page
{
    use Concerns\HasCompanyOrgChart;

    protected static ?string $navigationIcon = 'heroicon-o-share';

    protected static ?string $navigationGroup = 'Master Data';

    // opened from its card on the Master Data page, not the menu
    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $navigationLabel = 'Organisation Chart';

    protected static ?string $slug = 'organisation-chart';

    protected static string $view = 'filament.pages.organisation-chart';

    /** Open to the roles ticked for "users.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canAccess(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    public function getTitle(): string
    {
        return 'Organisation Chart';
    }

    /** The companies the viewer may see: all for a super admin, their own otherwise. */
    private function companies(): Collection
    {
        $viewer = auth()->user();

        return Company::query()
            ->where('is_active', true)
            ->when(! $viewer?->isSuperadmin(), fn ($q) => $q->whereIn('id', $viewer?->companies()->pluck('companies.id') ?? []))
            ->orderBy('code')
            ->get(['id', 'code', 'name']);
    }

    /** @return array<string, string> id => "KL — name" */
    public function companyOptions(): array
    {
        return $this->companies()->mapWithKeys(fn (Company $c) => [(string) $c->id => trim(($c->code ? $c->code.' — ' : '').$c->name)])->all();
    }
}
