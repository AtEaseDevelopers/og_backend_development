<?php

namespace App\Filament\Resources;

use App\Domains\Quotation\Models\OrderEditRequest;
use App\Filament\Pages\OrderDetail;
use App\Filament\Resources\OrderEditRequestResource\Pages;
use App\Support\CurrentCompany;
use App\Support\Permissions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Order Edit Approvals (user, 12 Dec 2026): the requests to edit an order whose Cash Bill is paid. A user asks on the
 * order page; a user with "Approve the edit of an order whose Cash Bill is paid" approves or rejects here or on the
 * order page.
 */
class OrderEditRequestResource extends Resource
{
    protected static ?string $model = OrderEditRequest::class;

    protected static bool $isScopedToTenant = false;

    protected static ?string $slug = 'order-edit-approvals';

    protected static ?string $navigationIcon = 'heroicon-o-pencil-square';

    protected static ?string $navigationGroup = 'Operations';

    protected static ?string $navigationLabel = 'Order Edit Approvals';

    protected static ?string $modelLabel = 'order edit request';

    protected static ?string $pluralModelLabel = 'Order Edit Approvals';

    protected static ?int $navigationSort = 1;

    /** Seen by who may edit orders (their own requests) and who approves. */
    public static function canViewAny(): bool
    {
        return Permissions::allows('orders.edit') || OrderEditRequest::approver();
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->when(CurrentCompany::id(), fn ($query, $id) => $query->where('company_id', $id));
    }

    public static function getNavigationBadge(): ?string
    {
        if (! OrderEditRequest::approver()) {
            return null;
        }

        $count = static::getEloquentQuery()->where('status', OrderEditRequest::PENDING)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['quotation.customer:id,company_name', 'quotation.portalEnquiry', 'requester:id,name', 'reviewer:id,name']))
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Requested')->dateTime('d/m/Y H:i')->sortable(),
                Tables\Columns\TextColumn::make('quotation.number')->label('Order')
                    ->state(fn (OrderEditRequest $record) => $record->quotation?->orderNumber())
                    ->description(fn (OrderEditRequest $record) => $record->quotation?->customer?->company_name)
                    ->url(fn (OrderEditRequest $record) => $record->quotation ? OrderDetail::urlFor('order', (int) $record->quotation_id) : null)
                    ->color('primary')
                    ->searchable(query: fn (Builder $query, string $search) => $query->whereHas('quotation', fn ($q) => $q->withoutGlobalScopes()->where('number', 'like', "%{$search}%"))),
                Tables\Columns\TextColumn::make('requester.name')->label('Requested by')->description(fn (OrderEditRequest $record) => $record->reason)->wrap(),
                // what the edit changes, one field under the other (client, 15 Dec 2026): the admin sees it before approving
                Tables\Columns\TextColumn::make('changes')->label('Changes')
                    ->state(fn (OrderEditRequest $record) => filled($record->changes) ? 'x' : null)
                    ->formatStateUsing(fn (OrderEditRequest $record) => new \Illuminate\Support\HtmlString(view('filament.partials.order-edit-changes', ['changes' => (array) $record->changes])->render()))
                    ->placeholder('—')
                    ->wrap(),
                Tables\Columns\TextColumn::make('status')->badge()
                    ->formatStateUsing(fn ($state) => OrderEditRequest::LABELS[$state] ?? $state)
                    ->color(fn ($state) => OrderEditRequest::COLORS[$state] ?? 'gray')
                    ->description(fn (OrderEditRequest $record) => $record->reviewer ? trim($record->reviewer->name.' · '.$record->reviewed_at?->format('d/m/Y H:i').($record->review_note ? ' · '.$record->review_note : '')) : null)
                    ->wrap(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('status')->options(OrderEditRequest::LABELS),
            ])
            ->actions([
                Tables\Actions\Action::make('approve')
                    ->label('Approve')
                    ->color('success')
                    ->icon('heroicon-o-check')
                    ->visible(fn (OrderEditRequest $record) => $record->reviewableBy())
                    ->requiresConfirmation()
                    ->modalHeading(fn (OrderEditRequest $record) => 'Approve the edit of '.$record->quotation?->orderNumber().'?')
                    ->modalDescription(fn (OrderEditRequest $record) => filled($record->changes) ? 'The order, its CSN and its Cash Bill are changed now.' : 'The user may then edit the order once.')
                    ->action(function (OrderEditRequest $record): void {
                        static::decide($record, true, null);
                    }),
                Tables\Actions\Action::make('reject')
                    ->label('Reject')
                    ->color('danger')
                    ->icon('heroicon-o-x-mark')
                    ->visible(fn (OrderEditRequest $record) => $record->reviewableBy())
                    ->form([Forms\Components\Textarea::make('note')->label('Reason')->rows(2)->maxLength(500)])
                    ->action(function (OrderEditRequest $record, array $data): void {
                        static::decide($record, false, $data['note'] ?? null);
                    }),
            ]);
    }

    public static function decide(OrderEditRequest $record, bool $approve, ?string $note): void
    {
        try {
            $record->review(auth()->user(), $approve, $note);
            Notification::make()->title($approve ? 'Edit approved' : 'Edit request rejected')->success()->send();
        } catch (\Throwable $e) {
            Notification::make()->title($e->getMessage())->danger()->send();
        }
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListOrderEditRequests::route('/')];
    }
}
