<?php

namespace App\Models\Concerns;

use App\Support\PeriodLock;

/**
 * A document with a month lock of its own on Settings > Period Lock (client, 26 Dec 2026: Job, Credit Note, Debit
 * Note, Refund Note, Payment Voucher, Commission). While its month is locked a signed-in user cannot create it
 * (back-dated), change it or remove it, whichever page or button is used.
 *
 * The model says which lock it is under and its date:
 *   periodLockDocument(): ?string   a key of PeriodLock::DOCUMENTS, or null for none
 *   periodLockDates(): array        the date now and, when changed, the date before
 */
trait GuardedByPeriodLock
{
    public static function bootGuardedByPeriodLock(): void
    {
        foreach (['creating', 'updating', 'deleting'] as $event) {
            static::{$event}(fn ($model) => PeriodLock::guard($model));
        }
    }

    /** The company whose lock applies. */
    public function periodLockCompanyId(): ?int
    {
        return ((int) $this->getAttribute('company_id')) ?: null;
    }
}
