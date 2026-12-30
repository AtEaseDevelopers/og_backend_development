<?php

namespace App\Filament\Resources;

use App\Domains\Billing\Actions\GenerateProformaInvoice;
use App\Domains\Billing\Actions\RecordPayment;
use App\Domains\Consignment\Models\ConsignmentNote;
use App\Domains\Dispatch\Actions\AssignCsnToLorry;
use App\Domains\Dispatch\Actions\AssignDeliveryOrderToLorry;
use App\Domains\Dispatch\Actions\CreateSubsheet;
use App\Domains\Dispatch\Models\DeliveryOrder;
use App\Domains\Dispatch\Models\JobSheet;
use App\Domains\Dispatch\Models\Subsheet;
use App\Domains\MasterData\Models\Customer;
use App\Domains\MasterData\Models\Driver;
use App\Domains\MasterData\Models\Location;
use App\Domains\MasterData\Models\Lorry;
use App\Domains\MasterData\Models\TransferCode;
use App\Enums\CsnBillingType;
use App\Enums\CsnStatus;
use App\Enums\DeliveryOrderStatus;
use App\Enums\PaymentStatus;
use App\Filament\Resources\ConsignmentNoteResource\Pages;
use App\Filament\Resources\ConsignmentNoteResource\RelationManagers;
use App\Filament\Resources\ConsignmentNoteResource\Schemas\ConsignmentNoteForm;
use App\Filament\Pages\OrderDetail;
use App\Support\CurrentCompany;
use App\Domains\MasterData\Models\Company;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Facades\DB;
use Throwable;

class ConsignmentNoteResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "csn.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = ConsignmentNote::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Consignment Notes';

    protected static ?int $navigationSort = 2;

    protected static bool $shouldRegisterNavigation = true;

    public static function form(Form $form): Form
    {
        return ConsignmentNoteForm::configure($form);
    }

    /** This company's CSNs and the CSNs other companies moved here (user, 28 Oct 2026). */
    public static function getEloquentQuery(): Builder
    {
        $query = static::getModel()::query();

        if ($companyId = CurrentCompany::id()) {
            $query->where(fn (Builder $q) => $q->where('company_id', $companyId)->orWhere('moved_to_company_id', $companyId));
        }

        // a transfer code's staff see only the CSNs of their codes (user, 10 and 26 Nov 2026)
        return \App\Support\TransferCodeAccess::csns($query);
    }

    /**
     * The transfer codes the signed-in user is staff of (Master Data → Transfer Codes → Staff), or null when the
     * user sees every CSN: not staff of an active code, or a super admin. A code's staff see only the CSNs with a
     * subsheet of their codes, and under them only those subsheets (user, 10 Nov 2026).
     *
     * @return list<string>|null
     */
    public static function staffTransferCodes(): ?array
    {
        $user = auth()->user();

        if (! $user || $user->hasRole('super_admin')) {
            return null;
        }

        // kept for this request only: kept for the whole process, one user's codes reached the next user with the
        // same id in a long-running process (found by the full scan tests, 18 Dec 2026)
        $attributes = request()->attributes;
        $key = 'og.staff_transfer_codes.'.$user->id;

        if (! $attributes->has($key)) {
            $attributes->set($key, TransferCode::query()
                ->where('is_active', true)
                ->whereHas('staff', fn (Builder $q) => $q->whereKey($user->id))
                ->orderBy('code')
                ->pluck('code')
                ->all());
        }

        $codes = $attributes->get($key);

        return $codes === [] ? null : $codes;
    }

    /** The minutes after a CSN is created in which the staff may amend it (client, 6 Dec 2026: to correct a typo). */
    public const EDIT_MINUTES = 15;

    /**
     * A CSN is not edited on its own (client, 18 Dec 2026: no Edit on the CSN, only from the order - Edit order changes
     * the order, its CSN and its bill together). It was amended here for 15 minutes after it was created, and by a
     * super admin afterwards (6 Dec 2026). No Edit button on the list or the CSN page; the edit page is refused.
     */
    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        return false;
    }

    /** Within the 15 minutes after the CSN was created (the 6 Dec 2026 rule; not used while a CSN has no Edit). */
    public static function editWindowOpen(ConsignmentNote $record): bool
    {
        return $record->created_at !== null && $record->created_at->gt(now()->subMinutes(self::EDIT_MINUTES));
    }

    /** "Edit · 9 min left" for the staff; plain "Edit" for a super admin after the 15 minutes. */
    public static function editLabel(ConsignmentNote $record): string
    {
        if (! static::editWindowOpen($record)) {
            return 'Edit';
        }

        $left = max(1, (int) ceil(now()->diffInSeconds($record->created_at->copy()->addMinutes(self::EDIT_MINUTES), false) / 60));

        return 'Edit · '.$left.' min left';
    }

    /** "Kuala Lumpur → Batu Pahat": the CSN's From and To, else its order's (as on the View page); null when neither. */
    public static function routeOf(ConsignmentNote $record): ?string
    {
        $from = $record->fromLocation?->name ?? $record->quotation?->fromLocation?->name;
        $to = $record->toLocation?->name ?? $record->quotation?->toLocation?->name ?? ($record->delivery_city ?: null);

        return $from === null && $to === null ? null : ($from ?? '—').' → '.($to ?? '—');
    }

    /**
     * The CSN list filtered by Pick Up or by Store shows the columns of the client's sheet "CSN Pick Up & Store"
     * (user, 2 Dec 2026): branch, CSN no. with its lorries, billing customer with the payment type, consignor,
     * consignee, route, items, transport charges and remarks. "pickup" / "store", or '' for the list as it was.
     */
    public static function serviceView($livewire): string
    {
        $service = (string) ($livewire->serviceType ?? '');

        return in_array($service, [\App\Enums\ServiceType::Pickup->value, \App\Enums\ServiceType::Store->value], true) ? $service : '';
    }

    /**
     * The columns of the list when it is filtered by Store or by Pick Up, in the client's order (6 Dec 2026): only
     * these, the others are off the list in that view. All shows the list as it was. Store (client, via user
     * 14 Dec 2026): Customer Name, Order, Total and Remark added. Pick Up (client, 23 Dec 2026): Status and Delivery
     * added, to see which are cancelled.
     */
    public const VIEW_COLUMNS = [
        'store' => ['number', 'issued_at', 'customer_name', 'consignor_name', 'consignee_name', 'route', 'items_summary', 'quotation.number', 'status', 'store_return_status', 'store_payment_status', 'total_amount', 'remarks'],
        'pickup' => ['sa_prefix', 'number', 'customer_name', 'route', 'items_summary', 'status', 'delivery_status', 'total_amount', 'remarks'],
    ];

    /** The columns of a view only (VIEW_COLUMNS); the Store view's own two columns are not on the others. */
    protected static function forViews(array $columns): array
    {
        foreach ($columns as $column) {
            $name = $column->getName();
            $column->visible(function ($livewire) use ($name): bool {
                $view = static::serviceView($livewire);

                return $view === ''
                    ? ! in_array($name, ['store_return_status', 'store_payment_status'], true)
                    : in_array($name, self::VIEW_COLUMNS[$view] ?? [], true);
            });
        }

        return $columns;
    }

    /** "CSN returned": is the original CSN back from the driver (scanned with "Scan returned CSN"). */
    protected static function returnedColumn(string $name): Tables\Columns\TextColumn
    {
        return Tables\Columns\TextColumn::make($name)
            ->label('CSN returned')
            ->badge()
            ->state(fn (ConsignmentNote $record) => match (true) {
                $record->return_status === 'returned' || (bool) $record->returnedCsn => 'Returned',
                $record->return_status === 'missing' => 'Missing',
                $record->return_status === 'pending_return' => 'Not yet',
                default => '—',
            })
            ->color(fn (string $state) => match ($state) {
                'Returned' => 'success',
                'Missing' => 'danger',
                'Not yet' => 'warning',
                default => 'gray',
            })
            // the date and time, then who received it on a row of its own: a narrow column (user, 14 Dec 2026)
            ->description(fn (ConsignmentNote $record) => $record->returnedCsn
                ? new HtmlString(implode('<br>', array_filter([
                    e($record->returnedCsn->returned_at?->format('d/m H:i') ?? ''),
                    e($record->returnedCsn->receivedBy?->name ?? ''),
                ])))
                : null)
            ->sortable(['return_status']);
    }

    /** The CASH / COD / CREDIT tag of a CSN: how this order is paid. */
    public static function paymentTypeTag(ConsignmentNote $record): string
    {
        $type = $record->order_type instanceof \App\Enums\OrderType ? $record->order_type : \App\Enums\OrderType::tryFrom((string) $record->order_type);

        return $type ? ' <span class="csn-ctype csn-ctype-'.e($type->value).'" title="Payment term of this order">'.e($type->shortLabel()).'</span>' : '';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns(static::forViews([
                // the CSN's branch first (the client's sheet; on All too: user, 2 Dec 2026). Only the branch, a narrow
                // column (client, 8 Dec 2026: "KL" with "← KL" under it was not understood, and the list was too
                // wide): a company transfer is a tag beside the CSN number now ("FROM KL" / "TO JB")
                Tables\Columns\TextColumn::make('sa_prefix')
                    ->label('Branch')
                    ->badge()
                    ->color('gray')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                // Every column sorts. Filtering is only in the filter card above the table
                // (ListConsignmentNotes::applyFilterBar), so no column is searchable and there is no table search box.
                Tables\Columns\TextColumn::make('number')
                    ->sortable()
                    // a payment tag beside the CSN number (user, 30 Nov 2026): how THIS order is paid - CASH / COD /
                    // CREDIT, the CSN's own payment term - not the customer's type (a Credit customer may order by Cash)
                    // (in the Pick Up / Store view the tag is beside the billing customer, as on the client's sheet)
                    ->formatStateUsing(fn ($state, ConsignmentNote $record, $livewire) => new HtmlString('<span style="white-space:nowrap">'.e((string) $state).(static::serviceView($livewire) === '' ? static::paymentTypeTag($record) : '')
                        // and the CSN's own transfer code (user, 3 Dec 2026: given on Assign to lorry, no subsheet)
                        .(filled($code = $record->transferCode?->code) ? ' <span class="csn-ctype csn-ctype-code" title="Transfer code of this CSN">'.e($code).'</span>' : '')
                        // a CSN transferred from / to another company (client, 8 Dec 2026: was "← KL" under the branch)
                        .($record->moved_to_company_id !== null ? ' <span class="csn-ctype csn-ctype-moved" title="'.e((string) $record->movedNote()).'">'.e($record->isMovedIn() ? 'From '.($record->company?->code ?? '?') : 'To '.($record->movedToCompany?->code ?? '?')).'</span>' : '').'</span>'))
                    ->description(fn (ConsignmentNote $record) => static::numberColumnNotes($record))
                    ->toggleable(),
                // the CSN's branch code as a coloured tag (user, 27 Oct 2026): the same colour for the same branch
                // moved to / from another company (user, 28 Oct 2026)
                Tables\Columns\TextColumn::make('moved_to_company_id')
                    ->label('Company transfer')
                    ->badge()
                    ->state(fn (ConsignmentNote $record) => $record->movedLabel())
                    ->color(fn (ConsignmentNote $record) => $record->isMovedIn() ? 'info' : 'warning')
                    ->tooltip(fn (ConsignmentNote $record) => $record->movedNote())
                    ->placeholder('—')
                    // hidden to start (client, 27 Nov 2026: the list fits the screen); the Company transfer filter stays
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('period_month')
                    ->label('Counted in')
                    ->badge()
                    ->color('warning')
                    ->placeholder('—')
                    ->tooltip('The month this CSN counts in for commission and term billing (moved)')
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('issued_at')
                    ->label('CSN date')
                    ->date('d/m/Y')
                    ->placeholder('—')
                    // the pickup date under it (client, 27 Nov 2026: one column for both); none for a Customer Drop Off
                    ->description(fn (ConsignmentNote $record) => ($record->service_type?->value ?? $record->service_type) !== \App\Enums\ServiceType::Store->value && $record->pickup_date
                        ? 'Pickup '.$record->pickup_date->format('d/m/Y')
                        : null)
                    ->sortable()
                    ->toggleable(),
                // the day the goods are picked up (client, 18 Nov 2026); changed on the order page
                Tables\Columns\TextColumn::make('pickup_date')
                    ->label('Pickup date')
                    // a Customer Drop Off (Store) is not picked up (user, 26 Nov 2026): "—"; the day strip still lists it
                    // on the day its CSN was made
                    ->state(fn (ConsignmentNote $record) => ($record->service_type?->value ?? $record->service_type) === \App\Enums\ServiceType::Store->value ? null : $record->pickup_date)
                    ->date('d/m/Y')
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('customer_name')
                    ->label(fn ($livewire) => static::serviceView($livewire) === 'pickup' ? 'Billing customer' : 'Customer name')
                    ->formatStateUsing(fn ($state, ConsignmentNote $record, $livewire) => new HtmlString(e((string) $state).(static::serviceView($livewire) !== '' ? static::paymentTypeTag($record) : '')))
                    ->sortable()
                    ->wrap()
                    ->description(fn (ConsignmentNote $record) => $record->salesperson?->name)
                    ->toggleable(),
                // consignor, consignee and route on the list (user, 2 Dec 2026), as the View page shows them: a consignor
                // left blank on the order is "—", an older CSN without one is the customer
                Tables\Columns\TextColumn::make('consignor_name')
                    ->label('Consignor')
                    ->state(fn (ConsignmentNote $record) => $record->consignor_name === '' ? null : ($record->consignor_name ?: $record->customer_name))
                    ->tooltip(fn (ConsignmentNote $record) => $record->consignor_address ?: null)
                    ->wrap()
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('consignee_name')
                    ->label('Consignee')
                    ->tooltip(fn (ConsignmentNote $record) => $record->delivery_address ?: null)
                    ->wrap()
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('route')
                    ->label('Route')
                    ->state(fn (ConsignmentNote $record) => static::routeOf($record))
                    ->wrap()
                    ->placeholder('—')
                    ->toggleable(),
                // what is carried (client, 27 Nov 2026: "1 pallet" was missing from the list): quantity, unit and item
                // of every line, one under the other (client, 19 Dec 2026: "5 Drum, +1 more" hid the 2 pallets)
                Tables\Columns\TextColumn::make('items_summary')
                    ->label('Items')
                    ->state(fn (ConsignmentNote $record) => static::itemLines($record))
                    ->listWithLineBreaks()
                    ->wrap()
                    ->placeholder('—')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('quotation.number')
                    ->label('Order')
                    ->url(fn (ConsignmentNote $record) => $record->quotation ? OrderDetail::urlFor('order', (int) $record->quotation_id) : null)
                    ->color('primary')
                    ->placeholder('—')
                    ->description(fn (ConsignmentNote $record) => $record->invoice_number)
                    ->sortable()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('order_type')
                    ->label('Order type')
                    // the payment term's tag is beside the CSN number now (user, 30 Nov 2026: it was shown twice), so
                    // this column keeps the payment status only (it was the line under the tag; client, 27 Nov 2026)
                    ->state(fn (ConsignmentNote $record) => $record->payment_status instanceof \BackedEnum
                        ? (method_exists($record->payment_status, 'getLabel') ? $record->payment_status->getLabel() : ucfirst($record->payment_status->value))
                        : (filled($record->payment_status) ? ucfirst((string) $record->payment_status) : null))
                    ->placeholder('—')
                    ->sortable(['order_type'])
                    ->toggleable(),
                // no Transfer code column (client, 11 Nov 2026: no transfer code shown on the CSN list); the Transfer code
                // filter under "Filters +" and the Transfer code status tag still find the CSNs by code
                Tables\Columns\TextColumn::make('claimer.name')
                    ->label('Claimed by')
                    ->description(fn (ConsignmentNote $record) => $record->claimed_at?->format('d/m H:i'))
                    ->placeholder('—')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('billing_type')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state instanceof CsnBillingType ? $state->label() : $state)
                    ->sortable()
                    // says the same as Order type (client, 27 Nov 2026: no duplicate columns)
                    ->toggleable(isToggledHiddenByDefault: true),
                // status, then the service under it (user, 3 Nov 2026: one column). The branch was a line here too; it
                // has its own column since 2 Dec, so it is not repeated (client, 8 Dec 2026: a smaller list)
                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->description(fn (ConsignmentNote $record) => new \Illuminate\Support\HtmlString(
                        '<span class="text-xs text-gray-500">'.e($record->service_type instanceof \BackedEnum ? (method_exists($record->service_type, 'getLabel') ? $record->service_type->getLabel() : $record->service_type->value) : ($record->service_type ?: '—')).'</span>'
                    ))
                    ->sortable()
                    ->toggleable(),
                // delivery progress of the latest main DO, including a failed delivery and its reason
                Tables\Columns\TextColumn::make('delivery_status')
                    ->label('Delivery')
                    ->badge()
                    ->state(fn (ConsignmentNote $record) => static::deliveryState($record)['label'])
                    ->color(fn (ConsignmentNote $record) => static::deliveryState($record)['color'])
                    ->description(fn (ConsignmentNote $record) => static::deliveryState($record)['note'])
                    // a failed delivery: the full reason and the driver's remarks on hover
                    ->tooltip(fn (ConsignmentNote $record) => static::deliveryState($record)['tooltip'] ?? null)
                    ->toggleable(),
                static::returnedColumn('return_status')->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('payment_status')
                    ->badge()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                // the Store view shows these two always (client, 6 Dec 2026); on All they are the two above, hidden to
                // start, so the Store view has columns of its own that no one's saved column choice hides
                static::returnedColumn('store_return_status'),
                Tables\Columns\TextColumn::make('store_payment_status')
                    ->label('Payment status')
                    ->badge()
                    ->state(fn (ConsignmentNote $record) => $record->payment_status)
                    ->sortable(['payment_status']),
                // before tax (user, 2 Dec 2026): the tax is on the documents only
                Tables\Columns\TextColumn::make('total_amount')
                    ->label(fn ($livewire) => static::serviceView($livewire) === 'pickup' ? 'Amount' : 'Total')
                    ->state(fn (ConsignmentNote $record) => $record->amountBeforeTax())
                    ->money('MYR')
                    ->sortable()
                    ->toggleable(),
                // the remarks keyed on the order (the client's sheet; on All too: user, 2 Dec 2026)
                Tables\Columns\TextColumn::make('remarks')
                    // "Remark" on the Pick Up view, as the client names it (user, 6 Dec 2026)
                    ->label(fn ($livewire) => static::serviceView($livewire) !== '' ? 'Remark' : 'Remarks')
                    ->wrap()
                    ->placeholder('—')
                    ->toggleable(),
                Tables\Columns\TextColumn::make('delivery_orders_count')
                    ->counts('deliveryOrders')
                    ->label('DO')
                    ->formatStateUsing(fn ($state) => (string) ($state ?? 0))
                    ->badge()
                    ->color(fn ($state) => ($state ?? 0) > 0 ? 'primary' : 'gray')
                    ->tooltip('View delivery orders')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->action(
                        Tables\Actions\Action::make('manageDeliveryOrders')
                            ->modalHeading(fn (ConsignmentNote $record) => 'Delivery orders — '.$record->number)
                            ->modalDescription(fn (ConsignmentNote $record) => $record->deliveryOrders()->count() === 0
                                ? 'No delivery orders yet. Assign a lorry to create the first DO.'
                                : 'Select a DO, then assign or change the lorry.')
                            ->modalWidth(MaxWidth::TwoExtraLarge)
                            ->form(fn (ConsignmentNote $record) => static::deliveryOrdersModalForm($record))
                            ->action(fn (ConsignmentNote $record, array $data) => static::handleDeliveryOrderModalSubmit($record, $data))
                            ->modalSubmitActionLabel(fn (ConsignmentNote $record) => $record->deliveryOrders()->count() === 0
                                ? 'Create DO & assign'
                                : 'Assign lorry')
                            ->modalSubmitAction(fn ($action, ConsignmentNote $record) => $record->status === CsnStatus::Cancelled
                                ? false
                                : $action)
                    ),
                Tables\Columns\TextColumn::make('deliveryOrder.lorry.registration_no')
                    ->label('Main lorry')
                    // the main DO's lorry, first DO if a CSN ever has two (a plain relationship sort would fail then)
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy(
                        DB::table('delivery_orders')
                            ->join('lorries', 'lorries.id', '=', 'delivery_orders.lorry_id')
                            ->whereColumn('delivery_orders.consignment_note_id', 'consignment_notes.id')
                            ->whereNull('delivery_orders.parent_do_id')
                            ->whereNull('delivery_orders.subsheet_id')
                            ->orderBy('delivery_orders.id')
                            ->limit(1)
                            ->select('lorries.registration_no'),
                        $direction,
                    ))
                    // which trip of the lorry it is on, e.g. "Trip 2 · KL0063" (user, 26 Nov 2026)
                    ->description(fn (ConsignmentNote $record): ?string => ($sheet = $record->deliveryOrder?->jobSheet) ? $sheet->tripLabel().' · '.$sheet->number : null)
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('subsheets_count')
                    ->counts('subsheets')
                    ->label('Subsheets')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ]))
            ->defaultSort('created_at', 'desc')
            ->striped()
            // No Filament filters: the CSN list page has its own Orders-style filter card
            // (ListConsignmentNotes::applyFilterBar), with a "Filters +" panel instead of a dropdown modal.
            // Assign to lorry: the CSNs ticked in the table and / or the subsheet lines ticked under them
            // (ListConsignmentNotes::$selectedSubsheets); only subsheets ticked → the table header button
            ->headerActions([
                Tables\Actions\Action::make('assignSubsheetsToLorry')
                    ->label(fn ($livewire) => 'Assign '.count($livewire->selectedSubsheets ?? []).' subsheet(s) to lorry')
                    ->icon('heroicon-o-truck')
                    ->visible(fn ($livewire) => ($livewire->selectedSubsheets ?? []) !== [] && ($livewire->selectedTableRecords ?? []) === [])
                    ->modalHeading('Assign the selected subsheets to a lorry')
                    ->modalDescription('A subsheet already on a lorry moves to the lorry picked (not once delivered).')
                    ->modalSubmitActionLabel('Assign')
                    ->form(fn ($livewire) => static::assignLorryFormSchema($livewire->selectedSubsheetRecords()))
                    ->action(fn (array $data, $livewire) => static::assignSelection(collect(), $livewire->selectedSubsheetRecords(), $data, $livewire)),
            ])
            ->bulkActions([
                Tables\Actions\BulkAction::make('bulkAssignLorry')
                    ->label('Assign to lorry')
                    ->icon('heroicon-o-truck')
                    ->modalHeading('Assign the selected CSNs to a lorry')
                    ->modalDescription(fn ($livewire) => 'A CSN already on a lorry moves to the lorry picked (not once delivered). Cancelled CSNs and CSNs not ready for dispatch are skipped.'
                        .(($livewire->selectedSubsheets ?? []) !== [] ? ' The '.count($livewire->selectedSubsheets).' subsheet(s) ticked under the CSNs go on the same lorry.' : ''))
                    ->modalSubmitActionLabel('Assign')
                    // the ticked CSNs listed above the lorry (user, 10 Nov 2026)
                    ->form(fn (Collection $records, $livewire) => [static::selectedCsnsPlaceholder($records), ...static::assignLorryFormSchema($livewire->selectedSubsheetRecords(), $records), static::csnTransferCodeField()])
                    ->action(function (Collection $records, array $data, $livewire): void {
                        // a transfer code picked: kept on the CSN, which goes on the lorry itself (user, 3 Dec 2026)
                        [$csns, $subsheets] = static::withTransferCode($records, $data['csn_transfer_code'] ?? null, (int) $data['lorry_id']);
                        static::assignSelection($csns, $livewire->selectedSubsheetRecords()->merge($subsheets)->values(), $data, $livewire);
                    })
                    ->deselectRecordsAfterCompletion(),
                // the CSNs count in another month for commission and term billing (user, 3 Nov 2026)
                Tables\Actions\BulkAction::make('bulkMoveMonth')
                    ->label('Move to month')
                    ->icon('heroicon-o-calendar-days')
                    ->color('gray')
                    ->modalHeading('Move the selected CSNs to a month')
                    ->modalDescription('They are counted in that month\'s commission batch and term billing instead of their own dates. Blank the month to put them back.')
                    ->modalSubmitActionLabel('Move')
                    ->form(static::moveMonthForm())
                    ->action(function (Collection $records, array $data): void {
                        $month = static::monthValue($data['period_month'] ?? null);
                        $records->each(fn (ConsignmentNote $record) => $record->update(['period_month' => $month]));
                        Notification::make()->title($records->count().' CSN(s) '.($month ? 'moved to '.$month : 'back to their own month'))->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                Tables\Actions\BulkAction::make('bulkMoveCompany')
                    ->label('Company transfer')
                    ->icon('heroicon-o-arrow-right-circle')
                    ->color('gray')
                    ->modalHeading('Company transfer of the selected CSNs to another company')
                    ->modalDescription('That company sees them in its list and can assign them to its lorries, nothing else. They stay in this list, marked with the company they were transferred to. Cancelled CSNs, CSNs already transferred and CSNs transferred here are skipped.')
                    ->modalSubmitActionLabel('Transfer')
                    ->form(static::moveCompanyForm())
                    ->action(fn (Collection $records, array $data) => static::moveToCompany($records, (int) $data['company_id']))
                    ->deselectRecordsAfterCompletion(),
                Tables\Actions\BulkAction::make('bulkSubsheets')
                    ->label('Create subsheets')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('warning')
                    ->modalHeading('Create subsheets for the selected CSNs')
                    ->modalDescription('Each selected CSN gets a subsheet (one per lorry when lorries are chosen). Without a lorry the subsheet is assigned later: tick it under its CSN and use Assign to lorry.')
                    ->modalSubmitActionLabel('Create subsheets')
                    ->form(fn () => static::subsheetCreateForm())
                    ->action(function (Collection $records, array $data): void {
                        [$created, $skipped] = [0, []];

                        foreach ($records as $record) {
                            if ($record->status === CsnStatus::Cancelled) {
                                $skipped[] = $record->number.' (cancelled)';

                                continue;
                            }

                            if ($record->isMovedIn()) {
                                $skipped[] = $record->number.' (transferred here from '.($record->company?->code ?? 'another company').': assign to lorry only)';

                                continue;
                            }

                            try {
                                $created += static::createSubsheetsForLorries($record, collect($data['sub_lorry_ids'] ?? []), $data);
                            } catch (Throwable $e) {
                                $skipped[] = $record->number.' ('.$e->getMessage().')';
                            }
                        }

                        $notice = Notification::make()
                            ->title($created.' subsheet(s) created')
                            ->body($skipped ? 'Skipped: '.implode(', ', $skipped) : null);
                        ($skipped ? $notice->warning() : $notice->success())->send();
                    })
                    ->deselectRecordsAfterCompletion(),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                // within 15 minutes of its creation, or a super admin (canEdit); the label says how long is left
                Tables\Actions\EditAction::make()->label(fn (ConsignmentNote $record) => static::editLabel($record))->visible(fn (ConsignmentNote $record) => static::canEdit($record)),
                Tables\Actions\Action::make('previewPdf')
                    ->label('PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->url(fn (ConsignmentNote $record): string => static::pdfUrl($record))
                    ->openUrlInNewTab(),
                // the second layout (client, 6 Nov 2026): the consignee beside the consignor, tall enough to chop and sign
                Tables\Actions\Action::make('previewPdfSide')
                    ->label('PDF (consignee beside)')
                    ->icon('heroicon-o-document-arrow-down')
                    ->url(fn (ConsignmentNote $record): string => static::pdfUrl($record).'?layout=side')
                    ->openUrlInNewTab(),
                Tables\Actions\Action::make('claim')
                    ->label('Claim')
                    ->icon('heroicon-o-qr-code')
                    ->color('warning')
                    ->visible(fn (ConsignmentNote $record) => ! $record->isMovedIn() && $record->isClaimable() && ! $record->transfer_claim_pending)
                    ->form([
                        Forms\Components\TextInput::make('qr_token')
                            ->label('Scan / paste CSN QR code (optional)'),
                    ])
                    ->modalDescription(fn (ConsignmentNote $record) => 'Claiming '.$record->number.' reserves it for your company / store and removes it from the unassigned queue.')
                    ->action(function (ConsignmentNote $record, array $data) {
                        try {
                            $claim = app(\App\Domains\Dispatch\Actions\ClaimCsn::class);
                            $csn = filled($data['qr_token'] ?? null)
                                ? $claim->executeByQrToken($data['qr_token'], auth()->user())
                                : $claim->execute($record, auth()->user());

                            Notification::make()->title('CSN '.$csn->number.' claimed by '.auth()->user()->name)->success()->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
                Tables\Actions\Action::make('transferLorry')
                    ->label('Transfer lorry')
                    ->icon('heroicon-o-arrows-right-left')
                    ->color('gray')
                    ->visible(fn (ConsignmentNote $record) => ! $record->isMovedIn() && \App\Domains\Dispatch\Actions\TransferJobSheetTask::canTransfer(auth()->user())
                        && $record->deliveryOrder()->exists()
                        && ! in_array($record->status, [CsnStatus::Delivered, CsnStatus::Cancelled], true))
                    ->form([
                        Forms\Components\Select::make('lorry_id')
                            ->label('New lorry')
                            ->options(fn () => static::lorryOptions())
                            ->searchable()
                            ->required(),
                        Forms\Components\Select::make('driver_id')
                            ->label('New driver (optional, defaults to the lorry\'s driver)')
                            ->options(fn () => static::driverOptions())
                            ->searchable(),
                        Forms\Components\DateTimePicker::make('handover_at')->label('Handover time')->default(now())->seconds(false),
                        Forms\Components\TextInput::make('handover_location')->label('Handover location'),
                        Forms\Components\Textarea::make('reason')->required(),
                    ])
                    ->action(function (ConsignmentNote $record, array $data) {
                        try {
                            $do = $record->deliveryOrder()->firstOrFail();
                            $transfer = app(\App\Domains\Dispatch\Actions\TransferJobSheetTask::class)->transferToLorry(
                                $do,
                                Lorry::query()->findOrFail($data['lorry_id']),
                                auth()->user(),
                                $data['reason'],
                                null,
                                isset($data['driver_id']) ? (int) $data['driver_id'] : null,
                                $data['handover_at'] ?? null,
                                $data['handover_location'] ?? null,
                            );

                            Notification::make()
                                ->title('Transferred to '.$transfer->toLorry?->registration_no.' / '.($transfer->toDriver?->name ?? 'no driver'))
                                ->body('Job '.$transfer->toJobSheet?->number.'. Both drivers notified.')
                                ->success()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
                Tables\Actions\Action::make('collectPayment')
                    ->label('Collect Payment')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->visible(fn (ConsignmentNote $record) => ! $record->isMovedIn() && $record->billing_type === CsnBillingType::CashBill
                        && $record->payment_status !== PaymentStatus::Paid
                        && $record->status !== CsnStatus::Cancelled)
                    ->form([
                        Forms\Components\TextInput::make('amount')
                            ->numeric()
                            ->required()
                            ->default(fn (ConsignmentNote $record) => $record->total_amount),
                        Forms\Components\Select::make('method')
                            ->options([
                                'cash' => 'Cash',
                                'ewallet' => 'eWallet',
                                'bank_transfer' => 'Bank Transfer',
                                'online' => 'Online Payment',
                                'counter' => 'Pay at Counter',
                            ])
                            ->default('cash')
                            ->required(),
                        Forms\Components\TextInput::make('reference'),
                    ])
                    ->action(function (ConsignmentNote $record, array $data) {
                        $payment = app(RecordPayment::class)->execute([
                            'consignment_note_id' => $record->id,
                            'amount' => $data['amount'],
                            'method' => $data['method'],
                            'reference' => $data['reference'] ?? null,
                        ], auth()->user());
                        Notification::make()
                            ->title('Payment recorded')
                            ->body('Receipt '.$payment->receipt?->number)
                            ->success()
                            ->send();
                    }),
                Tables\Actions\Action::make('generateProforma')
                    ->label('Proforma')
                    ->icon('heroicon-o-document')
                    ->visible(fn (ConsignmentNote $record) => ! $record->isMovedIn() && in_array($record->billing_type, [
                        CsnBillingType::Cod, CsnBillingType::CashBill,
                    ], true) && ! $record->proformaInvoice)
                    ->action(function (ConsignmentNote $record) {
                        $proforma = app(GenerateProformaInvoice::class)->execute($record);
                        Notification::make()->title('Proforma '.$proforma->number)->success()->send();
                    }),
                Tables\Actions\Action::make('assignLorry')
                    ->label('Assign to Lorry')
                    ->icon('heroicon-o-truck')
                    // not in the row's menu (user, 26 Nov 2026): tick the CSN and use Assign to lorry above the table;
                    // (the CSN page keeps its own Assign to Lorry button)
                    ->hidden()
                    ->visible(fn (ConsignmentNote $record) => ! $record->deliveryOrder()->exists()
                        && $record->status !== CsnStatus::Cancelled
                        && $record->canAssignToLorry())
                    ->modalHeading('Assign to Lorry')
                    ->modalSubmitActionLabel('Submit')
                    ->modalCancelActionLabel('Cancel')
                    ->form(fn (ConsignmentNote $record) => static::assignLorryFormSchema(null, collect([$record])))
                    ->action(function (ConsignmentNote $record, array $data) {
                        try {
                            static::runAssignAndSubsheets($record, $data);
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
                Tables\Actions\Action::make('addSubsheets')
                    ->label('Add Subsheets')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('warning')
                    ->visible(fn (ConsignmentNote $record) => ! $record->isMovedIn() && $record->status !== CsnStatus::Cancelled)
                    ->modalHeading(fn (ConsignmentNote $record) => 'Create subsheets for '.$record->number)
                    ->form(fn () => static::subsheetCreateForm())
                    ->action(function (ConsignmentNote $record, array $data) {
                        try {
                            $created = static::createSubsheetsForLorries($record, collect($data['sub_lorry_ids'] ?? []), $data);

                            Notification::make()
                                ->title($created ? "{$created} subsheet(s) created" : 'No subsheets created')
                                ->success()
                                ->send();
                        } catch (Throwable $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
                Tables\Actions\Action::make('moveMonth')
                    ->label(fn (ConsignmentNote $record) => $record->period_month ? 'Month: '.$record->period_month : 'Move to month')
                    ->icon('heroicon-o-calendar-days')
                    ->color('gray')
                    ->modalHeading(fn (ConsignmentNote $record) => 'Move '.$record->number.' to a month')
                    ->modalDescription('Counted in that month\'s commission batch and term billing instead of its own dates. Blank the month to put it back.')
                    ->modalSubmitActionLabel('Move')
                    ->fillForm(fn (ConsignmentNote $record) => ['period_month' => $record->period_month ?: now()->addMonth()->format('Y-m')])
                    ->form(static::moveMonthForm())
                    ->action(function (ConsignmentNote $record, array $data): void {
                        $month = static::monthValue($data['period_month'] ?? null);
                        $record->update(['period_month' => $month]);
                        Notification::make()->title($record->number.($month ? ' moved to '.$month : ' back to its own month'))->success()->send();
                    }),
                // a CSN moved to another company (user, 28 Oct 2026): that company picks it and assigns it to its lorry
                Tables\Actions\Action::make('moveCompany')
                    ->label('Company transfer')
                    ->icon('heroicon-o-arrow-right-circle')
                    ->color('gray')
                    ->visible(fn (ConsignmentNote $record) => $record->moved_to_company_id === null && $record->status !== CsnStatus::Cancelled)
                    ->modalHeading(fn (ConsignmentNote $record) => 'Company transfer of '.$record->number.' to another company')
                    ->modalDescription('That company sees the CSN in its list and can assign it to its lorry, nothing else. It stays in this list, marked with the company it was transferred to, and can be taken back.')
                    ->modalSubmitActionLabel('Transfer')
                    ->form(static::moveCompanyForm())
                    ->action(fn (ConsignmentNote $record, array $data) => static::moveToCompany(collect([$record]), (int) $data['company_id'])),
                Tables\Actions\Action::make('takeBack')
                    ->label(fn (ConsignmentNote $record) => 'Take back from '.($record->movedToCompany?->code ?? 'company'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('gray')
                    ->visible(fn (ConsignmentNote $record) => $record->isMovedOut())
                    ->requiresConfirmation()
                    ->modalHeading(fn (ConsignmentNote $record) => 'Take '.$record->number.' back')
                    ->modalDescription(fn (ConsignmentNote $record) => ($record->movedToCompany?->name ?? 'That company').' no longer sees the CSN. A lorry it already assigned keeps the job.')
                    ->modalSubmitActionLabel('Take back')
                    ->action(fn (ConsignmentNote $record) => static::takeBack(collect([$record]))),
            ]);
    }

    /** The month a CSN is moved to (user, 3 Nov 2026): next month by default. @return array<int, Forms\Components\Component> */
    public static function moveMonthForm(): array
    {
        return [
            Forms\Components\TextInput::make('period_month')
                ->label('Month (YYYY-MM)')
                ->default(fn () => now()->addMonth()->format('Y-m'))
                ->placeholder('Blank = the CSN\'s own month')
                ->regex('/^\d{4}-(0[1-9]|1[0-2])$/')
                ->maxLength(7),
        ];
    }

    public static function monthValue(mixed $value): ?string
    {
        $value = trim((string) $value);

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? $value : null;
    }

    /** The other companies a CSN can be moved to. @return array<int, Forms\Components\Component> */
    public static function moveCompanyForm(): array
    {
        return [
            Forms\Components\Select::make('company_id')
                ->label('Move to')
                ->options(fn () => Company::query()->whereKeyNot(CurrentCompany::id())->orderBy('code')->get()->mapWithKeys(fn (Company $c) => [$c->id => $c->code.' — '.$c->name])->all())
                ->required()
                ->searchable()
                ->native(false),
        ];
    }

    /** Move this company's CSNs to another company (cancelled or already moved ones are skipped). */
    public static function moveToCompany(Collection $records, int $companyId): void
    {
        $company = Company::query()->find($companyId);
        [$moved, $skipped] = [0, []];

        foreach ($records as $record) {
            if (! $company || $company->id === (int) CurrentCompany::id()) {
                $skipped[] = $record->number.' (choose another company)';
            } elseif ($record->isMovedIn()) {
                $skipped[] = $record->number.' (not this company\'s CSN)';
            } elseif ($record->status === CsnStatus::Cancelled) {
                $skipped[] = $record->number.' (cancelled)';
            } elseif ($record->moved_to_company_id !== null) {
                $skipped[] = $record->number.' (already moved to '.($record->movedToCompany?->code ?? '?').')';
            } else {
                $record->forceFill(['moved_to_company_id' => $company->id, 'moved_at' => now(), 'moved_by' => auth()->id()])->save();
                $moved++;
            }
        }

        $notice = Notification::make()
            ->title($moved.' CSN(s) transferred to '.($company?->code ?? '?'))
            ->body($skipped ? 'Skipped: '.implode(', ', $skipped) : null);
        ($skipped ? $notice->warning() : $notice->success())->send();
    }

    /** Take moved-out CSNs back: the other company no longer sees them. */
    public static function takeBack(Collection $records): void
    {
        $taken = 0;

        foreach ($records as $record) {
            if ($record->isMovedOut()) {
                $record->forceFill(['moved_to_company_id' => null, 'moved_at' => null, 'moved_by' => null])->save();
                $taken++;
            }
        }

        Notification::make()->title($taken.' CSN(s) taken back')->success()->send();
    }

    /**
     * Delivery status of a CSN from its latest main DO (subsheet legs excluded): not assigned, assigned,
     * in transit, delivered or failed (with the driver's reason).
     *
     * @return array{label: string, color: string, note: ?string, tooltip?: ?string}
     */
    public static function deliveryState(ConsignmentNote $record): array
    {
        $dos = $record->relationLoaded('deliveryOrders') ? $record->deliveryOrders : $record->deliveryOrders()->with('failedDelivery')->get();
        $main = $dos->whereNull('parent_do_id')->whereNull('subsheet_id')->sortByDesc('id')->first();

        if (! $main) {
            return ['label' => 'Not assigned', 'color' => 'gray', 'note' => null];
        }

        $status = $main->status instanceof DeliveryOrderStatus ? $main->status : DeliveryOrderStatus::tryFrom((string) $main->status);

        return match ($status) {
            DeliveryOrderStatus::Failed => [
                'label' => 'Failed',
                'color' => 'danger',
                'note' => trim(($main->failedDelivery?->reason ? str((string) $main->failedDelivery->reason)->replace('_', ' ')->ucfirst()->limit(24) : 'Delivery failed')
                    .($main->failedDelivery?->failed_at ? ' · '.$main->failedDelivery->failed_at->format('d/m H:i') : '')),
                'tooltip' => $main->failedDelivery
                    ? trim('Reason: '.($main->failedDelivery->reason ?: '—').($main->failedDelivery->remarks ? "
Driver remarks: ".$main->failedDelivery->remarks : ''))
                    : null,
            ],
            DeliveryOrderStatus::Delivered => ['label' => 'Delivered', 'color' => 'success', 'note' => $main->delivered_at?->format('d/m H:i')],
            DeliveryOrderStatus::InTransit => ['label' => 'In transit', 'color' => 'info', 'note' => null],
            DeliveryOrderStatus::Assigned => ['label' => 'Assigned', 'color' => 'primary', 'note' => null],
            DeliveryOrderStatus::Transferred, DeliveryOrderStatus::Reassigned => ['label' => ucfirst((string) $status->value), 'color' => 'warning', 'note' => null],
            DeliveryOrderStatus::Cancelled => ['label' => 'DO cancelled', 'color' => 'gray', 'note' => null],
            default => ['label' => ucfirst(str_replace('_', ' ', (string) ($status?->value ?? $main->status))), 'color' => 'gray', 'note' => null],
        };
    }

    /** A steady colour per branch code (KL, JB, …), for the Branch tag. */
    public static function branchColor(?string $prefix): string
    {
        if (blank($prefix)) {
            return 'gray';
        }

        $palette = ['info', 'success', 'warning', 'danger', 'primary', 'purple'];

        return $palette[crc32(strtoupper($prefix)) % count($palette)];
    }

    /** The Items column: every line, "1 Pallet · Air compressor". @return list<string> */
    public static function itemLines(ConsignmentNote $record): array
    {
        return array_values(array_filter(explode("\n", (string) (static::itemsSummary($record)[2] ?? static::itemsSummary($record)[0]))));
    }

    /**
     * The items in short: ["1 Pallet · Air compressor", "+2 more" or null, every line].
     *
     * @return array{0: ?string, 1: ?string, 2: ?string}
     */
    public static function itemsSummary(ConsignmentNote $record): array
    {
        $lines = $record->lines->map(function ($line): string {
            $qty = rtrim(rtrim(number_format((float) $line->quantity, 2, '.', ''), '0'), '.');

            return trim($qty.' '.\App\Support\QuantityLabel::unit($line->uom)).' · '.\App\Support\ItemLabel::of($line);
        });

        return [
            $lines->first(),
            $lines->count() > 1 ? '+'.($lines->count() - 1).' more' : null,
            $lines->count() > 1 ? $lines->implode("\n") : null,
        ];
    }

    /** Under the CSN number: customer DO, the lorry and trip, the transfer code(s) and Subsheet / Break bulk tags. */
    public static function numberColumnNotes(ConsignmentNote $record): ?HtmlString
    {
        $mainLorry = $record->relationLoaded('deliveryOrder') ? $record->deliveryOrder?->lorry?->registration_no : null;
        $parts = array_filter([
            $record->customer_do_number ? 'DO '.e($record->customer_do_number) : null,
            // (the branch code is under the Status, not repeated here: client, 27 Nov 2026)
            // the CSN's own lorry (its main delivery order) and which of its trips, e.g. "JVW 5123 · T2" (user, 26 Nov 2026)
            $mainLorry ? static::lorryPlate($mainLorry.(($trip = $record->deliveryOrder?->jobSheet?->trip_no) ? ' · T'.$trip : '')) : null,
        ]);

        // no transfer code shown on the CSN list (client, 11 Nov 2026): not after the CSN number, not on the subsheet
        // lines, no column
        $tags = collect();

        if (($record->break_bulks_count ?? 0) > 0) {
            $tags->push('<span class="ow-csn-tag ow-csn-tag-bb">Break bulk'.($record->break_bulks_count > 1 ? ' ×'.$record->break_bulks_count : '').'</span>');
        }

        $lines = static::subsheetLines($record);

        if ($parts === [] && $tags->isEmpty() && $lines === '') {
            return null;
        }

        return new HtmlString(trim(implode(' · ', $parts).($tags->isNotEmpty() ? '<span class="ow-csn-tags">'.$tags->implode('').'</span>' : '')).$lines);
    }

    /** A lorry plate with a lorry icon (CSN number column: the CSN's lorry and each subsheet's). */
    public static function lorryPlate(string $plate): string
    {
        return '<span class="ow-lorry-plate" title="Lorry">'.svg('heroicon-o-truck', 'ow-lorry-icon')->toHtml().e($plate).'</span>';
    }

    /**
     * The CSN's subsheets as their own lines under its number: number, type, transfer code and lorry. A subsheet
     * without a lorry yet can be ticked (ListConsignmentNotes::$selectedSubsheets) and assigned with Assign to
     * lorry, alone or together with CSNs.
     */
    public static function subsheetLines(ConsignmentNote $record): string
    {
        $subsheets = $record->relationLoaded('subsheets') ? $record->subsheets : collect();

        // an own collection CSN made before 31 Dec 2026 has an O subsheet beside its code O: not shown while it has no
        // lorry (client: "transfer code O doesn't need to show subsheet"); one put on a lorry is real work and stays
        if ($record->transferCode?->code === 'O') {
            $subsheets = $subsheets->reject(fn (Subsheet $subsheet) => $subsheet->transfer_code === 'O' && ! $subsheet->sub_lorry_id);
        }

        if ($subsheets->isEmpty()) {
            return '';
        }

        $selectable = $record->status !== CsnStatus::Cancelled;

        $position = 0;

        return '<span class="ow-sub-lines">'.$subsheets->sortBy('id')->map(function (Subsheet $subsheet) use ($selectable, $record, &$position): string {
            $lorry = $subsheet->subLorry?->registration_no;
            $position++;
            // a subsheet numbered CSN number + transfer code shows as "Subsheet 1", "Subsheet 2" … (client, 11 Nov 2026:
            // no transfer code on the CSN list); one with its own number (SS-…) shows that number
            $label = filled($subsheet->transfer_code) && str_starts_with((string) $subsheet->number, (string) $record->number)
                ? 'Subsheet '.$position
                : (string) $subsheet->number;
            // tickable with or without a lorry (a subsheet on a lorry can be moved to another one), unless its leg
            // is delivered or cancelled; the tick sits in the table's tick-box column, level with its line
            $legDone = in_array($subsheet->deliveryOrder?->status, [DeliveryOrderStatus::Delivered, DeliveryOrderStatus::Cancelled], true);
            $tick = $selectable && ! $legDone
                ? '<input type="checkbox" class="ow-sub-tick fi-checkbox-input rounded border-none bg-white shadow-sm ring-1 transition duration-75 checked:ring-0 focus:ring-2 focus:ring-offset-0 dark:bg-white/5 text-primary-600 ring-gray-950/10 focus:ring-primary-600 checked:focus:ring-primary-500/50 dark:text-primary-500 dark:ring-white/20 dark:checked:bg-primary-500 dark:focus:ring-primary-500 dark:checked:focus:ring-primary-400/50" wire:model="selectedSubsheets" value="'.$subsheet->id.'" aria-label="Select '.e($label).'">'
                : '';

            // a click on the box opens 'Assign to a lorry' for this subsheet (client, 17 Dec 2026: no tick, no scroll
            // to the top for each pickup); the tick box still ticks it for several at once
            $open = $tick !== ''
                ? ' title="'.e($label === (string) $subsheet->number ? $label.' - ' : '').'Click to assign a lorry" onclick="if (event.target.type !== \'checkbox\') { event.preventDefault(); event.stopPropagation(); Livewire.find(this.closest(\'[wire\\\\:id]\').getAttribute(\'wire:id\')).mountAction(\'assignOneSubsheet\', { subsheet: '.(int) $subsheet->id.' }) }"'
                : '';

            return '<label class="ow-sub-line'.($open !== '' ? ' ow-sub-open' : '').'"'.$open.'>'
                .$tick
                .'<span class="ow-sub-arrow" aria-hidden="true">↳</span>'
                // its own number (SS-...) is not shown (user, 30 Dec 2026: more room; the type and the lorry are what is read
                // here) - it is the box's hint; "Subsheet 1" of a transfer code's subsheet stays
                .($label === (string) $subsheet->number ? '' : '<span class="ow-sub-no">'.e($label).'</span>')
                .'<span class="ow-csn-tag ow-sub-type-'.e((string) $subsheet->task_type).'">'.e($subsheet->typeLabel()).'</span>'
                // its transfer code as a tag, as beside the CSN number (user, 8 Dec 2026)
                .(filled($subsheet->transfer_code) ? '<span class="csn-ctype csn-ctype-code" style="margin-left:0" title="Transfer code of this subsheet">'.e((string) $subsheet->transfer_code).'</span>' : '')
                .'<span class="ow-sub-lorry">'.($lorry ? static::lorryPlate($lorry) : 'No lorry yet').'</span>'
                .'</label>';
        })->implode('').'</span>';
    }

    /**
     * @return array<int, string>
     */
    public static function customerOptions(): array
    {
        $query = Customer::query()
            ->where('status', 'active')
            ->orderBy('company_name');

        if ($companyId = CurrentCompany::id()) {
            $query->where('company_id', $companyId);
        }

        return $query->pluck('company_name', 'id')->all();
    }

    /**
     * @return array<int, string>
     */
    public static function lorryOptions(array $excludeIds = []): array
    {
        $query = \App\Support\TransferCodeAccess::lorries(Lorry::query()->where('is_active', true)->orderBy('registration_no'));

        if ($companyId = CurrentCompany::id()) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        if ($excludeIds !== []) {
            $query->whereNotIn('id', $excludeIds);
        }

        return $query->pluck('registration_no', 'id')->all();
    }

    /**
     * @return array<int, string>
     */
    public static function driverOptions(): array
    {
        $query = Driver::query()->where('is_active', true)->orderBy('name');

        if ($companyId = CurrentCompany::id()) {
            $query->where(function ($q) use ($companyId) {
                $q->where('company_id', $companyId)->orWhereNull('company_id');
            });
        }

        return $query->pluck('name', 'id')->all();
    }

    /**
     * Assign to lorry: only the lorry (its default driver drives; the trip is today's). With subsheets in the
     * selection also their type (default Transfer / handover) and transfer code, filled from the subsheets when
     * they agree.
     *
     * @param  Collection<int, Subsheet>|null  $subsheets
     * @return array<int, Forms\Components\Component>
     */
    /**
     * The CSNs ticked in the table, listed in a bulk action's window (user, 10 Nov 2026): number, customer, DO,
     * the lorry it is on now; a cancelled CSN or one not ready for dispatch is marked as skipped.
     */
    public static function selectedCsnsPlaceholder(Collection $records): Forms\Components\Placeholder
    {
        $records = $records->loadMissing(['customer', 'deliveryOrder.lorry']);

        return Forms\Components\Placeholder::make('selected_csns')
            ->label('Selected CSNs ('.$records->count().')')
            ->content(function () use ($records): HtmlString {
                $rows = $records->map(function (ConsignmentNote $csn): string {
                    $lorry = $csn->deliveryOrder?->lorry?->registration_no;
                    $skip = match (true) {
                        $csn->status === CsnStatus::Cancelled => 'Cancelled · skipped',
                        ! $csn->deliveryOrder && ! $csn->canAssignToLorry() => 'Not ready for dispatch · skipped',
                        default => null,
                    };

                    return '<tr>'
                        .'<td style="padding:.3rem .5rem;font-weight:600;white-space:nowrap">'.e($csn->number).'</td>'
                        .'<td style="padding:.3rem .5rem">'.e($csn->customer?->company_name ?? '—').'</td>'
                        .'<td style="padding:.3rem .5rem;white-space:nowrap">'.e($csn->customer_do_number ?: '—').'</td>'
                        .'<td style="padding:.3rem .5rem;white-space:nowrap">'.($skip ? '<span style="color:rgb(220 38 38)">'.e($skip).'</span>' : e($lorry ? 'On '.$lorry : 'Not on a lorry')).'</td>'
                        .'</tr>';
                })->implode('');

                return new HtmlString('<div style="max-height:14rem;overflow:auto;border:1px solid rgb(229 231 235);border-radius:.5rem">'
                    .'<table style="width:100%;font-size:.8rem;border-collapse:collapse">'
                    .'<thead><tr style="text-align:left;color:rgb(100 116 139);background:rgb(248 250 252)">'
                    .'<th style="padding:.3rem .5rem">CSN</th><th style="padding:.3rem .5rem">Customer</th><th style="padding:.3rem .5rem">DO</th><th style="padding:.3rem .5rem">Lorry now</th>'
                    .'</tr></thead><tbody>'.$rows.'</tbody></table></div>');
            })
            ->columnSpanFull();
    }

    /**
     * Transfer code on Assign to lorry (user, 10 Nov 2026), optional: with one picked the CSN keeps that code and goes
     * on the lorry itself - no subsheet is made (user, 3 Dec 2026; it was a transfer subsheet in place of the CSN).
     */
    public static function csnTransferCodeField(): Forms\Components\Select
    {
        return Forms\Components\Select::make('csn_transfer_code')
            ->label('Transfer code')
            ->placeholder('None · the CSN goes on the lorry')
            ->options(fn () => static::transferCodeOptions('transfer'))
            ->searchable()
            // a user bound to one transfer code has no field: their code is the one (client, 8 Dec 2026)
            ->visible(fn () => static::boundTransferCode() === null)
            ->columnSpanFull();
    }

    /**
     * The one transfer code of a user bound to exactly one (Master Data -> Transfer Codes -> Staff); null for an
     * admin, a user without a code, and a user with several (who picks among theirs). Such a user sees no transfer
     * code field (client, 8 Dec 2026): "user J only sees lorry J and the CSNs under J" - the code is theirs.
     */
    public static function boundTransferCode(): ?string
    {
        $codes = static::staffTransferCodes();

        return $codes !== null && count($codes) === 1 ? (string) $codes[0] : null;
    }

    /**
     * The form data of a window whose transfer code field a bound user does not see: their code where none came.
     * A CSN keeps the code it has ($data['csn_transfer_code'] stays empty, see withTransferCode's $onlyMissing).
     */
    public static function withBoundCode(array $data): array
    {
        if (($code = static::boundTransferCode()) !== null && blank($data['transfer_code'] ?? null) && ($data['task_type'] ?? null) !== 'incoming_psi') {
            $data['transfer_code'] = $code;
        }

        return $data;
    }

    /**
     * A transfer code picked on Assign to lorry (user, 3 Dec 2026): the code is kept on the CSN itself and the CSN goes
     * on the lorry - the main sheet. No subsheet is made any more (it was: a transfer subsheet per CSN, put on the lorry
     * in place of the CSN): the subsheets come later, where the goods are handed over. No code: the CSNs as they are.
     *
     * @return array{0: Collection, 1: Collection} the CSNs to put on the lorry, and no subsheets
     */
    public static function withTransferCode(Collection $csns, ?string $code, ?int $lorryId = null): array
    {
        static::$codeChanged = [];
        $code = trim((string) $code);
        // a user bound to one code (no field): their code, on the CSNs that have none yet - never over another code
        $onlyMissing = false;

        if ($code === '' && ($bound = static::boundTransferCode()) !== null) {
            [$code, $onlyMissing] = [$bound, true];
        }

        if ($code === '') {
            return [$csns, collect()];
        }

        $transferCode = TransferCode::query()->where('code', $code)->first();

        if (! $transferCode) {
            Notification::make()->title('Transfer code '.$code.' was not found: the CSNs are assigned without it.')->warning()->send();

            return [$csns, collect()];
        }

        $refused = [];

        foreach ($csns as $csn) {
            if ($csn->status === CsnStatus::Cancelled || (int) $csn->transfer_code_id === (int) $transferCode->id || ($onlyMissing && $csn->transfer_code_id)) {
                continue;
            }

            // a CSN already on a lorry moves to that lorry's job of the new code; the change is on its audit log
            // (client, 8 Dec 2026: J to O must not stay under job J)
            // going to another lorry in the same step ($lorryId): the job of the new code is opened on that lorry
            // only (assignSelection), none left behind on the lorry it leaves
            try {
                $on = $csn->deliveryOrder()->first();
                $stays = ! $on || $lorryId === null || (int) $on->lorry_id === $lorryId;

                if (app(\App\Domains\Dispatch\Actions\ChangeCsnTransferCode::class)->execute($csn, $transferCode, auth()->user(), $stays) && $on) {
                    static::$codeChanged[] = (int) $csn->id;
                }
            } catch (Throwable $e) {
                $refused[] = $csn->number.' ('.$e->getMessage().')';
            }
        }

        if ($refused !== []) {
            Notification::make()->title('Transfer code not changed')->body(implode(', ', $refused))->warning()->send();
        }

        return [$csns->map(fn (ConsignmentNote $csn) => $csn->refresh()), collect()];
    }

    public static function assignLorryFormSchema(?Collection $subsheets = null, ?Collection $csns = null): array
    {
        $subsheets ??= collect();
        $types = $subsheets->pluck('task_type')->filter()->unique();
        $codes = $subsheets->pluck('transfer_code')->filter()->unique();

        // an order with a chartered lorry (user, 13 Nov 2026): a note of the size chartered and the fleet vehicles of
        // that size, over the lorry field — for the CSNs being assigned and those of the subsheets
        // no banner (client, 26 Nov 2026): each lorry shows its size, and the ones that fit are tagged and listed first
        $assigned = ($csns ?? collect())->concat($subsheets->map(fn ($subsheet) => $subsheet->consignmentNote));
        $hint = \App\Support\CharteredLorryFit::hint($assigned);

        $fields = [
            Forms\Components\Select::make('lorry_id')
                ->label('Lorry')
                ->placeholder('Select lorry')
                ->helperText($hint ?: null)
                ->options(fn () => \App\Support\CharteredLorryFit::options($assigned))
                ->allowHtml()
                ->required()
                ->searchable()
                ->live()
                ->afterStateUpdated(fn ($state, Forms\Set $set) => $set('job_sheet_id', static::openTrips($state)->keys()->first()))
                ->columnSpanFull(),
            // a lorry with Trip 1 and Trip 2 open today: choose the trip (user, 26 Nov 2026); the latest one by default
            Forms\Components\Select::make('job_sheet_id')
                ->label('Trip')
                ->options(fn (Forms\Get $get) => static::openTrips($get('lorry_id'))->all())
                ->visible(fn (Forms\Get $get) => static::openTrips($get('lorry_id'))->count() > 1)
                ->required(fn (Forms\Get $get) => static::openTrips($get('lorry_id'))->count() > 1)
                ->selectablePlaceholder(false)
                ->helperText('This lorry has more than one open trip today. Choose the trip this goes on.')
                ->columnSpanFull(),
        ];

        if ($subsheets->isNotEmpty()) {
            $fields[] = Forms\Components\Select::make('task_type')
                ->label('Task type (subsheets)')
                ->options(collect(Subsheet::ADMIN_TYPES)->mapWithKeys(fn (string $type) => [$type => static::subsheetTypeOption($type)])->all())
                ->default($types->count() === 1 && in_array($types->first(), Subsheet::ADMIN_TYPES, true) ? $types->first() : 'transfer')
                ->live()
                ->required();
            $fields[] = Forms\Components\Select::make('transfer_code')
                ->label('Transfer code (subsheets)')
                ->options(fn (Forms\Get $get) => static::transferCodeOptions($get('task_type')))
                ->default($codes->count() === 1 ? $codes->first() : null)
                ->searchable()
                // a user bound to one code has no field: a subsheet keeps its code, else theirs (client, 8 Dec 2026)
                ->visible(fn (Forms\Get $get) => $get('task_type') !== 'incoming_psi' && static::boundTransferCode() === null)
                ->required(fn (Forms\Get $get) => $get('task_type') !== 'incoming_psi' && static::boundTransferCode() === null);
            $fields[] = static::pickupCommissionField()
                ->default($subsheets->count() === 1 && (float) $subsheets->first()->psi_amount > 0 ? number_format((float) $subsheets->first()->psi_amount, 2, '.', '') : null)
                ->visible(fn (Forms\Get $get) => $get('task_type') === 'incoming_psi')
                ->columnSpanFull();
        }

        return [Forms\Components\Group::make($fields)->columns(2)];
    }

    /**
     * Assign to lorry for the CSNs and subsheets selected on the list (either may be empty): each CSN gets its
     * delivery order on the lorry, each subsheet its own leg (with the type / transfer code of the form).
     *
     * @param  Collection<int, ConsignmentNote>  $records
     * @param  Collection<int, Subsheet>  $subsheets
     */
    /** The CSNs already on a lorry whose transfer code withTransferCode just changed (their job followed). */
    protected static array $codeChanged = [];

    public static function assignSelection(Collection $records, Collection $subsheets, array $data, $livewire = null): void
    {
        [$done, $doneSubsheets, $moved, $skipped] = [0, 0, 0, []];
        $lorry = Lorry::query()->findOrFail($data['lorry_id']);
        $trip = filled($data['job_sheet_id'] ?? null) ? JobSheet::query()->where('lorry_id', $lorry->id)->find($data['job_sheet_id']) : null;

        foreach ($records as $record) {
            if ($record->status === CsnStatus::Cancelled) {
                $skipped[] = $record->number.' (cancelled)';

                continue;
            }

            try {
                $main = $record->deliveryOrder()->first();

                if ($main) {
                    // already on a lorry: move it to the lorry picked (a delivered / cancelled delivery is refused)
                    // the same lorry: skipped, unless another of its trips was chosen (moves Trip 1 -> Trip 2)
                    if ((int) $main->lorry_id === (int) $lorry->id && (! $trip || (int) $main->job_sheet_id === (int) $trip->id || $main->jobSheet?->parent_job_sheet_id === $trip->id)) {
                        // the same lorry with a new transfer code: it moved to the job of that code, nothing skipped
                        if (in_array((int) $record->id, static::$codeChanged, true)) {
                            $done++;

                            continue;
                        }

                        $skipped[] = $record->number.' (already on '.$lorry->registration_no.')';

                        continue;
                    }

                    app(AssignDeliveryOrderToLorry::class)->execute($main, $lorry, null, null, $trip);
                    $moved++;
                } elseif (! $record->canAssignToLorry()) {
                    $skipped[] = $record->number.' (not ready for dispatch)';

                    continue;
                } else {
                    static::runAssignAndSubsheets($record, $data, notify: false);
                }

                $done++;
            } catch (Throwable $e) {
                $skipped[] = $record->number.' ('.$e->getMessage().')';
            }
        }

        foreach ($subsheets as $subsheet) {
            try {
                $wasAssigned = $subsheet->isAssigned();
                app(CreateSubsheet::class)->assignToLorry($subsheet, $lorry, array_filter([
                    'task_type' => $data['task_type'] ?? null,
                    // a Pickup has no transfer code
                    'transfer_code' => ($data['task_type'] ?? null) === 'incoming_psi' ? null : (($data['transfer_code'] ?? null) ?: (static::boundTransferCode() !== null ? ($subsheet->transfer_code ?: static::boundTransferCode()) : null)),
                ], fn ($value) => filled($value)) + (($data['task_type'] ?? null) === 'incoming_psi' && is_numeric($data['psi_amount'] ?? null) ? ['psi_amount' => (float) $data['psi_amount']] : []));
                $doneSubsheets++;
                $moved += $wasAssigned ? 1 : 0;
            } catch (Throwable $e) {
                $skipped[] = $subsheet->number.' ('.$e->getMessage().')';
            }
        }

        if ($livewire && property_exists($livewire, 'selectedSubsheets')) {
            $livewire->selectedSubsheets = [];
        }

        $title = collect([
            $done ? $done.' CSN(s)' : null,
            $doneSubsheets ? $doneSubsheets.' subsheet(s)' : null,
        ])->filter()->implode(' and ');

        $notice = Notification::make()
            ->title(($title ?: 'Nothing').' assigned to '.$lorry->registration_no)
            ->body(collect([
                $moved ? $moved.' moved from another lorry.' : null,
                $skipped ? 'Skipped: '.implode(', ', $skipped) : null,
            ])->filter()->implode(' ') ?: null);
        ($skipped ? $notice->warning() : $notice->success())->send();
    }

    /**
     * @return array<int, Forms\Components\Component>
     */
    public static function additionalTaskFormFields(bool $dehydrated = false): array
    {
        return [
            Forms\Components\Toggle::make('needs_additional_task')
                ->label('Requires pickup before main delivery')
                ->live()
                ->afterStateUpdated(function ($state, Forms\Set $set, Forms\Get $get): void {
                    if ($state && $get('from_location_id')) {
                        $set('additional_task_to_location_id', $get('from_location_id'));
                    }
                })
                ->dehydrated($dehydrated)
                ->columnSpanFull(),
            Forms\Components\Group::make([
                Forms\Components\Placeholder::make('main_route_hint')
                    ->label('Main CSN route')
                    ->content(function (Forms\Get $get): string {
                        $from = static::locationLabel($get('from_location_id'));
                        $to = static::locationLabel($get('to_location_id'));

                        if (! $from && ! $to) {
                            return 'Set the CSN From/To area first.';
                        }

                        return trim(($from ?: '?').' → '.($to ?: '?'));
                    })
                    ->columnSpanFull(),
                Forms\Components\Select::make('additional_task_from_location_id')
                    ->label('Pickup from')
                    ->options(fn () => static::locationOptions())
                    ->searchable()
                    ->live()
                    ->dehydrated($dehydrated),
                Forms\Components\Select::make('additional_task_to_location_id')
                    ->label('Deliver to hub')
                    ->options(fn () => static::locationOptions())
                    ->default(fn (Forms\Get $get) => $get('from_location_id'))
                    ->searchable()
                    ->dehydrated($dehydrated),
                Forms\Components\Select::make('sub_lorry_ids')
                    ->label('Assisting lorry')
                    ->options(fn () => static::lorryOptions())
                    ->multiple()
                    ->searchable()
                    ->dehydrated($dehydrated)
                    ->columnSpanFull(),
                Forms\Components\Select::make('additional_task_type')
                    ->label('Task type')
                    ->options([
                        'incoming_psi' => Subsheet::TYPES['incoming_psi'],
                        'transfer' => Subsheet::TYPES['transfer'],
                    ])
                    ->default('incoming_psi')
                    ->required()
                    ->live()
                    ->dehydrated($dehydrated),
                Forms\Components\Select::make('transfer_code')
                    ->label('Transfer code')
                    ->options(function (Forms\Get $get) {
                        $query = TransferCode::query()->where('is_active', true);

                        if (($get('additional_task_type') ?? 'incoming_psi') === 'incoming_psi') {
                            $query->where('type', 'incoming');
                        }

                        return $query->pluck('name', 'code');
                    })
                    ->searchable()
                    ->nullable()
                    ->dehydrated($dehydrated),
                Forms\Components\TextInput::make('psi_amount')
                    ->label('PSI amount')
                    ->numeric()
                    ->default(0)
                    ->prefix('RM')
                    ->dehydrated($dehydrated),
                Forms\Components\TextInput::make('pso_amount')
                    ->label('PSO amount')
                    ->numeric()
                    ->default(0)
                    ->prefix('RM')
                    ->dehydrated($dehydrated),
                Forms\Components\Textarea::make('additional_task_notes')
                    ->label('Task notes')
                    ->rows(2)
                    ->dehydrated($dehydrated)
                    ->columnSpanFull(),
            ])
                ->visible(fn (Forms\Get $get): bool => (bool) $get('needs_additional_task'))
                ->columns(2)
                ->columnSpanFull(),
        ];
    }

    /** @return array<string, mixed> */
    public static function additionalTaskPayload(array $data): array
    {
        $from = static::locationLabel($data['additional_task_from_location_id'] ?? null);
        $to = static::locationLabel($data['additional_task_to_location_id'] ?? null);
        $segmentRoute = $data['additional_task_segment_route'] ?? null;

        if (! $segmentRoute && $from && $to) {
            $segmentRoute = "{$from} → {$to}";
        }

        return [
            'needs_additional_task' => (bool) ($data['needs_additional_task'] ?? false),
            'transfer_code' => $data['transfer_code'] ?? null,
            'task_type' => $data['additional_task_type'] ?? $data['task_type'] ?? 'incoming_psi',
            'segment_route' => $segmentRoute,
            'psi_amount' => $data['psi_amount'] ?? 0,
            'pso_amount' => $data['pso_amount'] ?? 0,
            'notes' => $data['additional_task_notes'] ?? $data['notes'] ?? null,
        ];
    }

    /** @return array<int, string> */
    public static function locationOptions(): array
    {
        // the location's name only (as on the order page)
        return Location::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (Location $location) => [
                $location->id => trim((string) $location->name),
            ])
            ->all();
    }

    public static function locationLabel(?string $locationId): ?string
    {
        if (! $locationId) {
            return null;
        }

        $location = Location::query()->find($locationId);

        return $location ? strtoupper($location->name) : null;
    }

    /**
     * A lorry's open (not completed) own trips on a date, newest first, as "Trip 2 · KL0063 (Draft)".
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public static function openTrips(mixed $lorryId, ?string $date = null): \Illuminate\Support\Collection
    {
        if (blank($lorryId)) {
            return collect();
        }

        return JobSheet::query()
            ->where('kind', 'main')
            ->where('lorry_id', $lorryId)
            ->whereDate('operating_date', $date ?? now()->toDateString())
            ->where('status', '!=', \App\Enums\JobSheetStatus::Completed->value)
            ->orderByDesc('trip_no')
            ->get(['id', 'number', 'trip_no', 'status'])
            ->mapWithKeys(fn (JobSheet $sheet) => [$sheet->id => $sheet->tripLabel().' · '.$sheet->number.' ('.$sheet->status->getLabel().')']);
    }

    /** Puts one CSN on the lorry of the form (driver: the lorry's default driver; the trip chosen, else the open one). */
    public static function runAssignAndSubsheets(ConsignmentNote $record, array $data, bool $notify = true): void
    {
        $lorry = Lorry::findOrFail($data['lorry_id']);
        $trip = filled($data['job_sheet_id'] ?? null)
            ? JobSheet::query()->where('lorry_id', $lorry->id)->find($data['job_sheet_id'])
            : null;

        $do = app(AssignCsnToLorry::class)->execute(
            $record,
            $lorry,
            $data['operating_date'] ?? null,
            filled($data['driver_id'] ?? null) ? (int) $data['driver_id'] : null,
            null,
            $trip,
        );

        if ($notify) {
            $do->loadMissing('jobSheet');
            Notification::make()
                ->title('Assigned — DO '.$do->number.' · '.$do->jobSheet?->tripLabel().' ('.$do->jobSheet?->number.')')
                ->success()
                ->send();
        }
    }

    /**
     * Create subsheets: Type (Subsheet / Transfer, Transfer by default; Break bulk is shown but set from the driver
     * app only), transfer code (required) and lorries (optional: without one the subsheet is assigned later).
     *
     * @return array<int, Forms\Components\Component>
     */
    public static function subsheetCreateForm(): array
    {
        return [
            Forms\Components\Radio::make('task_type')
                ->label('Type')
                ->options(collect(Subsheet::TYPES)->mapWithKeys(fn (string $label, string $type) => [$type => static::subsheetTypeOption($type)])->all())
                ->disableOptionWhen(fn (string $value): bool => ! in_array($value, Subsheet::ADMIN_TYPES, true))
                ->default('transfer')
                ->inline()
                ->live()
                ->afterStateUpdated(fn (Forms\Set $set) => $set('transfer_code', null))
                ->required(),
            // a Pickup needs no transfer code (user, 20 Oct 2026)
            Forms\Components\Select::make('transfer_code')
                ->label('Transfer code')
                ->options(fn (Forms\Get $get) => static::transferCodeOptions($get('task_type')))
                ->searchable()
                // a user bound to one transfer code has no field: the subsheet takes their code (client, 8 Dec 2026)
                ->visible(fn (Forms\Get $get) => $get('task_type') !== 'incoming_psi' && static::boundTransferCode() === null)
                ->required(fn (Forms\Get $get) => $get('task_type') !== 'incoming_psi' && static::boundTransferCode() === null),
            Forms\Components\Select::make('sub_lorry_ids')
                ->label('Lorries')
                ->options(fn () => static::lorryOptions())
                ->multiple()
                ->live()
                ->searchable(),
            static::pickupCommissionField()
                ->visible(fn (Forms\Get $get) => $get('task_type') === 'incoming_psi' && filled($get('sub_lorry_ids'))),
        ];
    }

    /**
     * A Pickup put on a lorry: the commission for its driver (optional), taken from the CSN's commission (80% of the
     * CSN total) before the other drivers share the rest.
     */
    public static function pickupCommissionField(): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make('psi_amount')
            ->label('Commission amount (pickup driver)')
            ->numeric()
            ->minValue(0)
            ->prefix('RM')
            ->placeholder('0.00');
    }

    /** Type label of a subsheet: Pickup, Transfer or Break bulk (the same wherever a task type shows). */
    public static function subsheetTypeOption(string $type): string
    {
        return Subsheet::TYPES[$type] ?? $type;
    }

    /** Active transfer codes; a Pickup takes the incoming ones. @return array<string, string> */
    public static function transferCodeOptions(?string $type = null): array
    {
        // a user bound to transfer codes picks among their own only (client, 8 Dec 2026)
        $own = static::staffTransferCodes();

        return TransferCode::query()
            ->where('is_active', true)
            ->when($own !== null, fn ($q) => $q->whereIn('code', $own))
            ->when($type === 'incoming_psi', fn ($q) => $q->where('type', 'incoming'))
            ->orderBy('code')
            ->get()
            ->mapWithKeys(fn (TransferCode $t) => [$t->code => filled($t->name) ? $t->code.' — '.$t->name : $t->code])
            ->all();
    }

    /**
     * Subsheet fields of older pages (CSN view / edit): the same as Create subsheets.
     *
     * @return array<int, Forms\Components\Component>
     */
    public static function subsheetOptionFields(bool $includeAmounts = false): array
    {
        return array_values(array_filter(static::subsheetCreateForm(), fn ($field) => ! in_array($field->getName(), ['sub_lorry_ids', 'psi_amount'], true)));
    }

    /**
     * @return array<int, Forms\Components\Component>
     */
    public static function deliveryOrdersModalForm(ConsignmentNote $record): array
    {
        $hasDos = $record->deliveryOrders()->exists();
        $readOnly = $record->status === CsnStatus::Cancelled;

        $fields = [];

        if ($hasDos) {
            $fields[] = Forms\Components\Radio::make('delivery_order_id')
                ->label('Delivery orders')
                ->options(fn () => static::deliveryOrderRadioOptions($record))
                ->descriptions(fn () => static::deliveryOrderRadioDescriptions($record))
                ->required()
                ->live()
                ->disabled($readOnly)
                ->afterStateUpdated(function (?string $state, Forms\Set $set): void {
                    if (! $state) {
                        return;
                    }

                    $do = DeliveryOrder::query()->with('jobSheet')->find($state);
                    if (! $do) {
                        return;
                    }

                    $set('lorry_id', $do->lorry_id);
                    $set('driver_id', $do->driver_id);
                    $set('operating_date', $do->jobSheet?->operating_date ?? now());
                })
                ->columnSpanFull();
        }

        $fields[] = Forms\Components\Group::make(static::doAssignLorryFields())
            ->visible(fn (Forms\Get $get) => ! $hasDos || filled($get('delivery_order_id')))
            ->disabled($readOnly)
            ->columns(2);

        return $fields;
    }

    /**
     * @return array<int, string>
     */
    public static function deliveryOrderRadioOptions(ConsignmentNote $record): array
    {
        return static::deliveryOrdersForModal($record)
            ->mapWithKeys(fn (DeliveryOrder $do) => [
                (string) $do->id => $do->number,
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public static function deliveryOrderRadioDescriptions(ConsignmentNote $record): array
    {
        return static::deliveryOrdersForModal($record)
            ->mapWithKeys(function (DeliveryOrder $do) {
                $type = $do->isSubDo() ? 'Subsheet' : 'Main';
                $lorry = $do->lorry?->registration_no ?? 'No lorry assigned';
                $driver = $do->driver?->name ?? 'No driver';
                $status = $do->status instanceof DeliveryOrderStatus
                    ? ucfirst(str_replace('_', ' ', $do->status->value))
                    : (string) $do->status;

                return [
                    (string) $do->id => "{$type} · {$lorry} · {$driver} · {$status}",
                ];
            })
            ->all();
    }

    /** @return Collection<int, DeliveryOrder> */
    public static function deliveryOrdersForModal(ConsignmentNote $record): Collection
    {
        return $record->deliveryOrders()
            ->with(['lorry', 'driver'])
            ->orderByRaw('(parent_do_id is null and subsheet_id is null) desc')
            ->orderBy('id')
            ->get();
    }

    /**
     * @return array<int, Forms\Components\Component>
     */
    public static function doAssignLorryFields(): array
    {
        return [
            Forms\Components\Select::make('lorry_id')
                ->label('Lorry')
                ->options(fn () => static::lorryOptions())
                ->required()
                ->searchable()
                ->live()
                ->afterStateUpdated(function ($state, Forms\Set $set) {
                    $lorry = Lorry::query()->find($state);
                    $set('driver_id', $lorry?->default_driver_id);
                }),
            Forms\Components\Select::make('driver_id')
                ->label('Driver')
                ->options(fn () => static::driverOptions())
                ->searchable()
                ->required(),
            Forms\Components\DatePicker::make('operating_date')->default(now()),
        ];
    }

    public static function handleDeliveryOrderModalSubmit(ConsignmentNote $record, array $data): void
    {
        try {
            if ($record->deliveryOrders()->exists()) {
                $do = DeliveryOrder::query()
                    ->where('consignment_note_id', $record->id)
                    ->findOrFail($data['delivery_order_id']);

                $do = app(AssignDeliveryOrderToLorry::class)->execute(
                    $do,
                    Lorry::findOrFail($data['lorry_id']),
                    $data['operating_date'] ?? null,
                    isset($data['driver_id']) ? (int) $data['driver_id'] : null,
                );

                Notification::make()
                    ->title('Lorry assigned — '.$do->number)
                    ->success()
                    ->send();

                return;
            }

            $do = app(AssignCsnToLorry::class)->execute(
                $record,
                Lorry::findOrFail($data['lorry_id']),
                $data['operating_date'] ?? null,
                isset($data['driver_id']) ? (int) $data['driver_id'] : null,
            );

            Notification::make()
                ->title('DO created — '.$do->number)
                ->success()
                ->send();
        } catch (Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    /**
     * Subsheets of a CSN: one per lorry given (put on that lorry now), or one without a lorry when none is given
     * (assigned later). The CSN needs no lorry of its own first; a lorry already carrying the CSN or one of its
     * subsheets is skipped.
     */
    public static function createSubsheetsForLorries(ConsignmentNote $record, Collection $lorryIds, array $data): int
    {
        $record->loadMissing('deliveryOrder');
        $action = app(CreateSubsheet::class);
        $data = static::withBoundCode($data);
        $payload = [
            'task_type' => $data['task_type'] ?? $data['additional_task_type'] ?? null,
            'transfer_code' => $data['transfer_code'] ?? null,
            'psi_amount' => $data['psi_amount'] ?? 0,
            'pso_amount' => $data['pso_amount'] ?? null,
            'segment_route' => $data['segment_route'] ?? null,
            'notes' => $data['additional_task_notes'] ?? $data['notes'] ?? null,
        ];
        $payload = array_filter($payload, fn ($value) => $value !== null);
        $lorryIds = $lorryIds->filter()->map(fn ($id) => (int) $id)->unique()->values();

        if ($lorryIds->isEmpty()) {
            $action->forCsn($record, $payload);

            return 1;
        }

        $created = 0;
        $skipped = [];

        foreach (Lorry::query()->whereIn('id', $lorryIds->all())->get() as $lorry) {
            // the CSN's own lorry carries it already (a Pickup may be on it too: user, 28 Nov 2026); a lorry with a
            // subsheet of this CSN has one
            if ((int) $lorry->id === (int) $record->deliveryOrder?->lorry_id && ($payload['task_type'] ?? null) !== 'incoming_psi') {
                $skipped[] = $lorry->registration_no.' already carries this CSN (its main lorry)';

                continue;
            }

            if ($record->subsheets()->where('sub_lorry_id', $lorry->id)->exists()) {
                $skipped[] = $lorry->registration_no.' already has a subsheet of this CSN';

                continue;
            }

            DB::transaction(fn () => $action->assignToLorry($action->forCsn($record, $payload), $lorry, $payload));
            $created++;
        }

        // nothing created: say why (user, 27 Oct 2026: "0 subsheets" gave no reason)
        if ($created === 0 && $skipped !== []) {
            throw new \InvalidArgumentException('No subsheet created: '.implode('; ', $skipped).'. Pick another lorry, or leave Lorries empty to assign one later.');
        }

        return $created;
    }

    public static function pdfUrl(ConsignmentNote $record): string
    {
        return route('filament.admin.consignment-notes.pdf', [
            'tenant' => Filament::getTenant(),
            'consignmentNote' => $record,
        ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\SubsheetsRelationManager::class,
        ];
    }

    // every CSN comes from an order (user, 26 Oct 2026): no CSN is made by hand, the create page is closed too
    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListConsignmentNotes::route('/'),
            'create' => Pages\CreateConsignmentNote::route('/create'),
            'view' => Pages\ViewConsignmentNote::route('/{record}'),
            'edit' => Pages\EditConsignmentNote::route('/{record}/edit'),
        ];
    }
}
