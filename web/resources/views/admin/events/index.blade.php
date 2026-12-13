@extends('layouts.admin')

@section('title', 'Events')

@section('content')
<div class="page-head">
    <div>
        <h1>Events</h1>
        <p>Shows, showcases and recitals people buy tickets for. Anyone can buy online, no account needed, and you can sell at the door.</p>
    </div>
    <div class="actions"><a class="btn" href="{{ route('studio.admin.events.create') }}">New event</a></div>
</div>
@if ($events->isEmpty())
    <div class="card empty">
        <p>No events yet. Make one with its date, venue and ticket prices, and share its page to sell tickets.</p>
        <a class="btn" href="{{ route('studio.admin.events.create') }}">New event</a>
    </div>
@else
    <div class="card card-flush table-wrap">
        <table class="table">
            <thead><tr><th>Event</th><th>When</th><th>Tickets</th><th>Sold</th><th>Revenue</th><th>Sales</th></tr></thead>
            <tbody>
            @foreach ($events as $e)
                @php $a = $availability[$e->id]; @endphp
                <tr @class(['is-cancelled' => $e->isOver()])>
                    <td><a href="{{ route('studio.admin.events.show', ['studioEvent' => $e]) }}"><strong>{{ $e->name }}</strong></a>@if ($e->venue)<div class="muted small">{{ $e->venue }}</div>@endif</td>
                    <td class="small">{{ $studio->local($e->starts_at)->format('D M j · g:i A') }}</td>
                    <td>{{ $e->priceLabel() }}</td>
                    <td>{{ $a['taken'] }}{{ $e->capacity ? ' / '.$e->capacity : '' }}</td>
                    <td>{{ \App\Support\Money::format((int) ($revenue[$e->id] ?? 0), $studio->currency) }}</td>
                    <td>
                        @if (! $e->published)<span class="badge badge-muted">Draft</span>
                        @elseif ($e->isOver())<span class="badge badge-muted">Over</span>
                        @elseif ($a['open'] && $e->sales_open && ! $e->hasStarted())<span class="badge">On sale</span>
                        @else<span class="badge badge-muted" title="{{ $a['closed'] }}">{{ $a['closed'] === 'Sold out.' ? 'Sold out' : 'Door only' }}</span>@endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
@endsection
