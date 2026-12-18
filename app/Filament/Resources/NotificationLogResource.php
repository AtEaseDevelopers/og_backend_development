<?php

namespace App\Filament\Resources;

use App\Domains\Notification\Models\NotificationLog;
use App\Filament\Resources\NotificationLogResource\Pages;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/** Message / email history: recipient, type, channel, time, delivery status, related document. */
class NotificationLogResource extends Resource
{
    /** Open to the roles ticked for "integrations.view" on Master Data → Roles & Permission (13 Nov 2026). */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = NotificationLog::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static ?string $navigationIcon = 'heroicon-o-bell-alert';

    protected static ?string $navigationGroup = 'Integrations';

    protected static ?string $navigationLabel = 'Notifications Log';

    protected static ?int $navigationSort = 65;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Time')->dateTime('d/m/Y H:i')->sortable(),
                // values stacked in a cell so the table needs no sideways scroll at laptop width (user, 19 Dec 2026: as Lorry Database)
                Tables\Columns\TextColumn::make('event')->badge()->color('gray')->formatStateUsing(fn ($state) => ucfirst(str_replace('_', ' ', (string) $state)))
                    ->description(fn (NotificationLog $r) => $r->channel ? ucfirst((string) $r->channel) : null),
                Tables\Columns\TextColumn::make('recipient_name')->label('Recipient')->description(fn (NotificationLog $r) => $r->recipient_contact)->searchable(),
                Tables\Columns\TextColumn::make('subject')->limit(50)->wrap()->searchable(),
                Tables\Columns\TextColumn::make('status')->badge()->color(fn ($state) => match ($state) {
                    'sent' => 'success', 'ready' => 'info', 'failed' => 'danger', default => 'gray',
                })->description(fn (NotificationLog $r) => $r->notifiable_type ? class_basename((string) $r->notifiable_type).' #'.$r->notifiable_id : null),
                Tables\Columns\TextColumn::make('error')->limit(40)->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('channel')->options(['email' => 'Email', 'whatsapp' => 'WhatsApp', 'system' => 'System']),
                Tables\Filters\SelectFilter::make('status')->options(['sent' => 'Sent', 'sending' => 'Sending', 'ready' => 'Ready (WhatsApp)', 'skipped' => 'Skipped', 'failed' => 'Failed']),
                Tables\Filters\SelectFilter::make('recipient_type')->options(['customer' => 'Customer', 'driver' => 'Driver', 'user' => 'Staff']),
            ])
            ->actions([
                Tables\Actions\Action::make('openWhatsApp')
                    ->label('Send via WhatsApp')
                    ->icon('heroicon-o-chat-bubble-left-right')
                    ->color('success')
                    ->visible(fn (NotificationLog $r) => filled($r->whatsapp_url))
                    ->url(fn (NotificationLog $r) => $r->whatsapp_url, shouldOpenInNewTab: true),
                Tables\Actions\Action::make('preview')
                    ->label('Message')
                    ->icon('heroicon-o-eye')
                    ->modalContent(fn (NotificationLog $r) => new \Illuminate\Support\HtmlString('<pre class="whitespace-pre-wrap text-sm">'.e($r->subject."\n\n".$r->message).'</pre>'))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListNotificationLogs::route('/'),
        ];
    }
}
