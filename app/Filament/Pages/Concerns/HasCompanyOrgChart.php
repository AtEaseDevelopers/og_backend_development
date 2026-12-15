<?php

namespace App\Filament\Pages\Concerns;

use App\Domains\MasterData\Models\OrgChart;
use Filament\Notifications\Notification;
use Livewire\Attributes\Url;

/**
 * The Organisation Chart page (user, 14 Dec 2026): one chart per company, drawn like a drawing board. The page shows
 * the chart; an admin role presses Edit, drags boxes and tables anywhere, types over the texts, joins two with a line
 * (the green dot under one, then the other), and presses Save - the whole chart is sent then (saveChart). A company
 * with no chart shows the default format.
 */
trait HasCompanyOrgChart
{
    #[Url(as: 'chart', except: '')]
    public string $chartCompany = '';

    /** The admin roles edit the chart (user, 14 Dec 2026); everyone else who opens the page reads it. */
    public function canEditChart(): bool
    {
        return (bool) auth()->user()?->hasAnyRole(['super_admin', 'branch_admin']);
    }

    /** The company whose chart is shown: the one picked, else the company worked in, else the first. */
    public function chartCompanyId(): ?int
    {
        $ids = array_map('intval', array_keys($this->companyOptions()));
        $picked = (int) $this->chartCompany;

        if ($picked && in_array($picked, $ids, true)) {
            return $picked;
        }

        $current = (int) \App\Support\CurrentCompany::id();

        return in_array($current, $ids, true) ? $current : ($ids[0] ?? null);
    }

    public function chartCompanyName(): string
    {
        return (string) \App\Domains\MasterData\Models\Company::query()->whereKey($this->chartCompanyId())->value('name');
    }

    /** @return array{nodes: list<array>, links: list<array>, default: bool, staff: array<string, list<string>>} */
    public function chartData(): array
    {
        // staff: the users put in each box or row on the user form - they show by themselves (user, 15 Dec 2026)
        return OrgChart::forCompany($this->chartCompanyId()) + ['staff' => (object) OrgChart::staffOf($this->chartCompanyId())];
    }

    /** Save: the chart as it is on the page becomes the company's own. */
    public function saveChart(array $chart): void
    {
        abort_unless($this->canEditChart(), 403);
        $companyId = $this->chartCompanyId();
        abort_unless((bool) $companyId, 404);

        OrgChart::query()->updateOrCreate(['company_id' => $companyId], ['data' => OrgChart::clean($chart), 'updated_by' => auth()->id()]);
        Notification::make()->title('Chart saved')->success()->send();
    }
}
