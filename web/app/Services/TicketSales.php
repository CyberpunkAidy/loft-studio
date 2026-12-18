<?php

namespace App\Services;

use App\Mail\StudioMessage;
use App\Models\Order;
use App\Models\Studio;
use App\Models\StudioEvent;
use App\Models\Ticket;
use App\Models\TicketPurchase;
use App\Models\TicketType;
use App\Models\User;
use App\Services\Stripe\StripeClient;
use App\Services\Stripe\StripeException;
use App\Support\CheckoutException;
use App\Support\Money;
use App\Support\TicketException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Selling tickets to a studio's events (decision 56). Anyone can buy, signed in or not. Online, it
 * works like a series sign-up: a pending purchase holds the tickets and a pending order goes to
 * Stripe Checkout; paying makes both real, and a checkout that expires or fails lets the tickets go.
 * Free tickets are issued at once. Staff sell at the door (cash, card, comp) and check people in; a
 * buyer at the door can also pay by card on their own phone, by scanning a code (decision 57).
 */
class TicketSales
{
    /** How long an online purchase holds its tickets while the buyer pays. */
    public const HOLD_MINUTES = 30;

    /** The buyer's name on a door sale when staff don't give one. */
    public const WALK_UP = 'At the door';

    /** Letters and digits that can't be misread at the door (no 0/O, 1/I/L). */
    private const CODE_ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly Orders $orders,
        private readonly StripeClient $stripe,
        private readonly Messages $messages,
        private readonly DomainEvents $events,
    ) {}

    /**
     * What's on sale now: each ticket type with how many are left (null: no limit), the event's
     * tickets left, and why sales are closed if they are. Tickets someone is paying for count as
     * taken. Staff ($atDoor) can still sell once online sales have closed, until the event is over.
     *
     * @return array{types: Collection<int, array{type: TicketType, left: ?int}>, left: ?int, taken: int, open: bool, closed: ?string}
     */
    public function availability(StudioEvent $event, bool $atDoor = false): array
    {
        $taken = Ticket::where('tickets.studio_event_id', $event->id)
            ->join('ticket_purchases', 'ticket_purchases.id', '=', 'tickets.ticket_purchase_id')
            ->whereIn('ticket_purchases.status', ['pending', 'active'])
            ->selectRaw('tickets.ticket_type_id, count(*) as n')->groupBy('tickets.ticket_type_id')
            ->pluck('n', 'ticket_type_id')->map(fn ($n) => (int) $n);
        $total = (int) $taken->sum();
        $left = $event->capacity === null ? null : max(0, $event->capacity - $total);
        $types = $event->ticketTypes->map(function (TicketType $type) use ($taken, $left) {
            $own = $type->capacity === null ? null : max(0, $type->capacity - ($taken[$type->id] ?? 0));

            return ['type' => $type, 'left' => match (true) {
                $own === null => $left,
                $left === null => $own,
                default => min($own, $left),
            }];
        })->values();
        $soldOut = $left === 0 || ($types->isNotEmpty() && $types->every(fn ($t) => $t['left'] === 0));
        $closed = match (true) {
            $types->isEmpty() => 'Tickets aren’t on sale yet.',
            $event->isOver() => 'This event has ended.',
            $soldOut => 'Sold out.',
            $atDoor => null,
            ! $event->published || ! $event->sales_open => 'Ticket sales are closed.',
            $event->hasStarted() => 'Online ticket sales have closed. Ask the studio about tickets at the door.',
            default => null,
        };

        return ['types' => $types, 'left' => $left, 'taken' => $total, 'open' => $closed === null, 'closed' => $closed];
    }

    /**
     * Buy tickets online: $counts is ticket type ID => how many. Holds them and returns the purchase
     * with Stripe Checkout's URL to pay at; free tickets are issued at once (no URL). "__TOKEN__" in
     * either URL becomes the purchase's token, the buyer's private link to their tickets.
     *
     * @param  array<int|string, int|string|null>  $counts
     * @return array{purchase: TicketPurchase, url: ?string}
     *
     * @throws TicketException|CheckoutException|StripeException
     */
    public function checkout(StudioEvent $event, array $counts, string $name, string $email, ?User $user, string $successUrl, string $cancelUrl): array
    {
        $studio = $event->studio;
        if ($studio->isPaused()) {
            throw new CheckoutException($studio->name.' isn’t selling tickets right now. Please contact the studio.');
        }
        [$purchase, $order] = DB::transaction(function () use ($event, $counts, $name, $email, $user, $studio) {
            StudioEvent::whereKey($event->id)->lockForUpdate()->first(); // one buyer at a time takes the last tickets
            $lines = $this->lines($event, $counts, $this->availability($event));
            $total = $this->total($lines);
            if ($total > 0 && ! $studio->stripeReady()) {
                throw new CheckoutException('Online payments aren’t set up for this studio yet. Please contact the studio for tickets.');
            }
            $purchase = $this->createPurchase($event, $lines, ['user_id' => $user?->id, 'buyer_name' => $name, 'buyer_email' => $email, 'source' => 'web', 'total_cents' => $total]);
            $order = $total > 0 ? $this->orders->createPending($studio, [
                'user_id' => $user?->id,
                'channel' => 'online',
                'method' => 'stripe',
                'currency' => $studio->currency,
                'subtotal_cents' => $total,
                'total_cents' => $total,
            ], $this->items($purchase, $lines)) : null;

            return [$purchase, $order];
        });

        if (! $order) {
            $this->activate($purchase);

            return ['purchase' => $purchase->fresh(), 'url' => null];
        }
        try {
            $session = $this->stripe->createShopCheckout($studio, $user, $order->load('items'), str_replace('__TOKEN__', $purchase->token, $successUrl),
                str_replace('__TOKEN__', $purchase->token, $cancelUrl), self::HOLD_MINUTES, 'tickets', $email);
        } catch (Throwable $e) {
            $this->release($order, 'failed');
            throw $e;
        }
        $order->update(['stripe_checkout_session_id' => $session['id']]);

        return ['purchase' => $purchase, 'url' => $session['url']];
    }

    /**
     * Staff sell tickets at the door or the desk: paid by $method ($amountCents; null charges the
     * ticket prices) or free ("comp"). The buyer is emailed if staff give an address. $checkIn marks
     * them in at once, for people standing at the door.
     *
     * @param  array<int|string, int|string|null>  $counts
     *
     * @throws TicketException
     */
    public function sellAtDoor(StudioEvent $event, array $counts, User $staff, string $method, ?int $amountCents, ?string $name, ?string $email, ?string $note = null, bool $checkIn = false): TicketPurchase
    {
        $studio = $event->studio;
        $purchase = DB::transaction(function () use ($event, $counts, $staff, $method, $amountCents, $name, $email, $note, $studio) {
            StudioEvent::whereKey($event->id)->lockForUpdate()->first();
            $lines = $this->lines($event, $counts, $this->availability($event, atDoor: true), atDoor: true);
            $total = $method === 'comp' ? 0 : max(0, $amountCents ?? $this->total($lines));
            $purchase = $this->createPurchase($event, $lines, [
                'buyer_name' => filled($name) ? $name : self::WALK_UP,
                'buyer_email' => filled($email) ? $email : null,
                'source' => 'staff',
                'total_cents' => $total,
            ]);
            $this->orders->recordSale($studio, [
                'channel' => 'in_person',
                'method' => $method,
                'currency' => $studio->currency,
                'subtotal_cents' => $total,
                'total_cents' => $total,
                'recorded_by_user_id' => $staff->id,
                'note' => $note,
                'paid_at' => now(),
                'walk_in' => true,
            ], $this->items($purchase, $lines, $total));

            return $purchase;
        });
        $this->activate($purchase);
        if ($checkIn) {
            $this->checkInAll($purchase, $staff->id);
        }

        return $purchase->fresh();
    }

    /**
     * Staff sell tickets at the door to someone paying by card on their own phone (decision 57). Holds
     * the tickets and opens a Stripe Checkout, which the buyer reaches by scanning a code (payUrl).
     * Whatever hears from Stripe first settles it: staff's waiting page, the buyer coming back, the
     * webhook or the hourly sweep. $checkIn marks them in once they've paid.
     *
     * @param  array<int|string, int|string|null>  $counts
     *
     * @throws TicketException|CheckoutException|StripeException
     */
    public function sellByPhone(StudioEvent $event, array $counts, User $staff, ?int $amountCents, ?string $name, ?string $email, ?string $note = null, bool $checkIn = false): TicketPurchase
    {
        $studio = $event->studio;
        if (! $studio->stripeReady()) {
            throw new CheckoutException('Connect Stripe before taking card payments at the door.');
        }
        [$purchase, $order] = DB::transaction(function () use ($event, $counts, $staff, $amountCents, $name, $email, $note, $checkIn, $studio) {
            StudioEvent::whereKey($event->id)->lockForUpdate()->first();
            $lines = $this->lines($event, $counts, $this->availability($event, atDoor: true), atDoor: true);
            $total = $amountCents ?? $this->total($lines);
            if ($total < ReaderPayments::MINIMUM_CENTS) {
                throw new TicketException('Card payments must be at least '.Money::format(ReaderPayments::MINIMUM_CENTS, $studio->currency).'. For free tickets, choose “No charge (comp)”.');
            }
            $purchase = $this->createPurchase($event, $lines, [
                'buyer_name' => filled($name) ? $name : self::WALK_UP,
                'buyer_email' => filled($email) ? $email : null,
                'source' => 'staff',
                'total_cents' => $total,
                'check_in_when_paid' => $checkIn,
            ]);
            $order = $this->orders->createPending($studio, [
                'channel' => 'in_person',
                'method' => 'phone',
                'currency' => $studio->currency,
                'subtotal_cents' => $total,
                'total_cents' => $total,
                'recorded_by_user_id' => $staff->id,
                'note' => $note,
                'walk_in' => true,
            ], $this->items($purchase, $lines, $total));

            return [$purchase, $order];
        });
        try {
            $session = $this->stripe->createShopCheckout($studio, null, $order->load('items'), $purchase->url().'?session_id={CHECKOUT_SESSION_ID}',
                $purchase->url(), self::HOLD_MINUTES, 'tickets', $purchase->buyer_email, cardOnly: true);
        } catch (Throwable $e) {
            $this->release($order, 'failed');
            throw $e;
        }
        $order->update(['stripe_checkout_session_id' => $session['id']]);

        return $purchase;
    }

    /**
     * Where a sale being paid on the buyer's phone stands, asking Stripe. A paid one is settled here, once.
     *
     * @return 'paid'|'waiting'|'closed'
     *
     * @throws StripeException
     */
    public function settlePhone(TicketPurchase $purchase): string
    {
        return $this->settleSession($purchase, $this->sessionOf($purchase));
    }

    /**
     * Staff cancelled it before it was paid: close Stripe's page and let the tickets go. If the payment
     * went through at that moment, the sale stands instead.
     *
     * @return 'paid'|'waiting'|'closed'
     *
     * @throws StripeException
     */
    public function cancelPhone(TicketPurchase $purchase): string
    {
        $this->abandon($purchase);

        return $this->settlePhone($purchase->refresh());
    }

    /**
     * Stripe's payment page for tickets still to be paid for; null once they're paid, or let go.
     *
     * @throws StripeException
     */
    public function checkoutUrl(TicketPurchase $purchase): ?string
    {
        $cs = $this->sessionOf($purchase);

        return $this->settleSession($purchase, $cs) === 'waiting' ? ($cs['url'] ?? null) : null;
    }

    /** Paid, free, or sold by staff: the tickets are good. Records it and emails the buyer, once. */
    public function activate(TicketPurchase $purchase): void
    {
        $activated = DB::transaction(function () use ($purchase) {
            $locked = TicketPurchase::whereKey($purchase->id)->lockForUpdate()->first();
            if (! $locked || $locked->status !== 'pending') {
                return false;
            }
            $locked->update(['status' => 'active', 'purchased_at' => now()]);
            if ($locked->check_in_when_paid) {
                $this->checkInAll($locked, $this->orderOf($locked)?->recorded_by_user_id);
            }
            $purchase->setRawAttributes($locked->getAttributes(), true);
            $this->events->record('tickets.bought', $purchase->studio_id, [
                'event_id' => $purchase->studio_event_id,
                'event_name' => $purchase->event->name,
                'purchase_id' => $purchase->id,
                'quantity' => $purchase->quantity,
                'total_cents' => $purchase->total_cents,
                'source' => $purchase->source,
            ], $purchase->user_id);

            return true;
        });
        if ($activated) {
            $this->confirm($purchase);
        }
    }

    /**
     * Cancel tickets (staff, or their payment refunded or voided): they no longer get anyone in, and
     * the buyer is emailed ($notify false: not). Money back is a refund under Sales.
     */
    public function cancel(TicketPurchase $purchase, string $reason = 'staff', bool $notify = true): bool
    {
        $cancelled = DB::transaction(function () use ($purchase, $reason) {
            $locked = TicketPurchase::whereKey($purchase->id)->lockForUpdate()->first();
            if (! $locked || ! in_array($locked->status, ['pending', 'active'], true)) {
                return false;
            }
            $wasActive = $locked->status === 'active';
            $locked->update(['status' => 'cancelled', 'cancelled_at' => now()]);
            $purchase->setRawAttributes($locked->getAttributes(), true);
            $this->events->record('tickets.cancelled', $purchase->studio_id, [
                'event_id' => $purchase->studio_event_id,
                'event_name' => $purchase->event->name,
                'purchase_id' => $purchase->id,
                'quantity' => $purchase->quantity,
                'reason' => $reason,
            ], $purchase->user_id);

            return $wasActive ? 'active' : 'pending';
        });
        if ($cancelled === 'active' && $notify && $purchase->buyer_email) {
            $event = $purchase->event;
            $this->messages->emailAddress($purchase->buyer_email, $purchase->buyer_name, new StudioMessage($event->studio, 'Your tickets were cancelled',
                ["Your tickets to {$event->name} have been cancelled, so they won’t get anyone in at the door."],
                ['Event' => $event->name, 'When' => $event->whenLabel(), 'Tickets' => (string) $purchase->quantity],
                [$reason === 'refunded' ? 'Your payment was refunded.' : 'If that’s a surprise, just reply to this email.'],
                null, null, 'tickets_cancelled'), "tickets_cancelled:purchase:{$purchase->id}", $purchase->user_id);
        }

        return $cancelled !== false;
    }

    /** Check a ticket in at the door, once. False if it's not good (cancelled, unpaid) or already in. */
    public function checkIn(Ticket $ticket, User $staff): bool
    {
        if ($ticket->isCheckedIn() || ! $ticket->purchase?->isActive()) {
            return false;
        }

        return Ticket::whereKey($ticket->id)->whereNull('checked_in_at')->update(['checked_in_at' => now(), 'checked_in_by_user_id' => $staff->id]) === 1;
    }

    public function undoCheckIn(Ticket $ticket): void
    {
        $ticket->update(['checked_in_at' => null, 'checked_in_by_user_id' => null]);
    }

    /** The event's ticket with this code, however it was typed ("k7q2 m9xd", "K7Q2-M9XD"). */
    public function findByCode(StudioEvent $event, string $code): ?Ticket
    {
        $code = strtoupper(preg_replace('/[^a-z0-9]/i', '', $code) ?? '');

        return $code === '' ? null : $event->tickets()->with('purchase')->where('code', $code)->first();
    }

    /* ------------------------------------------------------------------ Online payment */

    /** Its Checkout Session completed (webhook, return page or sweep): paid, so issue the tickets, once. */
    public function fulfil(Studio $studio, array $cs): ?Order
    {
        $order = $this->orderFor($studio, $cs);
        if (! $order || ($cs['payment_status'] ?? '') !== 'paid') {
            return $order; // a delayed payment (bank debit) holds the tickets until it clears
        }
        $paid = $this->orders->markPaid($order, [
            'subtotal_cents' => (int) ($cs['amount_subtotal'] ?? $order->subtotal_cents),
            'discount_cents' => (int) ($cs['total_details']['amount_discount'] ?? 0),
            'tax_cents' => (int) ($cs['total_details']['amount_tax'] ?? 0),
            'total_cents' => (int) ($cs['amount_total'] ?? $order->total_cents),
            'stripe_checkout_session_id' => $cs['id'] ?? $order->stripe_checkout_session_id,
            'stripe_payment_intent_id' => is_array($cs['payment_intent'] ?? null) ? $cs['payment_intent']['id'] : ($cs['payment_intent'] ?? null),
        ]);
        if ($paid && ($purchase = $this->purchaseOf($order))) {
            $this->fillInBuyer($purchase, $cs['customer_details'] ?? null);
            $this->activate($purchase);
        }

        return $order->fresh();
    }

    /** A delayed payment failed: let the tickets go and tell the buyer, once. */
    public function failed(Studio $studio, array $cs): ?Order
    {
        $order = $this->orderFor($studio, $cs);
        if ($order && $this->release($order, 'failed') && ($purchase = $this->purchaseOf($order)) && $purchase->buyer_email) {
            $event = $purchase->event;
            $this->messages->emailAddress($purchase->buyer_email, $purchase->buyer_name, new StudioMessage($studio, 'Your payment didn’t go through',
                ["Your payment for tickets to {$event->name} didn’t go through, so you haven’t been charged and the tickets were let go."],
                ['Event' => $event->name, 'When' => $event->whenLabel()],
                ['You can buy them again with a card or another payment method, if there are still tickets left.'],
                route('studio.events.show', ['studio' => $studio, 'studioEvent' => $event]), 'Get tickets', 'checkout_failed'),
                "checkout_failed:order:{$order->id}", $purchase->user_id);
        }

        return $order;
    }

    /** Its Checkout Session expired unpaid: let the tickets go. */
    public function expired(Studio $studio, array $cs): ?Order
    {
        $order = $this->orderFor($studio, $cs);
        if ($order && ($cs['status'] ?? '') === 'expired') {
            $this->release($order, 'expired');
        }

        return $order;
    }

    /** The buyer came back from Checkout without paying: close the session, then let the tickets go. */
    public function abandon(TicketPurchase $purchase): void
    {
        if ($purchase->status !== 'pending') {
            return;
        }
        $order = $this->orderOf($purchase);
        if (! $order) {
            $this->releasePurchase($purchase);

            return;
        }
        if ($order->status !== 'pending') {
            return;
        }
        if ($order->stripe_checkout_session_id) {
            try {
                $cs = $this->stripe->expireCheckoutSession($order->studio, $order->stripe_checkout_session_id);
            } catch (StripeException) {
                try {
                    $cs = $this->stripe->retrieveCheckoutSession($order->studio, $order->stripe_checkout_session_id);
                } catch (StripeException) {
                    return; // the sweep settles it
                }
            }
            if (($cs['status'] ?? '') !== 'expired') {
                return; // it completed: the webhook issues the tickets
            }
        }
        $this->release($order, 'expired');
    }

    /** The order won't be paid: it's released, and so are the tickets it held. */
    public function release(Order $order, string $status): bool
    {
        if (! $this->orders->release($order, $status)) {
            return false;
        }
        if ($purchase = $this->purchaseOf($order)) {
            $this->releasePurchase($purchase);
        }

        return true;
    }

    /** Hourly: settle purchases whose Checkout should have finished, by asking Stripe (as series sign-ups do). */
    public function sweep(): int
    {
        $settled = 0;
        Order::with('studio')->where('status', 'pending') // bought online, or at the door on the buyer's phone
            ->whereHas('items', fn ($q) => $q->where('kind', 'tickets'))
            ->where('created_at', '<', now()->subMinutes(self::HOLD_MINUTES + 10))
            ->eachById(function (Order $order) use (&$settled) {
                if (! $order->stripe_checkout_session_id) {
                    $settled += (int) $this->release($order, 'failed');

                    return;
                }
                try {
                    $cs = $this->stripe->retrieveCheckoutSession($order->studio, $order->stripe_checkout_session_id, ['payment_intent']);
                } catch (StripeException $e) {
                    report($e);

                    return;
                }
                $complete = ($cs['status'] ?? '') === 'complete';
                $settled += (int) match (true) {
                    $complete && ($cs['payment_status'] ?? '') === 'paid' => $this->fulfil($order->studio, $cs)?->status === 'paid',
                    $complete && in_array($cs['payment_intent']['status'] ?? null, ['requires_payment_method', 'canceled'], true) => $this->failed($order->studio, $cs)?->status === 'failed',
                    ($cs['status'] ?? '') === 'expired',
                    ($cs['status'] ?? '') === 'open' && ($cs['expires_at'] ?? PHP_INT_MAX) < now()->getTimestamp() => $this->release($order, 'expired'),
                    default => false,
                };
            });

        return $settled;
    }

    /** The ticket order a Checkout Session is for, if it's this studio's. */
    public function orderFor(Studio $studio, array $cs): ?Order
    {
        $meta = $cs['metadata'] ?? [];
        if (($meta['loft_kind'] ?? null) !== 'tickets') {
            return null;
        }

        return Order::where('studio_id', $studio->id)->find((int) ($meta['loft_order_id'] ?? 0));
    }

    /** The order behind a purchase, if it was paid for (or is being paid for). */
    public function orderOf(TicketPurchase $purchase): ?Order
    {
        return Order::whereHas('items', fn ($q) => $q->where('ticket_purchase_id', $purchase->id))->latest('id')->first();
    }

    /* ------------------------------------------------------------------ Helpers */

    /** The Checkout Session a pending purchase is being paid with, from Stripe. */
    private function sessionOf(TicketPurchase $purchase): ?array
    {
        $order = $purchase->status === 'pending' ? $this->orderOf($purchase) : null;

        return $order?->stripe_checkout_session_id ? $this->stripe->retrieveCheckoutSession($order->studio, $order->stripe_checkout_session_id) : null;
    }

    /** @return 'paid'|'waiting'|'closed' */
    private function settleSession(TicketPurchase $purchase, ?array $cs): string
    {
        if ($cs) {
            match ($cs['status'] ?? '') {
                'complete' => $this->fulfil($purchase->studio, $cs),
                'expired' => $this->expired($purchase->studio, $cs),
                default => null,
            };
            $purchase->refresh();
        }

        return match ($purchase->status) {
            'active' => 'paid',
            'pending' => 'waiting',
            default => 'closed',
        };
    }

    /**
     * Someone who paid on their phone at the door typed their email (and a name) on Stripe's page: use
     * them where staff left those blank, so the door list says who it is and they get their tickets.
     */
    private function fillInBuyer(TicketPurchase $purchase, ?array $details): void
    {
        if ($purchase->source !== 'staff' || ! $details) {
            return;
        }
        $name = trim((string) ($details['name'] ?? ''));
        $email = trim((string) ($details['email'] ?? ''));
        $purchase->update(array_filter([
            'buyer_name' => $purchase->buyer_name === self::WALK_UP && $name !== '' ? Str::limit($name, 117) : null,
            'buyer_email' => ! $purchase->buyer_email && strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
        ]));
    }

    private function checkInAll(TicketPurchase $purchase, ?int $staffId): void
    {
        $purchase->tickets()->whereNull('checked_in_at')->update(['checked_in_at' => now(), 'checked_in_by_user_id' => $staffId]);
    }

    /**
     * The ticket types and quantities asked for, checked against what's left.
     *
     * @return list<array{type: TicketType, quantity: int}>
     *
     * @throws TicketException
     */
    private function lines(StudioEvent $event, array $counts, array $availability, bool $atDoor = false): array
    {
        if (! $availability['open']) {
            throw new TicketException($availability['closed']);
        }
        $lines = [];
        foreach ($availability['types'] as ['type' => $type, 'left' => $left]) {
            $quantity = max(0, (int) ($counts[$type->id] ?? 0));
            if ($quantity === 0) {
                continue;
            }
            if ($left !== null && $quantity > $left) {
                throw new TicketException($left === 0
                    ? "“{$type->name}” tickets are sold out."
                    : "Only {$left} “{$type->name}” ".($left === 1 ? 'ticket is' : 'tickets are').' left.');
            }
            $lines[] = ['type' => $type, 'quantity' => $quantity];
        }
        $quantity = array_sum(array_column($lines, 'quantity'));
        if ($quantity === 0) {
            throw new TicketException('Choose how many tickets you’d like.');
        }
        if (! $atDoor && $quantity > $event->max_per_order) {
            throw new TicketException("You can buy up to {$event->max_per_order} tickets at a time.");
        }
        if ($availability['left'] !== null && $quantity > $availability['left']) {
            throw new TicketException("Only {$availability['left']} ".($availability['left'] === 1 ? 'ticket is' : 'tickets are').' left.');
        }

        return $lines;
    }

    /** @param  list<array{type: TicketType, quantity: int}>  $lines */
    private function total(array $lines): int
    {
        return array_sum(array_map(fn ($l) => $l['type']->price_cents * $l['quantity'], $lines));
    }

    /** The purchase, pending, with a ticket (and its door code) for each person. */
    private function createPurchase(StudioEvent $event, array $lines, array $attributes): TicketPurchase
    {
        $purchase = TicketPurchase::create($attributes + [
            'studio_id' => $event->studio_id,
            'studio_event_id' => $event->id,
            'status' => 'pending',
            'quantity' => array_sum(array_column($lines, 'quantity')),
            'token' => Str::random(40),
        ]);
        foreach ($lines as ['type' => $type, 'quantity' => $quantity]) {
            for ($i = 0; $i < $quantity; $i++) {
                $purchase->tickets()->create([
                    'studio_id' => $event->studio_id,
                    'studio_event_id' => $event->id,
                    'ticket_type_id' => $type->id,
                    'type_name' => $type->name,
                    'price_cents' => $type->price_cents,
                    'code' => $this->newCode(),
                ]);
            }
        }

        return $purchase;
    }

    /**
     * The order lines: "Spring Showcase · Adult", one per ticket type. A door sale at a price
     * staff set ($total) is one line for the lot.
     */
    private function items(TicketPurchase $purchase, array $lines, ?int $total = null): array
    {
        $name = $purchase->event->name;
        if ($total !== null && $total !== $this->total($lines)) {
            return [[
                'kind' => 'tickets',
                'ticket_purchase_id' => $purchase->id,
                'description' => "{$name} · ".implode(', ', array_map(fn ($l) => "{$l['quantity']} × {$l['type']->name}", $lines)),
                'quantity' => 1,
                'unit_price_cents' => $total,
                'total_cents' => $total,
            ]];
        }

        return array_map(fn ($l) => [
            'kind' => 'tickets',
            'ticket_purchase_id' => $purchase->id,
            'description' => "{$name} · {$l['type']->name}",
            'quantity' => $l['quantity'],
            'unit_price_cents' => $l['type']->price_cents,
            'total_cents' => $l['type']->price_cents * $l['quantity'],
        ], $lines);
    }

    private function newCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (Ticket::where('code', $code)->exists());

        return $code;
    }

    private function releasePurchase(TicketPurchase $purchase): void
    {
        TicketPurchase::whereKey($purchase->id)->where('status', 'pending')->update(['status' => 'released']);
    }

    private function purchaseOf(Order $order): ?TicketPurchase
    {
        return $order->items()->whereNotNull('ticket_purchase_id')->first()?->ticketPurchase;
    }

    /** "Your tickets": the event, when and where, each ticket's door code, and the link to them. */
    private function confirm(TicketPurchase $purchase): void
    {
        if (! $purchase->buyer_email) {
            return;
        }
        $event = $purchase->event;
        $studio = $event->studio;
        $tickets = $purchase->tickets()->get();
        $details = array_filter([
            'Event' => $event->name,
            'When' => $event->whenLabel(),
            'Where' => trim(implode(', ', array_filter([$event->venue, $event->address]))) ?: null,
            'Tickets' => $purchase->ticketsLabel(),
            'Paid' => $purchase->total_cents > 0 ? Money::format($purchase->total_cents, $studio->currency) : null,
            'Door codes' => $tickets->map(fn (Ticket $t) => $t->codeLabel())->implode(', '),
        ]);
        $this->messages->emailAddress($purchase->buyer_email, $purchase->buyer_name, new StudioMessage($studio, 'Your tickets to '.$event->name,
            [$tickets->every(fn (Ticket $t) => $t->isCheckedIn()) ? 'Thanks for coming! You’re checked in, and these are your tickets.' : 'You’re all set! Show this email or your tickets page at the door.'], $details,
            ['Plans changed? Just reply to this email.'],
            $purchase->url(), 'View your tickets', 'tickets'), "tickets:purchase:{$purchase->id}", $purchase->user_id);
    }
}
