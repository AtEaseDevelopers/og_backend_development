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
 * Edit of an order whose Cash Bill is paid needs an approval (user, 12 Dec 2026). A user asks with a reason; another
 * user who holds "Approve the edit of an order whose Cash Bill is paid" (Roles & Permission) approves or rejects.
 * Approved, the user who asked may edit the order on Edit order once: the save marks the request used. A user who
 * holds that permission (and may amend) edits without asking.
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

    protected $fillable = ['company_id', 'quotation_id', 'requested_by', 'reason', 'status', 'reviewed_by', 'reviewed_at', 'review_note', 'used_at'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'used_at' => 'datetime'];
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

        return $user ? static::query()->withoutGlobalScopes()->where('quotation_id', $order->id)->where('requested_by', $user->id)->where('status', self::APPROVED)->latest('id')->first() : null;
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

        return (static::approver($user) && Permissions::allows('orders.amend', $user)) || static::approvedFor($order, $user) !== null;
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

        $this->update([
            'status' => $approve ? self::APPROVED : self::REJECTED,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
            'review_note' => filled($note) ? trim((string) $note) : null,
        ]);
    }

    /** The edit was saved: the user's approved request of the order is used. */
    public static function markUsed(Quotation $order, ?User $user = null): void
    {
        static::approvedFor($order, $user)?->update(['status' => self::USED, 'used_at' => now()]);
    }
}
