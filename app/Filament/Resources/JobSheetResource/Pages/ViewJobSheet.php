<?php

namespace App\Filament\Resources\JobSheetResource\Pages;

use App\Domains\Dispatch\Models\JobSheet;
use App\Enums\JobSheetStatus;
use App\Filament\Resources\JobSheetResource;
use App\Support\JobSheetViewData;
use Filament\Actions;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewJobSheet extends ViewRecord
{
    protected static string $resource = JobSheetResource::class;

    public ?int $driverId = null;

    public ?int $lorryId = null;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        /** @var JobSheet $jobSheet */
        $jobSheet = $this->getRecord();
        $this->driverId = $jobSheet->driver_id;
        $this->lorryId = $jobSheet->lorry_id;
    }

    /** A job of a transfer code with nothing left on it says so (client, 8 Dec 2026); the user removes it. */
    public function getSubheading(): ?string
    {
        /** @var JobSheet $record */
        $record = $this->getRecord();

        return $record->hasNothingLeft() ? 'Nothing left on this job: its CSNs were moved to another transfer code. Remove it if it is not needed.' : null;
    }

    public function getTitle(): string
    {
        /** @var JobSheet $record */
        $record = $this->getRecord();

        return 'Job Details — '.$record->number;
    }

    public function saveDraft(): void
    {
        /** @var JobSheet $record */
        $record = $this->getRecord();

        if ($record->status !== JobSheetStatus::Draft) {
            Notification::make()
                ->title('Only draft jobs can be saved.')
                ->warning()
                ->send();

            return;
        }

        // a transfer job sheet picked up here: the whole sheet goes to the lorry (client's BA, 3 Nov 2026)
        if ($record->isUnassigned() && $this->lorryId) {
            try {
                $legs = app(\App\Domains\Dispatch\Actions\TransferJobSheets::class)->assign($record, \App\Domains\MasterData\Models\Lorry::query()->findOrFail($this->lorryId), $this->driverId);
                Notification::make()->title($record->number.' assigned · '.$legs.' leg(s) on the lorry')->success()->send();
            } catch (\Throwable $e) {
                Notification::make()->title($e->getMessage())->danger()->send();
            }

            $this->refreshRecord();

            return;
        }

        $record->update([
            'driver_id' => $this->driverId,
            // a job on a lorry keeps it (client, 26 Nov 2026: shown as a label, not changed here)
            'lorry_id' => $record->lorry_id ?: $this->lorryId,
        ]);

        $this->refreshRecord();

        Notification::make()
            ->title('Draft saved')
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        /** @var JobSheet $record */
        $record = $this->getRecord();

        return [
            // the Job Sheet print (client's layout): Self + one page per job sheet code (user, 27 Oct 2026)
            Actions\Action::make('pdf')
                ->label('Print job')
                ->icon('heroicon-o-printer')
                ->url(fn () => route('filament.admin.job-sheets.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'jobSheet' => $record->id]))
                ->openUrlInNewTab(),
            Actions\Action::make('backToListing')
                ->label('Back to Listing')
                ->color('gray')
                ->url(JobSheetResource::getUrl('index')),
            Actions\Action::make('auditLog')
                ->label('Audit Log')
                ->color('gray')
                ->url(fn (): string => JobSheetResource::getUrl('audit-log', ['record' => $record])),
            // nothing left on a transfer code's job: the system keeps it, the user removes it (client, 8 Dec 2026)
            Actions\Action::make('removeEmptyJob')
                ->label('Remove job')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn (): bool => $record->hasNothingLeft() && \App\Support\Permissions::can(JobSheetResource::class, 'edit'))
                ->requiresConfirmation()
                ->modalHeading(fn () => 'Remove '.$record->number.'?')
                ->modalDescription('Nothing is left on this job. It is removed for good.')
                ->action(function () use ($record) {
                    try {
                        app(\App\Domains\Dispatch\Actions\ChangeCsnTransferCode::class)->removeEmptyJob($record);
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return null;
                    }

                    Notification::make()->title($record->number.' removed')->success()->send();

                    return redirect(JobSheetResource::getUrl('index'));
                }),
            // a transfer job sheet waiting to be picked up (client's BA, 3 Nov 2026)
            Actions\Action::make('assignJobSheet')
                ->label('Assign job')
                ->icon('heroicon-o-truck')
                ->color('primary')
                ->visible(fn (): bool => $record->isUnassigned())
                ->modalHeading(fn () => 'Assign '.$record->number.' to a lorry')
                ->modalDescription('Every leg on this transfer job goes to the lorry and its driver.')
                ->form([
                    \Filament\Forms\Components\Select::make('lorry_id')->label('Lorry')->options(fn () => \App\Filament\Resources\ConsignmentNoteResource::lorryOptions())->required()->searchable(),
                    \Filament\Forms\Components\Select::make('driver_id')->label('Driver')->options(fn () => \App\Domains\MasterData\Models\Driver::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))->searchable()->helperText('Blank: the lorry\'s default driver.'),
                ])
                ->action(function (array $data) use ($record): void {
                    try {
                        $legs = app(\App\Domains\Dispatch\Actions\TransferJobSheets::class)->assign($record, \App\Domains\MasterData\Models\Lorry::query()->findOrFail($data['lorry_id']), filled($data['driver_id'] ?? null) ? (int) $data['driver_id'] : null);
                        Notification::make()->title($record->number.' assigned · '.$legs.' leg(s) on the lorry')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }

                    $this->refreshRecord();
                }),
            // a transfer job starts on its main job's lorry (user, 2 Dec 2026): given to another lorry here
            Actions\Action::make('changeLorry')
                ->label('Change lorry')
                ->icon('heroicon-o-truck')
                ->color('gray')
                // not on a lorry's own job of a code (KL0001J with the CSNs themselves, user 3 Dec 2026): it moves legs only
                ->visible(fn (): bool => $record->isTransfer() && $record->lorry_id !== null && $record->status === JobSheetStatus::Draft
                    && ! $record->deliveryOrders()->whereNull('subsheet_id')->exists())
                ->modalHeading(fn () => 'Change the lorry of '.$record->number)
                ->form([
                    \Filament\Forms\Components\Select::make('lorry_id')->label('Lorry')->options(fn () => \App\Filament\Resources\ConsignmentNoteResource::lorryOptions())->default($record->lorry_id)->required()->searchable(),
                    \Filament\Forms\Components\Select::make('driver_id')->label('Driver')->options(fn () => \App\Domains\MasterData\Models\Driver::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))->searchable()->helperText('Blank: the lorry\'s default driver.'),
                ])
                ->action(function (array $data) use ($record): void {
                    try {
                        $legs = app(\App\Domains\Dispatch\Actions\TransferJobSheets::class)->assign($record, \App\Domains\MasterData\Models\Lorry::query()->findOrFail($data['lorry_id']), filled($data['driver_id'] ?? null) ? (int) $data['driver_id'] : null);
                        Notification::make()->title($record->number.' · '.$legs.' leg(s) on the lorry')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }

                    $this->refreshRecord();
                }),
            Actions\Action::make('saveDraft')
                ->label('Save Draft')
                ->visible(fn (): bool => $record->status === JobSheetStatus::Draft && ! $record->isUnassigned())
                ->action(fn () => $this->saveDraft()),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\ViewEntry::make('job_sheet_view')
                    ->hiddenLabel()
                    ->view('filament.infolists.job-sheet-view')
                    ->viewData(fn (JobSheet $record): array => app(JobSheetViewData::class)->for($record)),
            ])
            ->columns(1);
    }
}
