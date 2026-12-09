<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

/**
 * A plan staff sent a member to pay online (decision 52). The emailed link is signed and works
 * without signing in; it pays for this plan, for this member, until it's paid, cancelled or expires.
 */
#[Fillable(['studio_id', 'user_id', 'plan_id', 'requested_by', 'note', 'status', 'expires_at', 'paid_at', 'cancelled_at', 'entitlement_id'])]
class PaymentRequest extends Model
{
    /** How long the link works. */
    public const DAYS = 7;

    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    public function studio(): BelongsTo
    {
        return $this->belongsTo(Studio::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @param  Builder<PaymentRequest>  $query */
    public function scopeOpen(Builder $query): void
    {
        $query->where('status', 'open')->where('expires_at', '>', now());
    }

    public function isOpen(): bool
    {
        return $this->status === 'open' && $this->expires_at->isFuture();
    }

    /** open, paid, cancelled or expired */
    public function state(): string
    {
        return $this->status === 'open' && ! $this->expires_at->isFuture() ? 'expired' : $this->status;
    }

    public function stateLabel(): string
    {
        return ['open' => 'Waiting for payment', 'paid' => 'Paid', 'cancelled' => 'Cancelled', 'expired' => 'Expired'][$this->state()] ?? $this->status;
    }

    /** The emailed link: signed, no sign-in needed. */
    public function url(): string
    {
        return URL::signedRoute('studio.pay', ['studio' => $this->studio, 'paymentRequest' => $this]);
    }
}
