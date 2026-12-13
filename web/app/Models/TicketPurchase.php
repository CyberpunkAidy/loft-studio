<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One buyer's tickets to an event (decision 55). "pending" holds them while the buyer pays;
 * "active" once paid, free, or sold by staff; "cancelled" (staff, or refunded) or "released" (the
 * payment never came) after. The buyer may have no account: their token is their private link.
 */
#[Fillable(['studio_id', 'studio_event_id', 'user_id', 'buyer_name', 'buyer_email', 'status', 'source', 'quantity', 'total_cents', 'token', 'purchased_at', 'cancelled_at'])]
class TicketPurchase extends Model
{
    public const STATUS_LABELS = ['pending' => 'Paying', 'active' => 'Confirmed', 'cancelled' => 'Cancelled', 'released' => 'Didn’t pay'];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'total_cents' => 'integer',
            'purchased_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function studio(): BelongsTo
    {
        return $this->belongsTo(Studio::class);
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(StudioEvent::class, 'studio_event_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class)->orderBy('id');
    }

    /** The order lines that paid for it. */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    /** The buyer's private page with their tickets: no sign-in needed. */
    public function url(): string
    {
        return route('studio.tickets.show', ['studio' => $this->studio, 'token' => $this->token]);
    }
}
