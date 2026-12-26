<?php

namespace App\Providers;

use App\Http\Controllers\Admin\RedirectToSelectBranchController;
use App\Http\Responses\Auth\LoginResponse;
use Filament\Http\Controllers\RedirectToTenantController;
use Filament\Http\Responses\Auth\Contracts\LoginResponse as LoginResponseContract;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(LoginResponseContract::class, LoginResponse::class);
        $this->app->bind(RedirectToTenantController::class, RedirectToSelectBranchController::class);
        // every table's row actions behind one three-dots button (user, 26 Nov 2026) - see GroupedActionsTable
        $this->app->bind(\Filament\Tables\Table::class, \App\Filament\Tables\GroupedActionsTable::class);
        // the Delivery Order reader: Google Vision when its key is set, else PaddleOCR (user, 24 Dec 2026)
        $this->app->bind(\App\Domains\Integration\Services\PaddleOcrReader::class, fn () => \App\Domains\Integration\Services\GoogleVisionReader::active()
            ? new \App\Domains\Integration\Services\GoogleVisionReader
            : new \App\Domains\Integration\Services\PaddleOcrReader);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /*
         * Every PDF carries only the letters it prints, not the whole font (client, 24 Dec 2026: 11 orders saved
         * together, their documents in one PDF - "Allowed memory size of 134217728 bytes exhausted"). With the whole
         * DejaVu Sans in it a one-page document was 870 KB, so 20 of them needed about 150 MB to put together; cut
         * down it is 27 KB and looks the same. Set here, not in a published config file, so the package's other
         * options stay its own.
         */
        config(['dompdf.options.enable_font_subsetting' => true]);

        /*
         * Settings > Period Lock (client, 26 Dec 2026): a document of a locked month refused by its model
         * (GuardedByPeriodLock) is told to the user as a red notice on the page, not as an error screen.
         */
        \Livewire\on('exception', function ($target, $e, $stopPropagation): void {
            if ($e instanceof \App\Support\PeriodLockedException) {
                \Filament\Notifications\Notification::make()->title('Month locked')->body($e->getMessage())->danger()->persistent()->send();
                $stopPropagation();
            }
        });

        /*
         * UI convention: positive actions (Create / Save / Submit / Confirm) sit on the RIGHT,
         * Cancel / Close to their left. With end alignment Filament renders the action row
         * reversed, so [Save, Cancel] shows as "Cancel  Save" at the right edge.
         */
        \Filament\Pages\BasePage::alignFormActionsEnd();

        \Filament\Actions\MountableAction::configureUsing(
            fn (\Filament\Actions\MountableAction $action) => $action->modalFooterActionsAlignment(\Filament\Support\Enums\Alignment::End),
        );

        /*
         * UI convention: every dropdown is a select2-style picker (type to filter, then pick).
         * searchable() swaps the native <select> for Filament's Choices.js select. These defaults
         * run before the field's own setUp() and chained calls, so a field can still opt out with
         * ->searchable(false) or narrow the search with ->searchable(['col', ...]). preload() only
         * affects relationship selects (list the first options on open instead of an empty "start
         * typing" box); static ->options() lists are filtered in the browser, and their options
         * limit is raised so the whole list can still be scrolled (Choices.js only renders the
         * first optionsLimit entries; for relationships it stays a DB LIMIT of 50). SelectFilter
         * builds its own Select and passes its own searchable/preload flags into it, so filters
         * (incl. TernaryFilter) need a separate default.
         */
        \Filament\Forms\Components\Select::configureUsing(
            fn (\Filament\Forms\Components\Select $select) => $select
                ->searchable()
                ->preload()
                ->optionsLimit(fn (\Filament\Forms\Components\Select $component): int => $component->hasRelationship() ? 50 : 500),
        );

        /*
         * A role can be "view only" on a module (Master Data → Roles & Permission, 13 Nov 2026): every action of a
         * module's screens follows the module's Create / Edit / Delete ticks (App\Support\ActionGate). An action that
         * sets its own authorize() afterwards (a resource's Edit / Delete buttons) keeps its own rule.
         */
        foreach ([
            \Filament\Actions\Action::class,
            \Filament\Tables\Actions\Action::class,
            \Filament\Tables\Actions\BulkAction::class,
            \Filament\Forms\Components\Actions\Action::class,
            \Filament\Infolists\Components\Actions\Action::class,
        ] as $actionClass) {
            $actionClass::configureUsing(fn ($action) => $action->authorize(fn () => \App\Support\ActionGate::allows($action)));
        }

        \Filament\Tables\Filters\SelectFilter::configureUsing(
            fn (\Filament\Tables\Filters\SelectFilter $filter) => $filter->searchable()->preload(),
        );

        /*
         * Excel-style column filters: tag each text / icon column header with its column name.
         * public/js/og/excel-filter.js adds the funnel on pages using HasExcelColumnFilters.
         */
        foreach ([\Filament\Tables\Columns\TextColumn::class, \Filament\Tables\Columns\IconColumn::class] as $columnClass) {
            $columnClass::configureUsing(
                // every column can be shown / hidden with the column toggle (a resource may still pass toggleable(...) itself)
                fn (\Filament\Tables\Columns\Column $column) => $column
                    ->extraHeaderAttributes(fn (): array => ['data-og-col' => $column->getName()], merge: true)
                    ->toggleable(),
            );
        }
    }
}
