<?php

namespace App\Filament\Resources\CommissionRuleResource\Pages;

use App\Domains\Commission\Actions\TransferCodeCommission;
use App\Domains\MasterData\Models\CommissionGoodsRate;
use App\Filament\Concerns\HasExcelColumnFilters;
use App\Filament\Resources\CommissionRuleResource;
use App\Support\CharteredLorryFit;
use App\Support\CurrentCompany;
use Filament\Actions;
use Filament\Forms;
use Filament\Resources\Pages\ManageRecords;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Commission Rules. A company paid by the client's sheet (KL: transfer code % and the goods %) never reads the rules
 * of the list, so its page lists the commission % by goods instead (user, 10 Dec 2026): a row per chartered lorry
 * size and the row General / loose goods, each with its Edit. The other companies are paid by the rules and keep
 * the rules list.
 */
class ManageCommissionRules extends ManageRecords
{
    use HasExcelColumnFilters;

    protected static string $resource = CommissionRuleResource::class;

    public function usesSheet(): bool
    {
        return in_array((string) CurrentCompany::get()?->code, TransferCodeCommission::COMPANIES, true);
    }

    public function mount(): void
    {
        parent::mount();

        // a company of the sheet without rows yet starts from the client's sheet, so the list has them to edit
        if ($this->usesSheet() && ($companyId = CurrentCompany::id()) && ! CommissionGoodsRate::query()->where('company_id', $companyId)->exists()) {
            CommissionGoodsRate::query()->create(['company_id' => $companyId, 'size_label' => null, 'company_percent' => CommissionGoodsRate::GENERAL_DEFAULT]);

            foreach (CommissionGoodsRate::SHEET as $label => $percent) {
                CommissionGoodsRate::query()->create(['company_id' => $companyId, 'size_label' => $label, 'company_percent' => $percent]);
            }

            CommissionGoodsRate::forget();
        }
    }

    public function table(Table $table): Table
    {
        if (! $this->usesSheet()) {
            return parent::table($table);
        }

        $percent = fn (float $value): string => rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.').'%';
        $mayEdit = fn (): bool => CommissionRuleResource::canCreate();

        return $table
            ->query(fn () => CommissionGoodsRate::query()->where('company_id', CurrentCompany::id())
                // the lorry sizes from the smallest, General / loose goods last
                ->orderByRaw('size_label is null')->orderByRaw('cast(size_label as decimal(10,2))')->orderBy('size_label'))
            ->modelLabel('goods commission')->pluralModelLabel('goods commissions')
            ->recordUrl(null)->recordAction(null)
            ->paginated(false)
            ->description('The company\'s commission of the amount before tax; the lorry is paid the rest. A lorry size without a row, and a CSN with a transfer code, use General / loose goods.')
            ->columns([
                Tables\Columns\TextColumn::make('size_label')->label('Goods')
                    ->state(fn (CommissionGoodsRate $record): string => $record->size_label ? 'Chartered lorry '.$record->size_label : 'General / loose goods'),
                Tables\Columns\TextColumn::make('company_percent')->label('Company commission')->formatStateUsing(fn ($state) => $percent((float) $state)),
                Tables\Columns\TextColumn::make('lorry_percent')->label('Lorry')->state(fn (CommissionGoodsRate $record): string => $percent(100 - (float) $record->company_percent)),
            ])
            ->actions([
                Tables\Actions\Action::make('editRate')->label('Edit')->icon('heroicon-m-pencil-square')
                    ->visible($mayEdit)
                    ->modalHeading(fn (CommissionGoodsRate $record): string => $record->size_label ? 'Chartered lorry '.$record->size_label : 'General / loose goods')
                    ->modalWidth('md')
                    ->fillForm(fn (CommissionGoodsRate $record): array => ['company_percent' => (float) $record->company_percent])
                    ->form([static::percentField()])
                    ->action(function (CommissionGoodsRate $record, array $data): void {
                        $record->update(['company_percent' => (float) $data['company_percent']]);
                        CommissionGoodsRate::forget();
                    }),
                Tables\Actions\Action::make('deleteRate')->label('Delete')->icon('heroicon-m-trash')->color('danger')
                    ->visible(fn (CommissionGoodsRate $record): bool => $mayEdit() && $record->size_label !== null)
                    ->requiresConfirmation()
                    ->modalDescription('This lorry size is then paid as General / loose goods.')
                    ->action(function (CommissionGoodsRate $record): void {
                        $record->delete();
                        CommissionGoodsRate::forget();
                    }),
            ])
            ->bulkActions([])
            ->filters([]);
    }

    private static function percentField(): Forms\Components\TextInput
    {
        return Forms\Components\TextInput::make('company_percent')->label('Company commission')->numeric()->minValue(0)->maxValue(100)->suffix('%')->required();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('newSize')
                ->label('New lorry size')
                ->visible(fn (): bool => $this->usesSheet() && CommissionRuleResource::canCreate())
                ->modalWidth('md')
                ->form([
                    Forms\Components\TextInput::make('size_label')->label('Lorry size')->placeholder('20 FT')->required()
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail): void {
                            $size = CharteredLorryFit::size((string) $value);

                            if (! $size) {
                                $fail('Type a size as 20 FT or 3 Ton.');
                            } elseif (CommissionGoodsRate::query()->where('company_id', CurrentCompany::id())->where('size_label', $size['label'])->exists()) {
                                $fail('This lorry size is already in the list.');
                            }
                        }),
                    static::percentField(),
                ])
                ->action(function (array $data): void {
                    CommissionGoodsRate::query()->create([
                        'company_id' => CurrentCompany::id(),
                        'size_label' => CharteredLorryFit::size((string) $data['size_label'])['label'],
                        'company_percent' => (float) $data['company_percent'],
                    ]);
                    CommissionGoodsRate::forget();
                }),
            Actions\CreateAction::make()->visible(fn (): bool => ! $this->usesSheet()),
        ];
    }
}
