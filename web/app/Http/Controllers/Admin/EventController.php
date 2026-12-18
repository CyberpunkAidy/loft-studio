<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Studio;
use App\Models\StudioEvent;
use App\Models\Ticket;
use App\Models\TicketPurchase;
use App\Models\TicketType;
use App\Services\CheckInCodes;
use App\Services\Stripe\StripeException;
use App\Services\TicketSales;
use App\Support\CheckoutException;
use App\Support\Money;
use App\Support\TicketException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Events with tickets (decision 56): shows, showcases and recitals. Staff set them up with their
 * ticket types, see who's coming, sell tickets at the door (or comp them), check people in by code
 * or from the list, and cancel tickets. Someone at the door can pay by card on their own phone: staff
 * show them a code to scan, on a page that waits for the payment (decision 57).
 */
class EventController extends Controller
{
    public function index(Studio $studio, TicketSales $sales): View
    {
        $events = $studio->studioEvents()->with('ticketTypes')
            ->where('starts_at', '>=', now()->subDays(60))->orderBy('starts_at')->get();
        $revenue = TicketPurchase::whereIn('studio_event_id', $events->pluck('id'))->where('status', 'active')
            ->selectRaw('studio_event_id, sum(total_cents) as cents')->groupBy('studio_event_id')->pluck('cents', 'studio_event_id');

        return view('admin.events.index', [
            'events' => $events,
            'availability' => $events->mapWithKeys(fn (StudioEvent $e) => [$e->id => $sales->availability($e)]),
            'revenue' => $revenue,
        ]);
    }

    public function create(): View
    {
        return view('admin.events.form', ['event' => new StudioEvent, 'types' => collect([new TicketType(['name' => 'General admission'])])]);
    }

    public function store(Request $request, Studio $studio): RedirectResponse
    {
        [$attributes, $types] = $this->validated($request, $studio);
        $event = DB::transaction(function () use ($studio, $attributes, $types) {
            $event = $studio->studioEvents()->create($attributes);
            $this->saveTypes($event, $types);

            return $event;
        });

        return redirect()->route('studio.admin.events.show', ['studioEvent' => $event])
            ->with('success', $event->published ? 'Event created and on your site.' : 'Event created. Publish it when you’re ready to sell tickets.');
    }

    public function show(Request $request, Studio $studio, StudioEvent $studioEvent, TicketSales $sales): View
    {
        $purchases = $studioEvent->purchases()->with(['tickets', 'user'])->whereIn('status', ['active', 'pending', 'cancelled'])
            ->orderByRaw("case status when 'active' then 1 when 'pending' then 2 else 3 end")->orderBy('buyer_name')->orderBy('id')->get();
        $active = $purchases->where('status', 'active');
        $q = trim((string) $request->query('q', ''));
        if ($q !== '') {
            $needle = mb_strtolower($q);
            $code = strtoupper(preg_replace('/[^a-z0-9]/i', '', $q) ?? '');
            $purchases = $purchases->filter(fn (TicketPurchase $p) => str_contains(mb_strtolower($p->buyer_name.' '.$p->buyer_email), $needle)
                || ($code !== '' && $p->tickets->contains(fn (Ticket $t) => str_contains($t->code, $code))))->values();
        }

        return view('admin.events.show', [
            'event' => $studioEvent->load('ticketTypes'),
            'availability' => $sales->availability($studioEvent, atDoor: true),
            'purchases' => $purchases,
            'q' => $q,
            'stats' => [
                'sold' => (int) $active->sum('quantity'),
                'in' => $active->sum(fn (TicketPurchase $p) => $p->tickets->whereNotNull('checked_in_at')->count()),
                'revenue' => (int) $active->sum('total_cents'),
                'online' => (int) $active->where('source', 'web')->sum('quantity'),
            ],
            'methods' => $this->doorMethods($studio),
        ]);
    }

    public function edit(Studio $studio, StudioEvent $studioEvent): View
    {
        return view('admin.events.form', ['event' => $studioEvent, 'types' => $studioEvent->ticketTypes]);
    }

