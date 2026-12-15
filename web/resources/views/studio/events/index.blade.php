@extends('layouts.studio')

@section('title', 'Events')

@section('content')
<div class="page-head">
    <div>
        <h1>Events</h1>
        <p>Shows, showcases and more. Anyone can get tickets: no account needed.</p>
    </div>
</div>
@if ($events->isEmpty())
    <div class="card empty">No events coming up. Please check back soon.</div>
@else
    <div class="sessions">
        @foreach ($events as $event)
            @php $a = $availability[$event->id]; @endphp
            <article class="card session session-event">
                <div class="session-time">{{ $event->whenLabel() }}</div>
                <h3><a href="{{ route('studio.events.show', ['studioEvent' => $event]) }}">{{ $event->name }}</a></h3>
                @if ($event->venue)<p class="small muted" style="margin:0">{{ $event->venue }}</p>@endif
                <div class="session-foot">
                    <span><strong>{{ $event->priceLabel() }}</strong>@if (! $a['open']) <span class="badge badge-muted">{{ $a['left'] === 0 || $a['closed'] === 'Sold out.' ? 'Sold out' : 'Closed' }}</span>@elseif ($a['left'] !== null && $a['left'] <= 10) <span class="badge badge-low">{{ $a['left'] }} left</span>@endif</span>
                    <a class="btn btn-small" href="{{ route('studio.events.show', ['studioEvent' => $event]) }}">{{ $a['open'] ? 'Get tickets' : 'Details' }}</a>
                </div>
            </article>
        @endforeach
    </div>
@endif
@endsection
