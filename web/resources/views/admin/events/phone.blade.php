@extends('layouts.admin')

@section('title', 'Scan to pay')

@push('head')<meta http-equiv="refresh" content="3">@endpush

@section('content')
{{-- Tickets being paid for on the buyer's own phone (decision 57): the code to scan, until Stripe says it's paid. --}}
<p class="small"><a href="{{ route('studio.admin.events.show', ['studioEvent' => $event]) }}">‹ {{ $event->name }}</a></p>
<div class="card narrow reader-wait" style="margin:0 auto">
    <h1>Scan to pay</h1>
    <div class="reader-amount">{{ \App\Support\Money::format($purchase->total_cents, $studio->currency) }}</div>
    <p class="small muted" style="margin:0">{{ $purchase->ticketsLabel() }}@if ($purchase->buyer_name !== \App\Services\TicketSales::WALK_UP) · {{ $purchase->buyer_name }}@endif</p>

    @if ($error)<div class="alert alert-warning mt" style="text-align:left"><div>{{ $error }}</div></div>@endif

    <div class="pay-code" role="img" aria-label="Code to scan to pay">{!! $svg !!}</div>
    <p>Ask them to point their phone’s camera at the code, open the link and pay by card.</p>
    <p class="small muted">This page updates by itself once they’ve paid{{ $purchase->check_in_when_paid ? ', and checks them in' : '' }}. The tickets are held until {{ $studio->local($heldUntil)->format('g:i A') }}. You can <a href="{{ route('studio.admin.events.show', ['studioEvent' => $event]) }}">go back to the door</a> and help the next person meanwhile.</p>

    <div class="actions mt">
        <form method="post" action="{{ route('studio.admin.events.purchases.pay.cancel', ['studioEvent' => $event, 'purchase' => $purchase]) }}">@csrf<button class="btn btn-secondary">Cancel sale</button></form>
    </div>
</div>
@endsection
