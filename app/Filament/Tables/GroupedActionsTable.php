<?php

namespace App\Filament\Tables;

use Filament\Tables\Actions\Action;
use Filament\Tables\Actions\ActionGroup;
use Filament\Tables\Table;

/**
 * Every table's row actions behind one three-dots button (user, 26 Nov 2026: a row of Accept / Duplicate / PDF / Edit /
 * Delete links made the rows very wide). Bound in place of Filament's Table (AppServiceProvider), so it holds for
 * every list, relation manager and page table without touching each one.
 *
 * A row with a single action keeps its button (a menu of one is a click more for nothing); a table that already
 * groups its actions is left as it is.
 */
class GroupedActionsTable extends Table
{
    /** @var array<Action | ActionGroup>|null */
    protected ?array $ogGroupedActions = null;

    public function getActions(): array
    {
        $actions = parent::getActions();

        if (count($actions) < 2 || array_filter($actions, fn ($action) => $action instanceof ActionGroup) !== []) {
            return $actions;
        }

        // built once: the same actions (still mounted by their names), shown as the items of the menu
        return $this->ogGroupedActions ??= [
            ActionGroup::make($actions)
                ->table($this)
                ->icon('heroicon-m-ellipsis-vertical')
                ->tooltip('Actions')
                ->dropdownPlacement('bottom-end'),
        ];
    }

    public function actions(array | ActionGroup $actions, \Filament\Tables\Enums\ActionsPosition | string | \Closure | null $position = null): static
    {
        $this->ogGroupedActions = null;

        return parent::actions($actions, $position);
    }

    public function pushActions(array | ActionGroup $actions): static
    {
        $this->ogGroupedActions = null;

        return parent::pushActions($actions);
    }
}
