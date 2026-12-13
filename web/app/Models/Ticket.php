<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person's way in to an event (decision 55), with a code staff check at the door. */
#[Fillable(['studio_id', 'studio_event_id', 'ticket_purchase_id', 'ticket_type_id', 'type_name', 'price_cents', 'code', 'checked_in_at', 'checked_in_by_user_id'])]
class Ticket extends Model
{
    protected function casts(): array
    {
        return ['price_cents' => 'integer', 'checked_in_at' => 'datetime'];
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(StudioEvent::class, 'studio_event_id');
    }

    public function purchase(): BelongsTo
    {
        return $this->belongsTo(TicketPurchase::class, 'ticket_purchase_id');
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(TicketType::class, 'ticket_type_id');
    }

    public function isCheckedIn(): bool
    {
        return $this->checked_in_at !== null;
    }

    /** "K7Q2-M9XD", easier to read out at the door. */
    public function codeLabel(): string
    {
        return substr($this->code, 0, 4).'-'.substr($this->code, 4);
    }
}
