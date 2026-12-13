<?php

namespace App\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** What's on sale for an event (decision 55): "Adult" $20, "Kid 10 & under" free. Each can have its own limit. */
#[Fillable(['studio_id', 'studio_event_id', 'name', 'description', 'price_cents', 'capacity', 'position'])]
class TicketType extends Model
{
    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'capacity' => 'integer', 'position' => 'integer'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(StudioEvent::class, 'studio_event_id');
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function priceLabel(string $currency): string
    {
        return $this->price_cents > 0 ? Money::format($this->price_cents, $currency) : 'Free';
    }
}
