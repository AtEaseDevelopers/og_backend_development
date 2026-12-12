<?php

namespace App\Domains\Billing\Models;

use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A payment received for an Other Invoice (user, 12 Dec 2026): recorded on Billing > Other Invoices. */
class OtherInvoicePayment extends Model
{
    use BelongsToCompany;

    protected $fillable = ['company_id', 'other_invoice_id', 'payment_date', 'amount', 'method', 'reference', 'remarks', 'created_by'];

    protected function casts(): array
    {
        return ['payment_date' => 'date', 'amount' => 'decimal:2'];
    }

    public function otherInvoice(): BelongsTo
    {
        return $this->belongsTo(OtherInvoice::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
