<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ConsignmentNoteResource;
use App\Support\CurrentCompany;
use App\Support\DashboardData;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Pages\Dashboard as BaseDashboard;
use Livewire\Attributes\Url;

/**
 * The branch dashboard (user, 9 Dec 2026, the "Admin Dashboard Programmer Guide"): Operations and Billing & accounts,
 * each four figures and the queues to follow up. The figures are in App\Support\DashboardData. The tab and the queue
 * stay in the address, so a refresh keeps them.
 */
class Dashboard extends BaseDashboard
{
    protected static string $view = 'filament.pages.dashboard';

    #[Url]
    public string $tab = 'operations';

    #[Url]
    public string $queue = 'dispatch';

    public function getTitle(): string
    {
        $company = CurrentCompany::get();

        return $company ? 'Dashboard — '.$company->code : 'Dashboard';
    }

    public function getHeading(): string
    {
        return 'Branch dashboard';
    }

    public function getSubheading(): ?string
    {
        $company = CurrentCompany::get();

        return collect([$company ? $company->code.' branch' : null, now()->format('j M Y')])->filter()->implode(' · ');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('newOrder')
                ->label('New order')
                ->icon('heroicon-m-plus')
                ->url(fn (): string => CreateOrder::getUrl())
                ->visible(fn (): bool => CreateOrder::canAccess()),
            Action::make('assignCsns')
                ->label('Assign CSNs')
                ->color('gray')
                ->url(fn (): string => ConsignmentNoteResource::getUrl('index').'?'.http_build_query(['csn' => 'all', 'activeTab' => 'unassigned']))
                ->visible(fn (): bool => Permissions::screen(ConsignmentNoteResource::class)),
        ];
    }

    public function showTab(string $tab): void
    {
        $this->tab = in_array($tab, ['operations', 'billing'], true) ? $tab : 'operations';
    }

    public function showQueue(string $queue): void
    {
        $this->queue = in_array($queue, ['dispatch', 'approvals', 'exceptions'], true) ? $queue : 'dispatch';
    }

    protected function getViewData(): array
    {
        $data = new DashboardData;
        $billing = $data->canSeeBilling();
        $tab = $this->tab === 'billing' && $billing ? 'billing' : 'operations';
        $queue = in_array($this->queue, ['dispatch', 'approvals', 'exceptions'], true) ? $this->queue : 'dispatch';

        return ['tab' => $tab, 'queue' => $queue, 'billing' => $billing] + ($tab === 'billing'
            ? ['cards' => $data->billingCards(), 'accounts' => $data->accountsQueue(), 'types' => $data->paymentTypes(), 'month' => now()->format('F Y')]
            : ['cards' => $data->operationsCards(), 'queues' => $data->queues(), 'jobs' => $data->jobs()]);
    }
}
