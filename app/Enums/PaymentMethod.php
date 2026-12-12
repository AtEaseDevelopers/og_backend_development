<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum PaymentMethod: string implements HasLabel
{
    case Cash = 'cash';
    case Counter = 'counter';
    case BankTransfer = 'bank_transfer';
    case Online = 'online';
    case Ewallet = 'ewallet';
    case Cheque = 'cheque';
    case Cod = 'cod';
    case Credit = 'credit';
    // the customer's extra money of a voided order, used on a new order (user, 12 Dec 2026)
    case CustomerCredit = 'customer_credit';

    public function getLabel(): ?string
    {
        return match ($this) {
            self::Cash => 'Cash',
            self::Counter => 'Pay at Counter',
            // named Online Transfer (client, 6 Dec 2026; it was Bank Transfer)
            self::BankTransfer => 'Online Transfer',
            self::Online => 'Online Payment',
            self::Ewallet => 'eWallet',
            self::Cheque => 'Cheque',
            self::Cod => 'Cash on Delivery',
            self::Credit => 'Credit Term',
            self::CustomerCredit => 'Extra money (voided order)',
        };
    }

    /** Section F: only Cash / Pay at Counter submissions require two approval levels. */
    public function requiresTwoApprovals(): bool
    {
        return in_array($this, [self::Cash, self::Counter], true);
    }

    /**
     * The methods a payment is recorded with on the admin side, in this order (client, 6 Dec 2026): Cash, eWallet,
     * Online Transfer, Cheque - the others are off the list. They stay as cases: payments already recorded with them
     * (Pay at Counter, Online Payment), the customer portal's own flows and the COD / Credit terms still name them.
     *
     * @return array<string, string>
     */
    public static function recordable(): array
    {
        return collect([self::Cash, self::Ewallet, self::BankTransfer, self::Cheque])
            ->mapWithKeys(fn (self $c) => [$c->value => $c->getLabel()])
            ->all();
    }

    /** @return array<string, string> */
    public static function options(bool $customerFacing = false): array
    {
        return collect(self::cases())
            ->when($customerFacing, fn ($c) => $c->reject(fn (self $m) => in_array($m, [self::Cod, self::Credit], true)))
            ->mapWithKeys(fn (self $c) => [$c->value => $c->getLabel()])
            ->all();
    }
}