    public function update(Request $request, Studio $studio, StudioEvent $studioEvent): RedirectResponse
    {
        [$attributes, $types] = $this->validated($request, $studio, $studioEvent);
        DB::transaction(function () use ($studioEvent, $attributes, $types) {
            $studioEvent->update($attributes);
            $this->saveTypes($studioEvent, $types);
        });

        return redirect()->route('studio.admin.events.show', ['studioEvent' => $studioEvent])->with('success', 'Saved.');
    }

    /** Sell tickets at the door or the desk, or give them free. */
    public function sell(Request $request, Studio $studio, StudioEvent $studioEvent, TicketSales $sales): RedirectResponse
    {
        $data = $request->validate([
            'qty' => ['required', 'array'],
            'qty.*' => ['nullable', 'integer', 'min:0', 'max:500'],
            'method' => ['required', Rule::in(array_keys($this->doorMethods($studio)))],
            'amount' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:190'],
            'note' => ['nullable', 'string', 'max:190'],
        ]);
        $amount = isset($data['amount']) ? (int) round(100 * (float) $data['amount']) : null;
        $buyer = [$data['name'] ?? null, $data['email'] ?? null, $data['note'] ?? null, $request->boolean('check_in')];
        try {
            if ($data['method'] === 'phone') {
                $purchase = $sales->sellByPhone($studioEvent, $data['qty'], $request->user(), $amount, ...$buyer);

                return redirect()->route('studio.admin.events.purchases.pay', ['studioEvent' => $studioEvent, 'purchase' => $purchase]);
            }
            $purchase = $sales->sellAtDoor($studioEvent, $data['qty'], $request->user(), $data['method'], $amount, ...$buyer);
        } catch (TicketException|CheckoutException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (StripeException $e) {
            report($e);

            return back()->withInput()->with('error', 'Stripe couldn’t start the payment: '.$e->getMessage());
        }

        $emailed = $purchase->buyer_email && ! $studio->isDemo(); // a demo emails nobody

        return redirect()->route('studio.admin.events.show', ['studioEvent' => $studioEvent])->with('success',
            "{$purchase->quantity} ".($purchase->quantity === 1 ? 'ticket' : 'tickets').' added'.($request->boolean('check_in') ? ' and checked in' : '').($emailed ? ', and emailed.' : '.'));
    }

    /** The code to scan to pay. Asks Stripe each time it loads, and reloads itself until they've paid. */
    public function phone(Studio $studio, StudioEvent $studioEvent, TicketPurchase $purchase, TicketSales $sales, CheckInCodes $codes): View|RedirectResponse
    {
        $this->abortUnlessByPhone($purchase, $sales);
        $error = null;
        try {
            $state = $sales->settlePhone($purchase);
        } catch (StripeException $e) {
            report($e);
            [$state, $error] = ['waiting', 'Couldn’t reach Stripe just now: '.$e->getMessage()];
        }

        return $state === 'waiting' ? view('admin.events.phone', [
            'event' => $studioEvent,
            'purchase' => $purchase->load('tickets'),
            'svg' => $codes->svg($purchase->payUrl()),
            'heldUntil' => $purchase->created_at->copy()->addMinutes(TicketSales::HOLD_MINUTES),
            'error' => $error,
        ]) : $this->phoneDone($studio, $studioEvent, $purchase, $state);
    }

    /** They changed their mind, or are paying another way: let the tickets go, unless they've just paid. */
    public function cancelPhone(Studio $studio, StudioEvent $studioEvent, TicketPurchase $purchase, TicketSales $sales): RedirectResponse
    {
        $this->abortUnlessByPhone($purchase, $sales);
        try {
            $state = $sales->cancelPhone($purchase);
        } catch (StripeException $e) {
            report($e);

            return back()->with('error', 'Couldn’t cancel it: '.$e->getMessage());
        }

        return $state === 'waiting'
            ? back()->with('error', 'The payment couldn’t be cancelled yet. Wait a moment and try again.')
            : $this->phoneDone($studio, $studioEvent, $purchase, $state);
    }

    /** Check in by the code on someone's ticket. */
    public function checkInCode(Request $request, Studio $studio, StudioEvent $studioEvent, TicketSales $sales): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $ticket = $sales->findByCode($studioEvent, $data['code']);
        $back = redirect()->route('studio.admin.events.show', ['studioEvent' => $studioEvent]);

        return match (true) {
            ! $ticket => $back->with('error', 'No ticket to this event has that code.'),
            ! $ticket->purchase->isActive() => $back->with('error', "That ticket isn’t good: it’s {$ticket->purchase->statusLabel()} ({$ticket->purchase->buyer_name})."),
            $ticket->isCheckedIn() => $back->with('warning', "Already checked in at {$studio->local($ticket->checked_in_at)->format('g:i A')}: {$ticket->type_name} for {$ticket->purchase->buyer_name}."),
            default => $sales->checkIn($ticket, $request->user())
                ? $back->with('success', "Checked in: {$ticket->type_name} for {$ticket->purchase->buyer_name}.")
                : $back->with('warning', 'That ticket was just checked in.'),
        };
    }

