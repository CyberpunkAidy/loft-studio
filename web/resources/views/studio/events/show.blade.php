@extends('layouts.studio')

@section('title', $event->name)

@section('content')
@php
    $where = implode(' · ', array_filter([$event->venue, $event->address]));
    $limit = fn ($left) => $left === null ? $event->max_per_order : min($left, $event->max_per_order);
@endphp
<div class="narrow" style="margin: 0 auto">
    <p class="small"><a href="{{ route('studio.events') }}">‹ Events</a></p>
    @unless ($event->published)
        <div class="alert alert-info">Only staff can see this page until the event is published.</div>
    @endunless
    <div class="card mb">
        <span class="badge badge-info">Event</span>
        <h1 style="margin:.4rem 0 .25rem">{{ $event->name }}</h1>
        <p class="muted" style="margin:0">{{ $event->whenLabel() }}</p>
        @if ($where)<p class="muted" style="margin:.2rem 0 0">{{ $where }}</p>@endif
        @if ($event->description)<p style="margin:.8rem 0 0; white-space:pre-line">{{ $event->description }}</p>@endif
        <div class="series-price">
            <div><strong>{{ $event->priceLabel() }}</strong></div>
            @if ($availability['open'] && $availability['left'] !== null && $availability['left'] <= 20)
                <span @class(['badge', 'badge-low' => $availability['left'] <= 10])>{{ $availability['left'] }} {{ $availability['left'] === 1 ? 'ticket' : 'tickets' }} left</span>
            @endif
        </div>
    </div>

    @if (! $availability['open'])
        <div class="alert alert-warning">{{ $availability['closed'] }}</div>
    @else
        <form method="post" action="{{ route('studio.events.buy', ['studioEvent' => $event]) }}" class="form">
            @csrf
            <h2>Tickets</h2>
            <div class="card card-flush">
                <div class="ticket-types">
                    @foreach ($availability['types'] as ['type' => $type, 'left' => $left])
                        <label @class(['ticket-type', 'disabled' => $left === 0])>
                            <span class="grow">
                                <strong>{{ $type->name }}</strong> <span class="muted">· {{ $type->priceLabel($studio->currency) }}</span>
                                @if ($type->description)<span class="small muted" style="display:block">{{ $type->description }}</span>@endif
                                @if ($left === 0)<span class="small muted" style="display:block">Sold out</span>@elseif ($left !== null && $left <= 10)<span class="small muted" style="display:block">{{ $left }} left</span>@endif
                            </span>
                            <input class="input ticket-qty" type="number" name="qty[{{ $type->id }}]" min="0" max="{{ $limit($left) }}" value="{{ old('qty.'.$type->id, $availability['types']->count() === 1 ? 1 : 0) }}" @disabled($left === 0) aria-label="How many {{ $type->name }} tickets">
                        </label>
                    @endforeach
                </div>
            </div>
            @error('qty')<small class="error-text">{{ $message }}</small>@enderror
            <div class="grid-2">
                <x-field name="name" label="Your name" :value="$me?->name" required maxlength="120" autocomplete="name" />
                <x-field name="email" label="Email" type="email" :value="$me?->email" required maxlength="190" autocomplete="email" hint="We’ll email your tickets here." />
            </div>
            <div class="actions">
                <button class="btn">Get tickets</button>
            </div>
            <p class="small muted" style="margin:0">Up to {{ $event->max_per_order }} tickets at a time. Paid tickets are paid on Stripe’s secure checkout page; no account needed.</p>
        </form>
    @endif
</div>
@endsection
