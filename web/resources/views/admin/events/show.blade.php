@extends('layouts.admin')

@section('title', $event->name)

@section('content')
@php $where = implode(' · ', array_filter([$event->venue, $event->address])); @endphp
<p class="small"><a href="{{ route('studio.admin.events.index') }}">‹ Events</a></p>
<div class="page-head">
    <div>
        <h1>{{ $event->name }}</h1>
        <p>{{ $event->whenLabel() }}@if ($where) · {{ $where }}@endif</p>
    </div>
    <div class="actions">
        <a class="btn btn-secondary btn-small" href="{{ route('studio.events.show', ['studioEvent' => $event]) }}">{{ $event->published ? 'View on site ↗' : 'Preview ↗' }}</a>
        <a class="btn btn-secondary btn-small" href="{{ route('studio.admin.events.edit', ['studioEvent' => $event]) }}">Edit</a>
    </div>
</div>

<div class="tags mb">
    @if (! $event->published)<span class="badge badge-muted">Draft: not on your site</span>@endif
    <span class="badge">{{ $stats['sold'] }} sold{{ $event->capacity ? ' of '.$event->capacity : '' }}</span>
    <span class="badge badge-muted">{{ $stats['in'] }} checked in</span>
    <span class="badge badge-muted">{{ \App\Support\Money::format($stats['revenue'], $studio->currency) }}</span>
    <span class="badge badge-muted">{{ $stats['online'] }} online · {{ $stats['sold'] - $stats['online'] }} at the door</span>
    @foreach ($availability['types'] as ['type' => $type, 'left' => $left])
        <span class="badge badge-muted">{{ $type->name }}: {{ $type->priceLabel($studio->currency) }}{{ $left !== null ? ' · '.$left.' left' : '' }}</span>
    @endforeach
</div>
@if ($event->published)
    <p class="small muted">Share this link to sell tickets: <a href="{{ route('studio.events.show', ['studioEvent' => $event]) }}">{{ route('studio.events.show', ['studioEvent' => $event]) }}</a></p>
@endif