    public function checkIn(Request $request, Studio $studio, StudioEvent $studioEvent, Ticket $ticket, TicketSales $sales): RedirectResponse
    {
        $done = $sales->checkIn($ticket, $request->user());

        return back()->with($done ? 'success' : 'warning', $done ? "Checked in: {$ticket->type_name} for {$ticket->purchase->buyer_name}." : 'That ticket can’t be checked in.');
    }

    public function undoCheckIn(Studio $studio, StudioEvent $studioEvent, Ticket $ticket, TicketSales $sales): RedirectResponse
    {
        $sales->undoCheckIn($ticket);

        return back()->with('success', 'Check-in undone.');
    }

    /** Cancel someone's tickets. Money back is a refund under Sales, which cancels them too. */
    public function cancel(Studio $studio, StudioEvent $studioEvent, TicketPurchase $purchase, TicketSales $sales): RedirectResponse
    {
        // Only tickets that were issued get a cancellation email, and a demo emails nobody.
        $emailed = $purchase->isActive() && $purchase->buyer_email && ! $studio->isDemo();
        $sales->cancel($purchase, 'staff');

        return back()->with('success', "{$purchase->buyer_name}’s tickets are cancelled".($emailed ? ' and they’ve been emailed' : '')
            .'. To give money back, refund the payment under Sales.');
    }

    /** Ways to pay at the door: as anywhere in person, and by card on their own phone once Stripe is connected. */
    private function doorMethods(Studio $studio): array
    {
        return ($studio->stripeReady() && ! $studio->isDemo() ? ['phone' => 'Card, on their phone (scan a code)'] : []) + Payment::METHODS;
    }

    private function abortUnlessByPhone(TicketPurchase $purchase, TicketSales $sales): void
    {
        abort_unless($sales->orderOf($purchase)?->method === 'phone', 404);
    }

