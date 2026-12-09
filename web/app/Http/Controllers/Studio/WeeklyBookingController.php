<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Studio;
use App\Models\WeeklyBooking;
use App\Services\WeeklyBookings;
use App\Support\BookingException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Book every week (decision 54), from a class on the member's account. */
class WeeklyBookingController extends Controller
{
    public function store(Request $request, Studio $studio, Booking $booking, WeeklyBookings $weekly): RedirectResponse
    {
        abort_unless((int) $booking->user_id === (int) $request->user()->id, 404);
        try {
            ['booked' => $booked] = $weekly->start($booking->attendee, $booking->classSession->program, $request->user(), $booking);
        } catch (BookingException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', self::message($studio, $booking->attendee->first_name, $booking->classSession->program->title, $booked));
    }

    public function stop(Request $request, Studio $studio, WeeklyBooking $weeklyBooking, WeeklyBookings $weekly): RedirectResponse
    {
        abort_unless((int) $weeklyBooking->user_id === (int) $request->user()->id, 404);
        $weekly->stop($weeklyBooking, 'member', $request->user());

        return back()->with('success', "Stopped booking {$weeklyBooking->attendee->first_name} into {$weeklyBooking->program->title} every week. Classes already booked stay booked; cancel any you can’t make.");
    }

    /** @param  Collection<int, Booking>  $booked */
    public static function message(Studio $studio, string $name, string $title, $booked): string
    {
        $dates = $booked->sortBy(fn (Booking $b) => $b->classSession->starts_at)
            ->map(fn (Booking $b) => $studio->local($b->classSession->starts_at)->format('M j').($b->status === 'waitlisted' ? ' (waitlist)' : ''))->values()->all();
        $also = match (count($dates)) {
            0 => '',
            1 => " Also booked: {$dates[0]}.",
            default => ' Also booked: '.implode(', ', array_slice($dates, 0, -1)).' and '.end($dates).'.',
        };

        return "{$name} is booked into {$title} every week.{$also} We’ll keep booking a few weeks ahead while your membership covers it.";
    }
}
