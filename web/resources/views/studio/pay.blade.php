@extends('layouts.studio')

@section('title', $payment->plan->name)
@push('head')<meta name="robots" content="noindex">@endpush

@section('content')
@php
    $plan = $payment->plan;
    $state = $payment->state();
@endphp
<div class="card auth-card auth">
    <h1>{{ $plan->name }}</h1>
    <p class="muted">For {{ $payment->user->first_name }}, from {{ $studio->name }}.</p>
    @if ($payment->note)
        <p>“{{ $payment->note }}”</p>
    @endif
    <dl class="pay-details">
        <dt>Price</dt>
        <dd>{{ $plan->priceLabel() }}@if ($plan->kind === 'season' && $plan->registration_fee_cents) + {{ \App\Support\Money::format($plan->registration_fee_cents, $plan->currency) }} registration fee @endif</dd>
        @if ($detail = $plan->detailLabel())
            <dt>Includes</dt>
            <dd>{{ $detail }}</dd>
        @endif
    </dl>

    @if ($state === 'open')
        <form method="post" action="{{ request()->fullUrl() }}">
            @csrf
            <button class="btn btn-block">Pay {{ $plan->priceLabel() }}</button>
        </form>
        <p class="small muted" style="margin:.75rem 0 0">You’ll pay securely with Stripe.@if ($plan->isRecurring()) It renews each month until you cancel.@endif This link works until {{ $studio->local($payment->expires_at)->format('l, F j') }}.</p>
    @elseif ($state === 'paid')
        <p><span class="badge badge-mine">Paid</span> {{ $plan->name }} is on your account.</p>
        <a class="btn btn-block" href="{{ auth()->check() ? route('studio.account.billing') : route('studio.login') }}">{{ auth()->check() ? 'See your plans' : 'Sign in to book classes' }}</a>
    @else
        <p><span class="badge badge-muted">{{ $payment->stateLabel() }}</span> This link {{ $state === 'expired' ? 'has expired' : 'was cancelled by the studio' }}. Ask {{ $studio->name }} to send it again, or choose a plan yourself.</p>
        <a class="btn btn-secondary btn-block" href="{{ route('studio.plans') }}">See plans</a>
    @endif
</div>
@endsection
