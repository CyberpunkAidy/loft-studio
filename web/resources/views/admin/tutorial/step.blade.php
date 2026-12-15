@extends('layouts.admin')

@section('title', $step['title'].' · Guided tour')

@section('content')
<nav class="tour-crumbs small" aria-label="Guided tour"><a href="{{ route('studio.admin.tutorial') }}">Guided tour</a> › Step {{ $step['number'] }} of {{ $tour['total'] }}</nav>
<div class="page-head">
    <div>
        <h1>{{ $step['title'] }}
            @if ($step['status'] === 'done')<span class="badge">Done</span>@elseif ($step['status'] === 'skipped')<span class="badge badge-warn">Skipped</span>@endif
            @if ($step['optional'])<span class="badge badge-muted">Optional</span>@endif
        </h1>
        <p>{{ $step['summary'] }}</p>
    </div>
</div>
<progress class="tour-progress tour-progress-page" max="{{ $tour['total'] }}" value="{{ $tour['done'] }}" aria-label="Steps done">{{ $tour['done'] }} of {{ $tour['total'] }}</progress>

@unless ($tour['active'])
    <div class="alert alert-info" role="status">
        <span>{{ $tour['finished'] ? 'You’ve finished the tour.' : 'The tour is off.' }} Turn it on to see a bar on each page saying what to do there.
            <form method="post" action="{{ route('studio.admin.tutorial.start') }}" class="inline">@csrf<input type="hidden" name="step" value="{{ $step['key'] }}"><button class="link">{{ $tour['finished'] ? 'Take it again' : ($tour['started'] ? 'Turn the tour back on' : 'Start the tour here') }}</button></form>
        </span>
    </div>
@endunless

<div class="split">
    <section class="card tour-body">
        @include('admin.tutorial.steps.'.$step['key'])
    </section>
    <aside class="card">
        <h2>On the {{ $step['page'] }} page</h2>
        <p class="small">{{ $step['hint'] }}</p>
        <div class="tour-actions">
            <a @class(['btn', 'btn-block', 'btn-secondary' => $step['status'] === 'done' || ! $step['checked']]) href="{{ $step['url'] }}">Open {{ $step['page'] }}</a>
            @include('admin.tutorial._next', ['step' => $step, 'block' => true])
            @if (! $step['checked'] && $step['status'] !== 'done')
                <form method="post" action="{{ route('studio.admin.tutorial.skip', ['step' => $step['key']]) }}" class="tour-skip">@csrf<button class="link small">Skip this step</button></form>
            @endif
        </div>
        <hr>
        <div class="row small">
            @if ($step['previous'])<a href="{{ route('studio.admin.tutorial.step', ['step' => $step['previous']]) }}">‹ Back</a>@endif
            <a href="{{ route('studio.admin.tutorial') }}">All steps</a>
            @if ($tour['active'])
                <form method="post" action="{{ route('studio.admin.tutorial.dismiss') }}" class="inline">@csrf<button class="link">Hide the tour</button></form>
            @endif
        </div>
    </aside>
</div>
@endsection
