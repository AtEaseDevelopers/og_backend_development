<?php

namespace App\Filament\Concerns;

use Filament\Forms\Components;
use Filament\Notifications\Notification;

/**
 * A Master Data view page as the customer's (user, 10 Dec 2026): the record's form shown as compact cards, label
 * beside value, and each card has its own Edit that turns its values into boxes on the page, with Save and Cancel
 * (no edit window, no other page). One card at a time. A section of the resource's form is a card; fields outside a
 * section share one card named after the record. For a ViewRecord page whose edit page saves the form as it is.
 */
trait EditsCardsInPlace
{
    public ?string $editingCard = null;

    protected function getForms(): array
    {
        $form = static::getResource()::form(
            $this->makeForm()
                ->operation($this->editingCard !== null ? 'edit' : 'view')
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

        foreach ($cards as $index => $card) {
            $key = 'c'.$index;
            $fields = array_map(
                fn ($field) => method_exists($field, 'inlineLabel')
                    ? $field->columnSpan(array_fill_keys(['default', 'sm', 'md', 'lg', 'xl', '2xl'], 'full'))->inlineLabel()
                    : $field->columnSpan(array_fill_keys(['default', 'sm', 'md', 'lg', 'xl', '2xl'], 'full')),
                static::flatCardFields($card->getChildComponents()),
            );

            if (blank($card->getHeading())) {
                $card->heading(str(static::getResource()::getModelLabel())->headline()->toString());
            }

            // read as plain rows until its Edit is pressed (the card's CSS in customer-compact-style)
            $card->compact()->columns(1)->columnSpan(1)
                ->extraAttributes(fn (): array => ['class' => 'cv-compact cv-card-form md-card'.($this->editingCard === $key ? '' : ' md-card-view')])
                ->schema([
                    // the card's values are boxes only while this card is edited
                    Components\Group::make($fields)->columns(1)->disabled(fn (): bool => $this->editingCard !== $key),
                ])
                ->headerActions([
                    Components\Actions\Action::make('edit_'.$key)->label('Edit')->icon('heroicon-m-pencil-square')->size('sm')->link()
                        ->visible(fn (): bool => $this->editingCard === null && static::getResource()::canEdit($this->getRecord()))
                        ->action(fn () => $this->editCard($key)),
                    Components\Actions\Action::make('cancel_'.$key)->label('Cancel')->size('sm')->color('gray')
                        ->visible(fn (): bool => $this->editingCard === $key)
                        ->action(fn () => $this->cancelCard()),
                    Components\Actions\Action::make('save_'.$key)->label('Save')->size('sm')
                        ->visible(fn (): bool => $this->editingCard === $key)
                        ->action(fn () => $this->saveCard()),
                ]);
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
    private function switchCard(?string $key): void
    {
        $this->editingCard = $key;
        $this->hasCachedForms = false;
        $this->cachedForms = null;
    }

    public function editCard(string $key): void
    {
        abort_unless(static::getResource()::canEdit($this->getRecord()), 403);
        $this->switchCard($key);
    }

    public function saveCard(): void
    {
        abort_unless($this->editingCard !== null && static::getResource()::canEdit($this->getRecord()), 403);

        $data = $this->form->getState();
        $this->getRecord()->update($data);
        $this->form->model($this->getRecord())->saveRelationships();

        $this->switchCard(null);
        $this->fillForm();

        Notification::make()->title('Saved')->success()->send();
    }

    public function cancelCard(): void
    {
        $this->switchCard(null);
        $this->resetErrorBag();
        $this->fillForm();
    }

    protected function getHeaderActions(): array
    {
        return [];
    }
}
