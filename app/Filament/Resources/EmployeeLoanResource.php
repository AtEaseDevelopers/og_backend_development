<?php

namespace App\Filament\Resources;

use App\Domains\Billing\Models\EmployeeLoan;
use App\Domains\MasterData\Models\Driver;
use App\Filament\Resources\EmployeeLoanResource\Pages;
use App\Support\CurrentCompany;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * Employee Loans (client's Payment & Receipts module, via user 10 Dec 2026): a page to record only - which employee
 * owes how much and how much was paid back. Nothing else in the system reads it. The list exports to Excel.
 */
class EmployeeLoanResource extends Resource
{
    use \App\Filament\Concerns\HasModulePermissions;

    /** Open to the roles ticked for "billing.view" on Master Data → Roles & Permission. */
    public static function canViewAny(): bool
    {
        return \App\Support\Permissions::screen(static::class);
    }

    protected static ?string $model = EmployeeLoan::class;

    protected static ?string $tenantOwnershipRelationshipName = 'company';

    protected static ?string $navigationIcon = 'heroicon-o-user-minus';

    protected static ?string $navigationGroup = 'Billing';

    protected static ?string $navigationLabel = 'Employee Loans';

    protected static ?string $modelLabel = 'employee loan';

    protected static ?int $navigationSort = 27;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\DatePicker::make('loan_date')->label('Date')->default(now())->required(),
            // a driver picked fills the name; any other employee is typed
            Forms\Components\Select::make('driver_id')
                ->label('Driver (optional)')
                ->options(fn () => Driver::query()
                    ->when(CurrentCompany::id(), fn ($q, $id) => $q->where(fn ($w) => $w->where('company_id', $id)->orWhereNull('company_id')))
                    ->orderBy('name')->pluck('name', 'id'))
                ->searchable()
                ->live()
                ->afterStateUpdated(fn ($state, Forms\Set $set) => $state ? $set('employee_name', (string) Driver::query()->whereKey($state)->value('name')) : null),
            Forms\Components\TextInput::make('employee_name')->label('Employee')->required()->maxLength(150),
            Forms\Components\TextInput::make('reason')->maxLength(255),
            Forms\Components\TextInput::make('amount')->label('Loan amount')->numeric()->minValue(0.01)->prefix('RM')->required(),
            Forms\Components\TextInput::make('repaid_amount')->label('Paid back')->numeric()->minValue(0)->prefix('RM')->default(0)->lte('amount'),
            Forms\Components\Textarea::make('remarks')->rows(2)->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        $rm = fn ($state) => 'RM '.number_format((float) $state, 2);

        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['paymentVoucher:id,number', 'creator:id,name']))
            ->columns([
                Tables\Columns\TextColumn::make('loan_date')->label('Date')->date('d/m/Y')->sortable(),
                Tables\Columns\TextColumn::make('employee_name')->label('Employee')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('reason')->wrap()->searchable()->placeholder('—'),
                Tables\Columns\TextColumn::make('paymentVoucher.number')->label('Payment voucher')->placeholder('—'),
                Tables\Columns\TextColumn::make('amount')->label('Loan')->formatStateUsing($rm)->alignEnd()->sortable()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('Total')->formatStateUsing($rm)),
                Tables\Columns\TextColumn::make('repaid_amount')->label('Paid back')->formatStateUsing($rm)->alignEnd()
                    ->summarize(Tables\Columns\Summarizers\Sum::make()->label('Total')->formatStateUsing($rm)),
                Tables\Columns\TextColumn::make('balance')->label('Balance')->state(fn (EmployeeLoan $record) => $record->balance())->formatStateUsing($rm)->alignEnd()->weight('bold')
                    ->color(fn (EmployeeLoan $record) => $record->balance() > 0 ? 'danger' : 'success'),
                Tables\Columns\TextColumn::make('remarks')->wrap()->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('creator.name')->label('Recorded by')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('loan_date', 'desc')
            ->actions([
                Tables\Actions\EditAction::make()->modalWidth('2xl'),
                Tables\Actions\DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListEmployeeLoans::route('/')];
    }
}
