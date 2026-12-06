<?php

namespace App\Filament\Resources\ConsignmentNoteResource\Pages;

use App\Domains\Consignment\Models\ConsignmentNote;
use App\Enums\CsnStatus;
use App\Filament\Resources\ConsignmentNoteResource;
use App\Support\CsnViewData;
use Filament\Actions;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Throwable;

class ViewConsignmentNote extends ViewRecord
{
    protected static string $resource = ConsignmentNoteResource::class;

    public function getRelationManagers(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        /** @var ConsignmentNote $record */
        $record = $this->getRecord();

        return [
            Actions\Action::make('previewPdf')
                ->label('Preview PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->url(fn (): string => ConsignmentNoteResource::pdfUrl($record))
                ->openUrlInNewTab(),
            // Edit, while the CSN may be amended (client, 6 Dec 2026: 15 minutes after it is created, to correct a typo;
            // a super admin afterwards too). It was taken off this page on 27 Oct 2026.
            Actions\Action::make('edit')
                ->label(fn () => ConsignmentNoteResource::editLabel($record))
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->url(fn (): string => ConsignmentNoteResource::getUrl('edit', ['record' => $record]))
                ->visible(fn (): bool => ConsignmentNoteResource::canEdit($record)),
            Actions\Action::make('assignLorry')
                ->label('Assign to Lorry')
                ->icon('heroicon-o-truck')
                ->modalHeading('Assign to Lorry')
                ->modalSubmitActionLabel('Submit')
                ->modalCancelActionLabel('Cancel')
                ->visible(fn () => ! $record->deliveryOrder()->exists()
                    && $record->status !== CsnStatus::Cancelled
                    && $record->canAssignToLorry())
                ->form(fn () => ConsignmentNoteResource::assignLorryFormSchema(null, collect([$record])))
                ->action(function (array $data) use ($record) {
                    try {
                        ConsignmentNoteResource::runAssignAndSubsheets($record, $data);
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
            Actions\Action::make('addSubsheets')
                ->label('Add Subsheets')
                ->icon('heroicon-o-document-duplicate')
                ->color('warning')
                // no lorry needed on the CSN first; the subsheet's own lorry is optional (assigned later)
                ->visible(fn () => ! $record->isMovedIn() && $record->status !== CsnStatus::Cancelled)
                ->form(ConsignmentNoteResource::subsheetCreateForm())
                ->action(function (array $data) use ($record) {
                    try {
                        $created = ConsignmentNoteResource::createSubsheetsForLorries(
                            $record->fresh(['deliveryOrder']),
                            collect($data['sub_lorry_ids'] ?? []),
                            $data
                        );

                        Notification::make()
                            ->title($created ? "{$created} subsheet(s) created" : 'No subsheets created')
                            ->success()
                            ->send();
                    } catch (Throwable $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                    }
                }),
        ];
    }

    public function infolist(Infolist $infolist): Infolist
    {
        return $infolist
            ->schema([
                Infolists\Components\ViewEntry::make('consignment_note_view')
                    ->hiddenLabel()
                    ->view('filament.infolists.consignment-note-view')
                    ->viewData(fn (ConsignmentNote $record): array => app(CsnViewData::class)->for($record)),
            ])
            ->columns(1);
    }
}
