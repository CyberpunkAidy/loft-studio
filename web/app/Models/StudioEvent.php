<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A show, showcase, recital or workshop people buy tickets for (decision 56): "Nutcracker in the
 * Air, Dec 20 at 4 PM, Sunset Cirque Studio". Anyone can buy, with or without an account. Called
 * StudioEvent because "Event" is Laravel's event facade.
 */
#[Fillable(['studio_id', 'name', 'starts_at', 'ends_at', 'venue', 'address', 'description', 'capacity', 'max_per_order', 'published', 'sales_open'])]
class StudioEvent extends Model
{
    /** Column defaults, so new instances match what the database would store. */
    protected $attributes = ['max_per_order' => 10, 'published' => false, 'sales_open' => true];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'capacity' => 'integer',
            'max_per_order' => 'integer',
            'published' => 'boolean',
            'sales_open' => 'boolean',
        ];
    }

    public function studio(): BelongsTo
    {
        return $this->belongsTo(Studio::class);
    }

    public function ticketTypes(): HasMany
    {
        return $this->hasMany(TicketType::class)->orderBy('position')->orderBy('id');
    }

    public function purchases(): HasMany
    {
        return $this->hasMany(TicketPurchase::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    /** Not over yet (see isOver). */
    public function scopeUpcoming(Builder $query): void
    {
        $query->where(fn ($q) => $q->where('ends_at', '>', now())
            ->orWhere(fn ($q) => $q->whereNull('ends_at')->where('starts_at', '>', now()->subHours(3))));
    }

    public function hasStarted(): bool
    {
        return $this->starts_at->isPast();
    }

    /** Over: past its end, or three hours after it started when it has no end time. */
    public function isOver(): bool
    {
        return ($this->ends_at ?? $this->starts_at->copy()->addHours(3))->isPast();
    }

    /** "Saturday, December 20 · 4:00 PM", or "· 4:00 – 6:00 PM" with an end time the same day. */
    public function whenLabel(): string
    {
        $studio = $this->studio;
        $start = $studio->local($this->starts_at);
        $label = $start->format('l, F j · g:i A');
        if ($this->ends_at) {
            $end = $studio->local($this->ends_at);
            $label = $end->isSameDay($start) ? $start->format('l, F j · g:i').' – '.$end->format('g:i A') : $label.' – '.$end->format('M j, g:i A');
        }

        return $label;
    }

    /** "$20", "$5 – $20", or "Free", from its ticket types. */
    public function priceLabel(): string
    {
        $prices = $this->ticketTypes->pluck('price_cents');
        if ($prices->isEmpty() || $prices->max() === 0) {
            return 'Free';
        }
        $min = Money::format((int) $prices->min(), $this->studio->currency);
        $max = Money::format((int) $prices->max(), $this->studio->currency);

        return $min === $max ? $min : ($prices->min() === 0 ? 'Free – '.$max : $min.' – '.$max);
    }
}