<div class="split">
    <section class="stack">
        <div class="card">
            <form method="post" action="{{ route('studio.admin.events.check-in', ['studioEvent' => $event]) }}" class="row">
                @csrf
                <input class="input door-code" name="code" placeholder="Ticket code, like K7Q2-M9XD" aria-label="Ticket code" autocomplete="off" autocapitalize="characters" style="flex:1 1 14rem" autofocus>
                <button class="btn">Check in</button>
            </form>
        </div>

        <div>
            <div class="row" style="justify-content:space-between">
                <h2 style="margin:0">Door list</h2>
                <form method="get" action="{{ route('studio.admin.events.show', ['studioEvent' => $event]) }}" class="row">
                    <input class="input" name="q" value="{{ $q }}" placeholder="Name, email or code" aria-label="Search the door list">
                    <button class="btn btn-secondary btn-small">Search</button>
                    @if ($q !== '')<a class="small" href="{{ route('studio.admin.events.show', ['studioEvent' => $event]) }}">Clear</a>@endif
                </form>
            </div>
            @if ($purchases->isEmpty())
                <div class="card empty" style="margin-top:.75rem">{{ $q !== '' ? 'Nobody matches that.' : 'No tickets yet.' }}</div>
            @else
                <div class="card card-flush table-wrap" style="margin-top:.75rem">
                    <table class="table">
                        <thead><tr><th>Who</th><th>Tickets</th><th>Paid</th><th></th></tr></thead>
                        <tbody>
                        @foreach ($purchases as $p)
                            <tr @class(['is-cancelled' => $p->status === 'cancelled'])>
                                <td>
                                    @if ($p->user_id && $p->user)<a href="{{ route('studio.admin.members.show', ['member' => $p->user_id]) }}"><strong>{{ $p->buyer_name }}</strong></a>@else<strong>{{ $p->buyer_name }}</strong>@endif
                                    @if ($p->buyer_email)<div class="muted small">{{ $p->buyer_email }}</div>@endif
                                    @if ($p->status !== 'active')<span class="badge badge-muted">{{ $p->statusLabel() }}</span>@endif
                                    @if ($p->awaitsPhone())<a class="small" href="{{ route('studio.admin.events.purchases.pay', ['studioEvent' => $event, 'purchase' => $p]) }}">Show code to pay</a>@endif
                                </td>
                                <td>
                                    @foreach ($p->tickets as $t)
                                        <div class="row small" style="gap:.4rem">
                                            <span class="door-code">{{ $t->codeLabel() }}</span>
                                            <span class="muted">{{ $t->type_name }}</span>
                                            @if ($p->status === 'active')
                                                @if ($t->isCheckedIn())
                                                    <span class="badge">In {{ $studio->local($t->checked_in_at)->format('g:i') }}</span>
                                                    <form method="post" action="{{ route('studio.admin.events.tickets.undo', ['studioEvent' => $event, 'ticket' => $t]) }}" class="inline">@csrf<button class="link small">Undo</button></form>
                                                @else
                                                    <form method="post" action="{{ route('studio.admin.events.tickets.check-in', ['studioEvent' => $event, 'ticket' => $t]) }}" class="inline">@csrf<button class="btn btn-secondary btn-small">Check in</button></form>
                                                @endif
                                            @endif
                                        </div>
                                    @endforeach
                                </td>
                                <td class="small">{{ $p->total_cents ? \App\Support\Money::format($p->total_cents, $studio->currency) : 'Free' }}<div class="muted">{{ $p->source === 'staff' ? 'At the door' : 'Online' }}</div></td>
                                <td class="right" style="white-space:nowrap">
                                    @if ($p->status === 'active')
                                        <form method="post" action="{{ route('studio.admin.events.purchases.cancel', ['studioEvent' => $event, 'purchase' => $p]) }}" class="inline" data-confirm="Cancel {{ $p->buyer_name }}’s {{ $p->quantity }} {{ $p->quantity === 1 ? 'ticket' : 'tickets' }}? Refund them separately under Sales if you need to.">
                                            @csrf
                                            <button class="link link-danger small">Cancel</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    </section>

    <aside class="stack">
        <div class="card">
            <h2 style="margin-top:0">Sell at the door</h2>
            @if ($availability['types']->isEmpty())
                <p class="small muted" style="margin:0">Add ticket types first: <a href="{{ route('studio.admin.events.edit', ['studioEvent' => $event]) }}">edit the event</a>.</p>
            @elseif (! $availability['open'])
                <p class="small muted" style="margin:0">{{ $availability['closed'] }}</p>
            @else
                <form method="post" action="{{ route('studio.admin.events.sell', ['studioEvent' => $event]) }}" class="form">
                    @csrf
                    @foreach ($availability['types'] as ['type' => $type, 'left' => $left])
                        <label class="row" style="justify-content:space-between">
                            <span>{{ $type->name }} <span class="muted small">{{ $type->priceLabel($studio->currency) }}{{ $left !== null ? ' · '.$left.' left' : '' }}</span></span>
                            <input class="input ticket-qty" type="number" name="qty[{{ $type->id }}]" min="0" max="{{ $left ?? 500 }}" value="{{ old('qty.'.$type->id, 0) }}" @disabled($left === 0) aria-label="How many {{ $type->name }} tickets">
                        </label>
                    @endforeach
                    <div class="grid-2">
                        <x-select name="method" label="Paid by" :options="$methods" value="cash" />
                        <x-field name="amount" label="Amount (optional)" type="number" min="0" step="0.01" placeholder="Ticket prices" />
                    </div>
                    @isset($methods['phone'])<p class="small muted" style="margin:0">“On their phone” shows a code for them to scan and pay by card.</p>@endisset
                    <x-field name="name" label="Name (optional)" maxlength="120" />
                    <x-field name="email" label="Email (optional)" type="email" maxlength="190" hint="We’ll email them their tickets." />
                    <x-field name="note" label="Note (optional)" maxlength="190" placeholder="Receipt #, or why it’s free" />
                    <x-checkbox name="check_in" label="Check them in now" :checked="true" :hint="isset($methods['phone']) ? 'Paying on their phone: once they’ve paid.' : null" />
                    <button class="btn">Add tickets</button>
                </form>
            @endif
        </div>
    </aside>
</div>
@endsection
