@extends('layouts.studio')

@section('title', 'Your tickets to '.$event->name)

@push('head')<meta name="robots" content="noindex">@endpush

@section('content')
@php $where = implode(' · ', array_filter([$event->venue, $event->address])); @endphp
<div class="narrow" style="margin: 0 auto">
    <div class="card mb">
        <span class="badge badge-info">Your tickets</span>
        <h1 style="margin:.4rem 0 .25rem">{{ $event->name }}</h1>
        <p class="muted" style="margin:0">{{ $event->whenLabel() }}</p>
        @if ($where)<p class="muted" style="margin:.2rem 0 0">{{ $where }}</p>@endif
        <p class="small muted" style="margin:.7rem 0 0">@if ($purchase->buyer_name !== \App\Services\TicketSales::WALK_UP)For {{ $purchase->buyer_name }} · @endif{{ $purchase->quantity }} {{ $purchase->quantity === 1 ? 'ticket' : 'tickets' }}@if ($purchase->total_cents > 0) · {{ \App\Support\Money::format($purchase->total_cents, $studio->currency) }}@endif</p>
    </div>

    @switch ($purchase->status)
        @case('active')
            <p>{{ $purchase->tickets->every(fn ($ticket) => $ticket->isCheckedIn()) ? 'You’re checked in. Enjoy!' : 'Show this page or your email at the door. Each ticket has its own code.' }}</p>
            <div class="tickets">
                @foreach ($purchase->tickets as $ticket)
                    <div class="card ticket">
                        <div>
                            <strong>{{ $ticket->type_name }}</strong>
                            <span class="small muted" style="display:block">Ticket {{ $loop->iteration }} of {{ $purchase->quantity }}</span>
                        </div>
                        <div class="ticket-code" aria-label="Door code">{{ $ticket->codeLabel() }}</div>
                        @if ($ticket->isCheckedIn())<span class="badge">In</span>@endif
                    </div>
                @endforeach
            </div>
            <p class="small muted">Keep this link to yourself: anyone with it can see your tickets. Questions? @if ($studio->contact_email)Email <a href="mailto:{{ $studio->contact_email }}">{{ $studio->contact_email }}</a>.@else Contact {{ $studio->name }}.@endif</p>
            @break
        @case('pending')
            @if ($purchase->awaitsPhone())
                <p>Your tickets are held while you pay.</p>
                <a class="btn btn-block" href="{{ $purchase->payUrl() }}">Pay {{ \App\Support\Money::format($purchase->total_cents, $studio->currency) }}</a>
            @else
                <div class="alert alert-info">Your payment is processing. Bank payments can take a few business days; your tickets are held, and we’ll email you when it goes through.</div>
            @endif
            @break
        @case('cancelled')
            <div class="alert alert-warning">These tickets were cancelled, so they won’t get anyone in. Questions? Contact {{ $studio->name }}.</div>
            @break
        @default
            <div class="alert alert-warning">This purchase wasn’t completed, so no tickets were issued. <a href="{{ route('studio.events.show', ['studioEvent' => $event]) }}">Try again</a>.</div>
    @endswitch
</div>
@endsection
