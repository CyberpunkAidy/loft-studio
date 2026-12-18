<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\Studio;
use App\Models\StudioEvent;
use App\Services\Stripe\StripeClient;
use App\Services\Stripe\StripeException;
use App\Services\TicketSales;
use App\Support\CheckoutException;
use App\Support\TicketException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * A studio's events and their tickets (decision 56): anyone can buy, signed in or not. Paid tickets
 * go through Stripe Checkout; the buyer lands on their tickets page, a private link that's also in
 * their email.
 */
class EventController extends Controller
{
    public function index(Studio $studio, TicketSales $sales): View
    {
        $events = $studio->studioEvents()->with('ticketTypes')->where('published', true)->upcoming()->orderBy('starts_at')->get();

        return view('studio.events.index', ['events' => $events, 'availability' => $events->mapWithKeys(fn (StudioEvent $e) => [$e->id => $sales->availability($e)])]);
    }

    public function show(Request $request, Studio $studio, StudioEvent $studioEvent, TicketSales $sales): View
    {
        abort_unless($studioEvent->published || $request->user()?->hasRoleIn($studio, 'admin'), 404);
        if ($request->filled('cancelled')) {
            // Back from Checkout without paying: let go of the tickets it held.
            $pending = $studio->ticketPurchases()->where('studio_event_id', $studioEvent->id)->where('status', 'pending')
                ->where('token', (string) $request->query('cancelled'))->first();
            if ($pending) {
                $sales->abandon($pending);
            }
        }

        return view('studio.events.show', ['event' => $studioEvent->load('ticketTypes'), 'availability' => $sales->availability($studioEvent), 'me' => $request->user()]);
    }

    public function buy(Request $request, Studio $studio, StudioEvent $studioEvent, TicketSales $sales): RedirectResponse
    {
        abort_unless($studioEvent->published, 404);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'qty' => ['required', 'array'],
            'qty.*' => ['nullable', 'integer', 'min:0', 'max:100'],
        ], ['qty.required' => 'Choose how many tickets you’d like.']);
        $back = route('studio.events.show', ['studioEvent' => $studioEvent], false);
        $paid = $studioEvent->ticketTypes->contains(fn ($type) => $type->price_cents > 0 && (int) ($data['qty'][$type->id] ?? 0) > 0);
        if ($studio->isDemo() && $paid) {
            return redirect($back)->withInput()->with('warning', 'Payments are switched off in the demo, so buying paid tickets stops here. Free tickets work, and staff can sell tickets at the door from Admin → Events.');
        }

        try {
            ['purchase' => $purchase, 'url' => $url] = $sales->checkout($studioEvent, $data['qty'], trim($data['name']), trim($data['email']), $request->user(),
                route('studio.tickets.show', ['token' => '__TOKEN__']).'?session_id={CHECKOUT_SESSION_ID}',
                route('studio.events.show', ['studioEvent' => $studioEvent]).'?cancelled=__TOKEN__');
        } catch (TicketException|CheckoutException $e) {
            return redirect($back)->withInput()->with('error', $e->getMessage());
        } catch (StripeException $e) {
            report($e);

            return redirect($back)->withInput()->with('error', 'We couldn’t start checkout: '.$e->getMessage());
        }

        $done = $studio->isDemo() // a demo emails nobody
            ? 'You’re all set! Demo studios don’t send email, so your tickets are only on this page.'
            : 'You’re all set! We’ve emailed your tickets to '.$purchase->buyer_email.'.';

        return $url ? redirect()->away($url) : redirect($purchase->url())->with('success', $done);
    }

    /** The buyer's tickets: a private link, no sign-in needed. Back from Checkout, settle it now rather than wait for the webhook. */
    public function tickets(Request $request, Studio $studio, string $token, StripeClient $stripe, TicketSales $sales): View
    {
        $purchase = $studio->ticketPurchases()->where('token', $token)->firstOrFail();
        $id = (string) $request->query('session_id', '');
        if (str_starts_with($id, 'cs_') && $purchase->status === 'pending') {
            try {
                $cs = $stripe->retrieveCheckoutSession($studio, $id);
                $order = $sales->orderFor($studio, $cs);
                if ($order && $order->is($sales->orderOf($purchase))) {
                    $sales->fulfil($studio, $cs);
                }
            } catch (StripeException $e) {
                report($e);
            }
            $purchase->refresh();
        }

        return view('studio.events.tickets', ['purchase' => $purchase->load('tickets'), 'event' => $purchase->event]);
    }

    /** The code staff show at the door (decision 57): on to Stripe's payment page, or the tickets if it's already settled. */
    public function pay(Studio $studio, string $token, TicketSales $sales): RedirectResponse
    {
        $purchase = $studio->ticketPurchases()->where('token', $token)->firstOrFail();
        try {
            $url = $sales->checkoutUrl($purchase);
        } catch (StripeException $e) {
            report($e);

            return redirect($purchase->url())->with('error', 'We couldn’t open the payment page. Please try again.');
        }

        return $url ? redirect()->away($url) : redirect($purchase->url());
    }
}
