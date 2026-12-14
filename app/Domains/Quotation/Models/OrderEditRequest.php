<?php

namespace App\Domains\Quotation\Models;

use App\Enums\InvoiceStatus;
use App\Models\Concerns\BelongsToCompany;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Edit of an order whose Cash Bill is paid needs an approval (user, 12 Dec 2026; the client's points 11 and 12, 15 Dec
 * 2026). A user who holds "Approve the edit of an order whose Cash Bill is paid" (Roles & Permission) and may amend
 * edits and saves straight away. Any other user who may edit orders makes the edit on Edit order and submits it with
 * a reason: nothing changes yet. The request keeps what was keyed (payload) and what it changes (changes, shown to the
 * approver on Order Edit Approvals and on the order page). Approved: the edit is applied - the order, its CSN and its
 * Cash Bill change then. Rejected: nothing changes.
 *
 * A request made before 15 Dec 2026 has no payload: approved, the user who asked edits the order once (the old way).
 */
class OrderEditRequest extends Model
{
    use BelongsToCompany;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const USED = 'used';

    public const LABELS = [self::PENDING => 'Pending approval', self::APPROVED => 'Approved', self::REJECTED => 'Rejected', self::USED => 'Edited'];

    public const COLORS = [self::PENDING => 'warning', self::APPROVED => 'success', self::REJECTED => 'danger', self::USED => 'gray'];

    public const PERMISSION = 'orders.approve_cashbill_edit';

    /**
     * True while a submitted edit is being keyed (Edit order of a user who submits) or applied (the approval): the
     * records are open to the editor then, the approval being what decides.
     */
    public static bool $drafting = false;

    protected $fillable = ['company_id', 'quotation_id', 'requested_by', 'reason', 'payload', 'changes', 'status', 'reviewed_by', 'reviewed_at', 'review_note', 'used_at'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'used_at' => 'datetime', 'payload' => 'array', 'changes' => 'array'];
    }

    public function quotation(): BelongsTo
    {
        return $this->belongsTo(Quotation::class)->withoutGlobalScopes();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** The order has a Cash Bill and money was received for it. */
    public static function needsApproval(Quotation $order): bool
    {
        return $order->invoices()->where('invoices.type', 'cash_bill')->where('invoices.status', '!=', InvoiceStatus::Cancelled->value)->exists()
            && (float) $order->payments()->where('status', '!=', 'cancelled')->sum('amount') > 0;
    }

    public static function approver(?User $user = null): bool
    {
        return Permissions::allows(self::PERMISSION, $user);
    }

    /** The user's approved request for the order that was not used yet. */
    public static function approvedFor(Quotation $order, ?User $user = null): ?self
    {
        $user ??= auth()->user();

        // an approved request not used yet; a submitted edit was applied by its approval (used_at set)
        return $user ? static::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->where('requested_by', $user->id)->where('status', self::APPROVED)->whereNull('used_at')->latest('id')->first() : null;
    }

    public static function pendingFor(Quotation $order): ?self
    {
        return static::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->where('status', self::PENDING)->latest('id')->first();
    }

    /** May the user edit the order as far as this approval goes. */
    public static function allowed(Quotation $order, ?User $user = null): bool
    {
        if (! static::needsApproval($order)) {
            return Permissions::allows('orders.amend', $user);
        }

        if (static::$drafting) {
            return true;
        }

        return (static::approver($user) && Permissions::allows('orders.amend', $user)) || static::approvedFor($order, $user) !== null;
    }

    /** May the user make the edit and submit it for approval: may edit orders, no request waits already. */
    public static function maySubmit(Quotation $order, ?User $user = null): bool
    {
        return static::needsApproval($order)
            && \App\Domains\Quotation\Actions\AmendOrder::amendableState($order)
            && Permissions::allows('orders.edit', $user)
            && ! ((static::approver($user) && Permissions::allows('orders.amend', $user)) || static::approvedFor($order, $user) !== null)
            && static::pendingFor($order) === null;
    }

    /**
     * The edit keyed on Edit order, kept until it is approved.
     *
     * @param  array{type: string, id: int, data: array<string, mixed>}  $payload  the editor's target and what it would save
     * @param  list<array{label: string, from: string, to: string}>  $changes
     */
    public static function submit(Quotation $order, User $user, string $reason, array $payload, array $changes): self
    {
        $request = static::ask($order, $user, $reason);
        $request->update(['payload' => $payload, 'changes' => $changes]);

        return $request;
    }

    /** The submitted edit is saved as the user who made it (the approval): the order, its CSN and its Cash Bill change now. */
    private function apply(): void
    {
        $payload = (array) $this->payload;
        $order = Quotation::query()->withoutGlobalScopes()->with('portalEnquiry')->find((int) ($payload['id'] ?? 0));

        if (($payload['type'] ?? 'order') === 'enquiry') {
            $enquiry = PortalEnquiry::query()->withoutGlobalScopes()->find((int) ($payload['id'] ?? 0));
            $single = null;
        } else {
            $enquiry = $order?->portalEnquiry;
            $single = $enquiry ? null : $order;
        }

        if (! $enquiry && ! $single) {
            throw new InvalidArgumentException('The order of this edit no longer exists.');
        }

        static::$drafting = true;

        try {
            \Illuminate\Support\Facades\DB::transaction(fn () => app(\App\Domains\Quotation\Actions\UpdateOrderRecords::class)
                ->execute($enquiry, $single, (array) ($payload['data'] ?? []), $this->requester ?? auth()->user()));
        } finally {
            static::$drafting = false;
        }
    }

    public static function ask(Quotation $order, User $user, string $reason): self
    {
        if (static::pendingFor($order)) {
            throw new InvalidArgumentException('An edit request for this order is already waiting for approval.');
        }

        return static::query()->create([
            'company_id' => $order->company_id,
            'quotation_id' => $order->id,
            'requested_by' => $user->id,
            'reason' => trim($reason),
            'status' => self::PENDING,
        ]);
    }

    /** May this user approve or reject this request: it is pending, the user holds the permission and did not ask. */
    public function reviewableBy(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user && $this->status === self::PENDING && (int) $this->requested_by !== (int) $user->id && static::approver($user);
    }

    public function review(User $user, bool $approve, ?string $note = null): void
    {
        if (! $this->reviewableBy($user)) {
            throw new InvalidArgumentException('You cannot approve or reject this edit request.');
        }

        // a submitted edit is applied by the approval; when it cannot be saved the request stays pending
        $applied = $approve && filled($this->payload);
        if ($applied) {
            $this->apply();
        }

        $this->update([
            'status' => $approve ? self::APPROVED : self::REJECTED,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
            'review_note' => filled($note) ? trim((string) $note) : null,
            'used_at' => $applied ? now() : null,
        ]);
    }

    /** The edit was saved: the user's approved request of the order is used. */
    public static function markUsed(Quotation $order, ?User $user = null): void
    {
        // (a submitted edit is already marked by its approval: used_at set)
        static::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->where('requested_by', ($user ?? auth()->user())?->id)->where('status', self::APPROVED)->whereNull('used_at')->latest('id')->first()
            ?->update(['status' => self::USED, 'used_at' => now()]);
    }
}
