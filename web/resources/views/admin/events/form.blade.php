@extends('layouts.admin')

@section('title', $event->exists ? 'Edit '.$event->name : 'New event')

@section('content')
@php
    $local = $event->starts_at ? $studio->local($event->starts_at) : null;
    $rows = $types->values();
    for ($i = 0; $i < 3; $i++) { $rows->push(new \App\Models\TicketType); }
    $money = fn ($cents) => $cents === null ? null : number_format($cents / 100, 2, '.', '');
@endphp
<p class="small"><a href="{{ $event->exists ? route('studio.admin.events.show', ['studioEvent' => $event]) : route('studio.admin.events.index') }}">‹ {{ $event->exists ? $event->name : 'Events' }}</a></p>
<div class="page-head"><h1>{{ $event->exists ? 'Edit '.$event->name : 'New event' }}</h1></div>

<form method="post" action="{{ $event->exists ? route('studio.admin.events.update', ['studioEvent' => $event]) : route('studio.admin.events.store') }}" class="form narrow" style="max-width:720px">
    @csrf
    @if ($event->exists) @method('put') @endif
    <fieldset class="fieldset form">
        <legend>The event</legend>
        <x-field name="name" label="Name" :value="$event->name" required maxlength="120" placeholder="Spring Showcase" />
        <div class="grid-3">
            <x-field name="date" label="Date" type="date" :value="$local?->format('Y-m-d')" required />
            <x-field name="start_time" label="Starts" type="time" :value="$local?->format('H:i')" required />
            <x-field name="end_time" label="Ends (optional)" type="time" :value="$event->ends_at ? $studio->local($event->ends_at)->format('H:i') : null" />
        </div>
        <div class="grid-2">
            <x-field name="venue" label="Venue" :value="$event->venue" maxlength="120" placeholder="{{ $studio->name }}" />
            <x-field name="address" label="Address" :value="$event->address" maxlength="190" placeholder="Street, city" />
        </div>
        <x-textarea name="description" label="About the event" :value="$event->description" rows="5" maxlength="5000" hint="Shown on its page. Say who it’s for, how long it runs, and your refund rules." />
    </fieldset>

    <fieldset class="fieldset form">
        <legend>Tickets</legend>
        <p class="small muted" style="margin-top:0">Add a row for each kind of ticket. Use 0 for free tickets (they still count toward the limit, so you know who’s coming). Changing a price doesn’t change tickets already sold.</p>
        <div class="stack">
            @foreach ($rows as $i => $type)
                <div class="card" style="padding:.9rem 1rem">
                    @if ($type->exists)<input type="hidden" name="types[{{ $i }}][id]" value="{{ $type->id }}">@endif
                    <div class="grid-3">
                        <x-field name="types[{{ $i }}][name]" label="Ticket" :value="$type->name" maxlength="80" placeholder="{{ $i === 0 ? 'Adult' : ($i === 1 ? 'Child' : '') }}" />
                        <x-field name="types[{{ $i }}][price]" label="Price ({{ strtoupper($studio->currency) }})" type="number" min="0" step="0.01" :value="$money($type->exists ? $type->price_cents : null)" placeholder="{{ $i === 0 ? '20' : ($i === 1 ? '10' : '') }}" />
                        <x-field name="types[{{ $i }}][capacity]" label="Limit (optional)" type="number" min="1" :value="$type->capacity" placeholder="No limit" />
                    </div>
                    <x-field name="types[{{ $i }}][description]" label="Note (optional)" :value="$type->description" maxlength="160" placeholder="{{ $i === 1 ? 'Ages 12 and under' : '' }}" />
                    @if ($type->exists)<x-checkbox name="types[{{ $i }}][remove]" label="Remove this ticket" />@endif
                </div>
            @endforeach
        </div>
        <p class="small muted">Need more rows? Save, and three more appear.</p>
    </fieldset>

    <fieldset class="fieldset form">
        <legend>Sales</legend>
        <div class="grid-2">
            <x-field name="capacity" label="Most tickets in all (optional)" type="number" min="1" :value="$event->capacity" placeholder="No limit" hint="The venue’s capacity. Online sales stop when it’s reached." />
            <x-field name="max_per_order" label="Most tickets per order" type="number" min="1" max="100" :value="$event->max_per_order" required />
        </div>
        <x-checkbox name="published" label="Published" :checked="$event->published" hint="Shows the event on your studio’s site, with its page for buying tickets." />
        <x-checkbox name="sales_open" label="Online sales are open" :checked="$event->sales_open" hint="Untick to stop online sales. You can still sell at the door. Online sales also stop when the event starts." />
    </fieldset>
    <div class="actions"><button class="btn">{{ $event->exists ? 'Save' : 'Create event' }}</button></div>
</form>
@endsection
