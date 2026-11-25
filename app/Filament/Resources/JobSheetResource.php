<?php

namespace App\Filament\Resources;

use App\Domains\Dispatch\Actions\TransferJobSheetTask;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\MasterData\Models\Lorry;
use App\Enums\DeliveryOrderStatus;
use App\Enums\JobSheetStatus;
use App\Filament\Resources\JobSheetResource\Pages;
use App\Filament\Resources\JobSheetResource\Pages\ListJobSheets;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Livewire\Livewire;
use Throwable;

class JobSheetResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "dispatch.job_sheets" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = JobSheet::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';


    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Job Management';

    protected static ?string $modelLabel = 'Job';

    protected static ?string $pluralModelLabel = 'Jobs';

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('driver_id')
                ->relationship('driver', 'name')
                ->searchable()
                ->disabled(fn (?JobSheet $record) => $record?->status === JobSheetStatus::InTransit
                    || $record?->status === JobSheetStatus::Completed),
            Forms\Components\Select::make('lorry_id')
                ->relationship('lorry', 'registration_no')
                ->searchable()
                ->disabled(fn (?JobSheet $record) => $record?->status !== JobSheetStatus::Draft),
        ]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make()->schema([
                Infolists\Components\TextEntry::make('number'),
                Infolists\Components\TextEntry::make('operatingBranch.name')->label('Operating company'),
                Infolists\Components\TextEntry::make('lorry.registration_no')->label('Lorry'),
                Infolists\Components\TextEntry::make('driver.name')->label('Driver'),
                Infolists\Components\TextEntry::make('operating_date')->date(),
                Infolists\Components\TextEntry::make('status')->badge(),
                Infolists\Components\IconEntry::make('is_shared_dispatch')->boolean()->label('Shared dispatch'),
                Infolists\Components\TextEntry::make('checked_in_at')->dateTime(),
            ])->columns(2),
            Infolists\Components\RepeatableEntry::make('deliveryOrders')
                ->label('Tasks')
                ->schema([
                    Infolists\Components\TextEntry::make('number')->label('DO'),
                    Infolists\Components\TextEntry::make('consignmentNote.number')->label('CSN'),
                    Infolists\Components\TextEntry::make('status')->badge(),
                    Infolists\Components\TextEntry::make('consignmentNote.delivery_address')->label('Address'),
                ])
                ->columns(4),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('number')
                    ->label('Job Number')
                    // a transfer job sheet (client's BA, 3 Nov 2026): its code and the trip it was opened from
                    ->description(fn (JobSheet $record) => $record->isTransfer() ? 'Transfer '.$record->transfer_code.' · from '.($record->parent?->number ?? '—') : null)
                    ->sortable(),
                Tables\Columns\TextColumn::make('kind')
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state === 'transfer' ? 'Transfer' : 'Main')
                    ->color(fn ($state) => $state === 'transfer' ? 'info' : 'gray')
                    ->sortable(),
                Tables\Columns\TextColumn::make('trip_no')
                    ->label('Trip')
                    ->formatStateUsing(fn ($state, JobSheet $record) => $record->isUnassigned() ? '—' : 'Trip '.($state ?: 1))
                    ->badge()
                    ->color('gray')
                    ->sortable(),
                Tables\Columns\TextColumn::make('operating_date')
                    ->label('Operating Date')
                    ->date('d/m/Y')
                    ->sortable(),
                // Relationship columns sort on a correlated subselect of the related name, so no join and no duplicate rows
                Tables\Columns\TextColumn::make('operatingBranch.name')
                    ->label('Operating company')
                    ->sortable(),
                // the lorry, driver and attendant as kept on the job (client, 26 Nov 2026: a hard record; a later change
                // in Master Data does not reach it)
                Tables\Columns\TextColumn::make('lorry_no')
                    ->label('Lorry')
                    ->state(fn (JobSheet $record) => $record->lorry_no ?? $record->lorry?->registration_no)
                    ->placeholder('Unassigned')
                    ->sortable(),
                Tables\Columns\TextColumn::make('driver_name')
                    ->label('Driver')
                    ->state(fn (JobSheet $record) => $record->driver_name ?? $record->driver?->name)
                    ->description(fn (JobSheet $record) => $record->driver_phone)
                    ->placeholder('—')
                    ->sortable(),
                Tables\Columns\TextColumn::make('attendant_name')
                    ->label('Attendant')
                    ->description(fn (JobSheet $record) => $record->attendant_phone)
                    ->placeholder('—')
                    ->sortable(),
                // Named after Laravel's withCount alias (delivery_orders_count), or the cell stays empty and the sort has no column
                // a transfer job sheet waiting for a lorry has no delivery orders yet: its legs count as its tasks
                // until it is picked up (user, 4 Nov 2026)
                Tables\Columns\TextColumn::make('delivery_orders_count')
                    ->counts(['deliveryOrders', 'subsheets as waiting_legs_count' => fn ($query) => $query->whereNull('delivery_order_id')])
                    ->state(fn (JobSheet $record): int => (int) $record->delivery_orders_count + (int) $record->waiting_legs_count)
                    ->label('Task Count')
                    ->sortable(),
                Tables\Columns\TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(fn ($state, JobSheet $record) => $record->isUnassigned() ? 'Unassigned' : ($state instanceof JobSheetStatus ? $state->getLabel() : $state))
                    ->color(fn ($state, JobSheet $record) => $record->isUnassigned() ? 'warning' : ($state instanceof JobSheetStatus ? $state->getColor() : 'gray'))
                    ->sortable(),
            ])
            // tick jobs and print them together (client, 26 Nov 2026): one PDF in a new tab
            ->bulkActions([
                Tables\Actions\BulkAction::make('printTicked')
                    ->label('Print')
                    ->icon('heroicon-o-printer')
                    ->color('primary')
                    ->deselectRecordsAfterCompletion()
                    ->action(function (\Illuminate\Support\Collection $records, $livewire): void {
                        $url = route('filament.admin.job-sheets.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'jobSheet' => $records->first()->id, 'ids' => $records->pluck('id')->implode(',')]);
                        $livewire->js('window.open('.json_encode($url).', "_blank")');
                        \Filament\Notifications\Notification::make()->title($records->count().' job(s) ready to print')
                            ->actions([\Filament\Notifications\Actions\Action::make('open')->label('Open PDF')->button()->url($url, shouldOpenInNewTab: true)])
                            ->success()->send();
                    }),
            ])
            ->actions([
                // the Job Sheet print (client's layout, a page per job sheet code), user 27 Oct 2026
                Tables\Actions\Action::make('print')
                    ->label('Print')
                    ->icon('heroicon-o-printer')
                    ->url(fn (JobSheet $record) => route('filament.admin.job-sheets.pdf', ['tenant' => \Filament\Facades\Filament::getTenant(), 'jobSheet' => $record->id]))
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('viewDetails')
                    ->label('View Details')
                    ->visible(fn (): bool => ! Livewire::current() instanceof ListJobSheets)
                    ->action(function (JobSheet $record): void {
                        $livewire = Livewire::current();

                        if ($livewire instanceof ListJobSheets) {
                            $livewire->selectJobSheet($record->id);

                            return;
                        }

                        redirect(static::getUrl('view', ['record' => $record]));
                    }),
                Tables\Actions\EditAction::make()
                    ->visible(fn (JobSheet $record) => $record->status === JobSheetStatus::Draft),
                Tables\Actions\Action::make('viewLog')
                    ->label('View Log')
                    ->icon('heroicon-o-clipboard-document-list')
                    ->url(fn (JobSheet $record): string => static::getUrl('audit-log', ['record' => $record])),
                Tables\Actions\Action::make('transfer_task')
                    ->label('Transfer task')
                    ->icon('heroicon-o-arrows-right-left')
                    ->visible(fn (JobSheet $record) => TransferJobSheetTask::canTransfer(auth()->user()) && in_array($record->status, [
                        JobSheetStatus::Draft,
                        JobSheetStatus::InTransit,
                    ], true))
                    ->form([
                        Forms\Components\Select::make('delivery_order_id')
                            ->label('Delivery Order on this sheet')
                            ->options(fn (JobSheet $record) => $record->deliveryOrders()
                                ->whereNotIn('status', [
                                    DeliveryOrderStatus::Delivered->value,
                                    DeliveryOrderStatus::Cancelled->value,
                                ])
                                ->get()
                                ->mapWithKeys(fn (DeliveryOrder $do) => [
                                    $do->id => $do->number.' — '.$do->status?->value,
                                ]))
                            ->required(),
                        Forms\Components\Select::make('mode')
                            ->options([
                                'job_sheet' => 'Existing Job',
                                'lorry' => 'Another lorry (create/find Job)',
                            ])
                            ->default('lorry')
                            ->live()
                            ->required(),
                        Forms\Components\Select::make('to_job_sheet_id')
                            ->label('Target Job')
                            ->options(fn (JobSheet $record) => JobSheet::query()
                                ->where('id', '!=', $record->id)
                                ->whereDate('operating_date', $record->operating_date)
                                ->orderByDesc('id')
                                ->get()
                                ->mapWithKeys(fn (JobSheet $js) => [
                                    $js->id => $js->number.' — '.$js->lorry?->registration_no,
                                ]))
                            ->searchable()
                            ->visible(fn (Forms\Get $get) => $get('mode') === 'job_sheet')
                            ->required(fn (Forms\Get $get) => $get('mode') === 'job_sheet'),
                        Forms\Components\Select::make('lorry_id')
                            ->label('Target lorry')
                            ->options(fn () => Lorry::query()
                                ->with('branch')
                                ->where('is_active', true)
                                ->get()
                                ->mapWithKeys(fn (Lorry $lorry) => [
                                    $lorry->id => $lorry->registration_no.' ['.$lorry->branch?->code.']',
                                ]))
                            ->searchable()
                            ->visible(fn (Forms\Get $get) => $get('mode') === 'lorry')
                            ->required(fn (Forms\Get $get) => $get('mode') === 'lorry'),
                        Forms\Components\Select::make('driver_id')
                            ->label('New driver (optional, defaults to the lorry\'s driver)')
                            ->options(fn () => \App\Domains\MasterData\Models\Driver::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->visible(fn (Forms\Get $get) => $get('mode') === 'lorry'),
                        Forms\Components\DateTimePicker::make('handover_at')
                            ->label('Handover time')
                            ->default(now())
                            ->seconds(false),
                        Forms\Components\TextInput::make('handover_location')
                            ->label('Handover location')
                            ->placeholder('e.g. R&R Sungai Buloh'),
                        Forms\Components\Textarea::make('reason')
                            ->required()
                            ->helperText('Mandatory. Original and new lorry / driver, time and reason are recorded; both drivers and the customer are notified.'),
                    ])
                    ->action(function (JobSheet $record, array $data) {
                        try {
                            $do = DeliveryOrder::query()->findOrFail($data['delivery_order_id']);
                            $action = app(TransferJobSheetTask::class);

                            if (($data['mode'] ?? 'lorry') === 'job_sheet') {
                                $transfer = $action->execute(
                                    $do,
                                    JobSheet::findOrFail($data['to_job_sheet_id']),
                                    auth()->user(),
                                    $data['reason'],
                                    $data['handover_at'] ?? null,
                                    $data['handover_location'] ?? null,
                                );
                            } else {
                                $transfer = $action->transferToLorry(
                                    $do,
                                    Lorry::findOrFail($data['lorry_id']),
                                    auth()->user(),
                                    $data['reason'],
                                    null,
                                    isset($data['driver_id']) ? (int) $data['driver_id'] : null,
                                    $data['handover_at'] ?? null,
                                    $data['handover_location'] ?? null,
                                );
                            }

                            Notification::make()
                                ->title('Task transferred')
                                ->body($do->number.' → '.$transfer->toJobSheet?->number.' ('.$transfer->toLorry?->registration_no.' / '.($transfer->toDriver?->name ?? 'no driver').')')
                                ->success()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
                Tables\Actions\Action::make('nextTrip')
                    ->label('Create next trip')
                    ->icon('heroicon-o-plus-circle')
                    ->color('gray')
                    ->form([
                        Forms\Components\Placeholder::make('info')
                            ->label('Trip')
                            ->content(fn (JobSheet $record) => 'Creates '.('Trip '.($record->trip_no + 1)).' for '.$record->lorry?->registration_no.' / '.$record->driver?->name.' on '.$record->operating_date?->format('d/m/Y').'. '.$record->number.' is kept as is.'),
                        Forms\Components\DateTimePicker::make('planned_departure_at')
                            ->label('Planned departure')
                            ->seconds(false),
                        Forms\Components\Checkbox::make('allow_overlap')
                            ->label('Allow overlapping trip (another trip on this lorry is still in transit)'),
                    ])
                    ->action(function (JobSheet $record, array $data) {
                        try {
                            $next = app(\App\Domains\Dispatch\Actions\CreateNextTrip::class)->execute(
                                $record,
                                auth()->user(),
                                $data['planned_departure_at'] ?? null,
                                null,
                                (bool) ($data['allow_overlap'] ?? false),
                            );

                            Notification::make()
                                ->title($next->tripLabel().' created: '.$next->number)
                                ->success()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListJobSheets::route('/'),
            'view' => Pages\ViewJobSheet::route('/{record}'),
            'audit-log' => Pages\ViewJobSheetAuditLog::route('/{record}/audit-log'),
            'edit' => Pages\EditJobSheet::route('/{record}/edit'),
        ];
    }
}
