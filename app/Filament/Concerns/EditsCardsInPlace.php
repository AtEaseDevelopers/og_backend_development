<?php

namespace App\Filament\Concerns;

use Filament\Forms\Components;
use Filament\Notifications\Notification;

/**
 * A Master Data view page as the customer's (user, 10 Dec 2026): the record's form shown as compact cards, label
 * beside value. One Edit at the top of the page (user, 12 Dec 2026; each card had its own): every card turns its values
 * into boxes together, with Cancel and Save at the top (no edit window, no other page). A section of the resource's
 * form is a card; fields outside a section share one card named after the record. For a ViewRecord page whose edit
 * page saves the form as it is.
 */
trait EditsCardsInPlace
{
    use StartsEditingOnRequest;

    /** The page is in edit mode: every card shows its boxes (user, 12 Dec 2026). */
    public bool $editing = false;

    protected function getForms(): array
    {
        $form = static::getResource()::form(
            $this->makeForm()
                ->operation($this->editing ? 'edit' : 'view')
                ->model($this->getRecord())
                ->statePath($this->getFormStatePath())
                ->columns(['default' => 1, 'lg' => 2]),
        );

        $cards = [];
        $loose = [];
        $flush = function () use (&$cards, &$loose): void {
            if ($loose !== []) {
                $cards[] = Components\Section::make(str(static::getResource()::getModelLabel())->headline()->toString())->schema($loose);
                $loose = [];
            }
        };

        foreach ($form->getComponents(withHidden: true) as $component) {
            if ($component instanceof Components\Section) {
                $flush();
                $cards[] = $component;
            } else {
                $loose[] = $component;
            }
        }
        $flush();

        foreach ($cards as $card) {
            $fields = array_map(
                fn ($field) => method_exists($field, 'inlineLabel')
                    ? $field->columnSpan(array_fill_keys(['default', 'sm', 'md', 'lg', 'xl', '2xl'], 'full'))->inlineLabel()
                    : $field->columnSpan(array_fill_keys(['default', 'sm', 'md', 'lg', 'xl', '2xl'], 'full')),
                static::flatCardFields($card->getChildComponents()),
            );

            if (blank($card->getHeading())) {
                $card->heading(str(static::getResource()::getModelLabel())->headline()->toString());
            }

            // read as plain rows until Edit is pressed at the top (the card's CSS in customer-compact-style)
            $card->compact()->columns(1)->columnSpan(1)
                ->extraAttributes(fn (): array => ['class' => 'cv-compact cv-card-form md-card'.($this->editing ? '' : ' md-card-view')])
                ->schema([
                    Components\Group::make($fields)->columns(1)->disabled(fn (): bool => ! $this->editing),
                ])
                ->headerActions([]);
        }

        return [
            'form' => $form->schema([
                Components\View::make('filament.infolists.customer-compact-style')->columnSpanFull(),
                ...$cards,
            ]),
        ];
    }

    /** @return list<\Filament\Forms\Components\Component> a card's fields one under the other (grids opened up) */
    private static function flatCardFields(array $components): array
    {
        $flat = [];

        foreach ($components as $component) {
            if ($component instanceof Components\Grid || $component instanceof Components\Group) {
                $flat = [...$flat, ...static::flatCardFields($component->getChildComponents())];
            } else {
                $flat[] = $component;
            }
        }

        return $flat;
    }

    /** The form was built for this request before the switch: build it again for the new state. */
    private function switchEditing(bool $on): void
    {
        $this->editing = $on;
        $this->hasCachedForms = false;
        $this->cachedForms = null;
    }

    public function startEditing(): void
    {
        abort_unless(static::getResource()::canEdit($this->getRecord()), 403);
        $this->switchEditing(true);
    }

    /** Every card saved together. */
    public function saveEditing(): void
    {
        abort_unless($this->editing && static::getResource()::canEdit($this->getRecord()), 403);

        $this->saveCards($this->form->getState());

        $this->switchEditing(false);
        $this->record = $this->getRecord()->fresh();
        $this->fillForm();

        Notification::make()->title('Saved')->success()->send();
    }

    /** @param  array<string, mixed>  $data */
    protected function saveCards(array $data): void
    {
        $this->getRecord()->update($data);
        $this->form->model($this->getRecord())->saveRelationships();
    }

    public function cancelEditing(): void
    {
        $this->switchEditing(false);
        $this->resetErrorBag();
        $this->fillForm();
    }

    protected function getHeaderActions(): array
    {
        return $this->editActions();
    }

    /** The cards are the page (a resource's read-only infolist is not shown). */
    protected function hasInfolist(): bool
    {
        return false;
    }

    /** Edit at the top of the page; while editing, Cancel and Save in its place. @return list<\Filament\Actions\Action> */
    protected function editActions(): array
    {
        return [
            \Filament\Actions\Action::make('editAll')->label('Edit')->icon('heroicon-m-pencil-square')
                ->visible(fn (): bool => ! $this->editing && static::getResource()::canEdit($this->getRecord()))
                ->action(fn () => $this->startEditing()),
            \Filament\Actions\Action::make('cancelAll')->label('Cancel')->color('gray')
                ->visible(fn (): bool => $this->editing)
                ->action(fn () => $this->cancelEditing()),
            \Filament\Actions\Action::make('saveAll')->label('Save')
                ->visible(fn (): bool => $this->editing)
                ->action(fn () => $this->saveEditing()),
        ];
    }
}
