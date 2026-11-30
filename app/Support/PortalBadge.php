<?php

namespace App\Support;

/**
 * A coloured status pill for the customer portal pages. One colour rule on every page (user, 1 Dec 2026: the pages
 * were "so many text"): amber = waiting for someone, blue = in progress, green = done, red = stopped, grey = neutral
 * (a draft, an old version).
 */
class PortalBadge
{
    /** @param  array{label: string, tone: string}  $status  tone: green|amber|red|blue|stone */
    public static function html(array $status): string
    {
        [$bg, $fg] = match ($status['tone']) {
            'green' => ['#dcfce7', '#166534'],
            'amber' => ['#fef3c7', '#92400e'],
            'red' => ['#fee2e2', '#991b1b'],
            'blue' => ['#dbeafe', '#1e40af'],
            default => ['#f5f5f4', '#57534e'],
        };

        return '<span class="badge" style="background:'.$bg.';color:'.$fg.'">'.e($status['label']).'</span>';
    }

    public static function tag(?string $label, string $tone = 'stone'): string
    {
        return filled($label) ? static::html(['label' => (string) $label, 'tone' => $tone]) : '—';
    }

    /** The value of an enum (or a plain string). */
    private static function value(mixed $status): string
    {
        return (string) ($status instanceof \BackedEnum ? $status->value : $status);
    }

    /** The label of an enum (getLabel / label), else the value in words. */
    private static function label(mixed $status): string
    {
        if (is_object($status)) {
            foreach (['shortLabel', 'getLabel', 'label'] as $method) {
                if (method_exists($status, $method)) {
                    return (string) $status->{$method}();
                }
            }
        }

        return ucfirst(str_replace('_', ' ', static::value($status)));
    }

    /** The payment term of an order: Cash / COD / Credit. */
    public static function orderType(mixed $type): string
    {
        return blank($type) ? '—' : static::tag(static::label($type), match (static::value($type)) {
            'cash' => 'green', 'cod' => 'amber', 'term' => 'blue', default => 'stone',
        });
    }

    /** The stage of an order record. */
    public static function stage(mixed $status): string
    {
        return blank($status) ? '—' : static::tag(is_object($status) && method_exists($status, 'label') ? $status->label() : static::label($status), match (static::value($status)) {
            'sent', 'pending_review', 'negotiation', 'pending_approval' => 'amber',
            'accepted', 'confirmed' => 'blue',
            'converted' => 'green',
            'rejected', 'expired', 'cancelled' => 'red',
            default => 'stone',
        });
    }

    /** An order record the customer rarely needs again (an old version, a closed or cancelled one): shown dimmed. */
    public static function isOld(mixed $status): bool
    {
        return in_array(static::value($status), ['superseded', 'closed', 'cancelled', 'expired', 'rejected'], true);
    }

    /** The status of a submitted order form. */
    public static function enquiry(mixed $status): string
    {
        return blank($status) ? '—' : static::tag(is_object($status) && method_exists($status, 'label') ? $status->label() : static::label($status), match (static::value($status)) {
            'pending' => 'amber',
            'in_review' => 'blue',
            'quoted' => 'green',
            'rejected', 'cancelled' => 'red',
            default => 'stone',
        });
    }

    /** The status of a consignment note. */
    public static function csn(mixed $status): string
    {
        return blank($status) ? '—' : static::tag(static::label($status), match (static::value($status)) {
            'pending_assignment', 'confirmed' => 'amber',
            'assigned', 'in_transit' => 'blue',
            'delivered' => 'green',
            'cancelled' => 'red',
            default => 'stone',
        });
    }

    /** The status of a delivery order (one lorry's leg of a consignment note). */
    public static function delivery(mixed $status): string
    {
        return blank($status) ? '—' : static::tag(static::label($status), match (static::value($status)) {
            'assigned', 'in_transit', 'transferred', 'reassigned' => 'blue',
            'delivered' => 'green',
            'failed', 'cancelled' => 'red',
            default => 'stone',
        });
    }

    /** The status of an invoice / cash bill. */
    public static function invoice(mixed $status): string
    {
        return blank($status) ? '—' : static::tag(static::label($status), match (static::value($status)) {
            'paid' => 'green',
            'partially_paid' => 'amber',
            'outstanding', 'confirmed' => 'blue',
            'cancelled' => 'red',
            default => 'stone',
        });
    }

    /** The status of an e-invoice submission. */
    public static function einvoice(mixed $status): string
    {
        return blank($status) ? '—' : static::tag(static::label($status), match (strtolower(static::value($status))) {
            'valid', 'validated', 'accepted' => 'green',
            'submitted', 'pending', 'processing' => 'amber',
            'invalid', 'rejected', 'cancelled', 'failed' => 'red',
            default => 'stone',
        });
    }
}
