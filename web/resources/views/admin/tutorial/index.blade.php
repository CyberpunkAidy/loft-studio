@extends('layouts.admin')

@section('title', 'Guided tour')

@section('content')
@php
    $admin = auth()->user()->hasRoleIn($studio, 'admin');
    $current = $tour['current'];
@endphp
<div class="page-head">
    <div>
        <h1>Guided tour</h1>
        <p>{{ $admin ? 'Set up '.$studio->name.' step by step, then see how booking and check-in work.' : 'Learn check-in at '.$studio->name.', step by step.' }}</p>
    </div>
</div>

<div class="split">
    <section>
        <ol class="tour-steps">
            @foreach ($tour['steps'] as $s)
                <li @class(['tour-step', 'is-'.$s['status'], 'is-current' => $tour['active'] && $s['key'] === $current['key']])>
                    <span class="tour-dot" aria-hidden="true">{{ $s['status'] === 'done' ? '✓' : $s['number'] }}</span>
                    <div>
                        <a href="{{ route('studio.admin.tutorial.step', ['step' => $s['key']]) }}"><strong>{{ $s['title'] }}</strong></a>
                        @if ($s['optional'])<span class="badge badge-muted">Optional</span>@endif
                        @if ($s['status'] === 'done')
                            <span class="badge">Done</span>
                        @elseif ($s['status'] === 'skipped')
                            <span class="badge badge-warn">Skipped</span>
                        @else
                            <span class="sr-only">(to do)</span>
                        @endif
                        @if ($tour['active'] && $s['key'] === $current['key'])<span class="sr-only">(you’re here)</span>@endif
                        <p class="small muted">{{ $s['summary'] }}</p>
                    </div>
                </li>
            @endforeach
        </ol>
    </section>

    <aside class="card">
        <h2>Your progress</h2>
        <p class="tour-count"><strong>{{ $tour['done'] }} of {{ $tour['total'] }}</strong> {{ $tour['total'] === 1 ? 'step' : 'steps' }} done</p>
        <progress class="tour-progress" max="{{ $tour['total'] }}" value="{{ $tour['done'] }}" aria-label="Steps done">{{ $tour['done'] }} of {{ $tour['total'] }}</progress>

        @if ($tour['finished'])
            <p class="small">You’ve finished the tour. Anything you skipped stays on this list, so you can come back to it.</p>
            <form method="post" action="{{ route('studio.admin.tutorial.restart') }}">@csrf<button class="btn btn-secondary btn-block">Take the tour again</button></form>
        @elseif ($tour['active'])
            <p class="small">You’re on step {{ $current['number'] }}: {{ $current['title'] }}.</p>
            <a class="btn btn-block" href="{{ route('studio.admin.tutorial.step', ['step' => $current['key']]) }}">Carry on</a>
            <hr>
            <div class="row small">
                <form method="post" action="{{ route('studio.admin.tutorial.dismiss') }}" class="inline">@csrf<button class="link">Hide the tour</button></form>
                <form method="post" action="{{ route('studio.admin.tutorial.restart') }}" class="inline" data-confirm="Start the tour again from the first step?">@csrf<button class="link">Start over</button></form>
            </div>
        @elseif ($tour['started'])
            <p class="small">The tour is hidden. It remembers where you were: step {{ $current['number'] }}, {{ $current['title'] }}.</p>
            <form method="post" action="{{ route('studio.admin.tutorial.start') }}">@csrf<button class="btn btn-block">Pick up where you left off</button></form>
            <hr>
            <form method="post" action="{{ route('studio.admin.tutorial.restart') }}" class="inline small" data-confirm="Start the tour again from the first step?">@csrf<button class="link">Start over</button></form>
        @else
            <p class="small">Each step opens the page where it’s done, with a bar at the top saying what to do. Steps Loft can see you’ve finished tick themselves off. Skip anything, and leave whenever you like: Loft remembers where you were.</p>
            <form method="post" action="{{ route('studio.admin.tutorial.start') }}">@csrf<button class="btn btn-block">Start the tour</button></form>
        @endif
    </aside>
</div>
@endsection
