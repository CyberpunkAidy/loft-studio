<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Book every week (decision 54): one person in one weekly class. Loft books the weeks ahead
 * (WeeklyBookings::WEEKS) whenever a membership covers them, until it's stopped.
 */
#[Fillable(['studio_id', 'program_id', 'attendee_id', 'user_id', 'apparatus_id', 'online', 'stopped_at', 'stopped_reason'])]
class WeeklyBooking extends Model
{
    protected $attributes = ['online' => false];

    protected function casts(): array
    {
        return ['online' => 'boolean', 'stopped_at' => 'datetime'];
    }

    public function studio(): BelongsTo
    {
        return $this->belongsTo(Studio::class);
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function attendee(): BelongsTo
    {
        return $this->belongsTo(Attendee::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function apparatus(): BelongsTo
    {
        return $this->belongsTo(Apparatus::class);
    }

    /** @param  Builder<WeeklyBooking>  $query */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('stopped_at');
    }

    public function isActive(): bool
    {
        return $this->stopped_at === null;
    }

    /** "Tuesdays at 4:00 PM" */
    public function whenLabel(): string
    {
        $program = $this->program;
        $day = Program::WEEKDAYS[$program->weekday] ?? 'Every week';
        $time = $program->start_time ? \DateTime::createFromFormat('H:i', substr($program->start_time, 0, 5)) : false;

        return $day.'s'.($time ? ' at '.$time->format('g:i A') : '');
    }
}