    /** Back to the door, saying whether they paid. */
    private function phoneDone(Studio $studio, StudioEvent $event, TicketPurchase $purchase, string $state): RedirectResponse
    {
        $back = redirect()->route('studio.admin.events.show', ['studioEvent' => $event]);
        if ($state !== 'paid') {
            return $back->with('warning', $purchase->status === 'cancelled' // paid, then refunded or cancelled
                ? 'Those tickets have been cancelled.'
                : 'That sale was closed without a payment. Nothing was charged, and the tickets were let go.');
        }
        $from = $purchase->buyer_name === TicketSales::WALK_UP ? '' : ' from '.$purchase->buyer_name;
        $in = $purchase->tickets()->whereNull('checked_in_at')->doesntExist();

        return $back->with('success', 'Paid by phone: '.Money::format($purchase->total_cents, $studio->currency).$from.' for '
            .$purchase->quantity.' '.($purchase->quantity === 1 ? 'ticket' : 'tickets').($in ? ', checked in.' : '.'));
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} the event's attributes and its ticket types
     */
    private function validated(Request $request, Studio $studio, ?StudioEvent $event = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'date' => ['required', 'date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'venue' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:190'],
            'description' => ['nullable', 'string', 'max:5000'],
            'capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'max_per_order' => ['required', 'integer', 'min:1', 'max:100'],
            'types' => ['nullable', 'array'],
            'types.*.id' => ['nullable', 'integer'],
            'types.*.name' => ['nullable', 'string', 'max:80'],
            'types.*.description' => ['nullable', 'string', 'max:160'],
            'types.*.price' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'types.*.capacity' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ], [], ['types.*.name' => 'ticket name', 'types.*.price' => 'price', 'types.*.capacity' => 'limit']);

        $types = [];
        $errors = [];
        $existing = $event ? $event->ticketTypes()->pluck('id')->all() : [];
        foreach (array_values($data['types'] ?? []) as $i => $row) {
            $id = isset($row['id']) ? (int) $row['id'] : null;
            if ($id && ! in_array($id, $existing, true)) {
                continue; // not this event's
            }
            $remove = ! empty($request->input("types.{$i}.remove"));
            if (! $id && blank($row['name'] ?? null)) {
                continue; // an empty row
            }
            if (! $remove && blank($row['name'] ?? null)) {
                $errors["types.{$i}.name"] = 'Give this ticket a name, or tick Remove.';
            }
            if (! $remove && ! isset($row['price'])) {
                $errors["types.{$i}.price"] = 'Give this ticket a price (0 for free).';
            }
            $types[] = [
                'id' => $id,
                'remove' => $remove,
                'name' => trim((string) ($row['name'] ?? '')),
                'description' => filled($row['description'] ?? null) ? trim($row['description']) : null,
                'price_cents' => (int) round(100 * (float) ($row['price'] ?? 0)),
                'capacity' => isset($row['capacity']) ? (int) $row['capacity'] : null,
                'position' => $i,
            ];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        $starts = $studio->parseLocal($data['date'].' '.$data['start_time']);
        $ends = filled($data['end_time'] ?? null) ? $studio->parseLocal($data['date'].' '.$data['end_time']) : null;
        if ($ends && $ends->lte($starts)) {
            $ends->addDay(); // ends after midnight
        }

        return [[
            'name' => $data['name'],
            'starts_at' => $starts,
            'ends_at' => $ends,
            'venue' => $data['venue'] ?? null,
            'address' => $data['address'] ?? null,
            'description' => $data['description'] ?? null,
            'capacity' => $data['capacity'] ?? null,
            'max_per_order' => (int) $data['max_per_order'],
            'published' => $request->boolean('published'),
            'sales_open' => $request->boolean('sales_open'),
        ], $types];
    }

    /**
     * Add, change and remove ticket types. One people have bought can't be removed (their tickets
     * would lose it): set its limit instead.
     *
     * @param  list<array<string, mixed>>  $types
     */
    private function saveTypes(StudioEvent $event, array $types): void
    {
        foreach ($types as $row) {
            $type = $row['id'] ? $event->ticketTypes()->find($row['id']) : null;
            if ($row['remove']) {
                if ($type && $type->tickets()->whereHas('purchase', fn ($q) => $q->whereIn('status', ['pending', 'active']))->exists()) {
                    throw ValidationException::withMessages(["types.{$row['position']}.remove" => "People have bought “{$type->name}” tickets, so it can’t be removed. To stop selling it, set its limit to the number sold."]);
                }
                $type?->delete();

                continue;
            }
            $attributes = ['name' => $row['name'], 'description' => $row['description'], 'price_cents' => $row['price_cents'], 'capacity' => $row['capacity'], 'position' => $row['position']];
            $type ? $type->update($attributes) : $event->ticketTypes()->create($attributes + ['studio_id' => $event->studio_id]);
        }
    }
}
