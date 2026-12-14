{{-- The guided tour (decision 55): the first-run offer on the person's first page, or the bar for the step they're on. --}}
@php($banner = app(\App\Services\Tutorial::class)->banner($studio, auth()->user()->membershipIn($studio), request()->route()?->getName()))
@if ($banner && $banner['mode'] === 'offer')
    <section class="card tour-offer" aria-label="Guided tour">
        <div>
            <p class="tour-offer-title">New to Loft? Take the guided tour</p>
            @if (auth()->user()->hasRoleIn($studio, 'admin'))
                <p>{{ $banner['total'] }} short steps set up {{ $studio->name }}: your details, classes, Stripe, plans and your waiver, then how booking and check-in work. Leave whenever you like; Loft remembers where you were.</p>
            @else
                <p>{{ $banner['total'] }} short steps show you check-in: marking who’s here, and what the roster tells you at the door.</p>
            @endif
        </div>
        <div class="actions">
            <form method="post" action="{{ route('studio.admin.tutorial.start') }}">@csrf<button class="btn">Start the tour</button></form>
            <form method="post" action="{{ route('studio.admin.tutorial.dismiss') }}">@csrf<button class="btn btn-secondary">Not now</button></form>
        </div>
    </section>
@elseif ($banner)
    @php($step = $banner['step'])
    @php($tour = $banner['tour'])
    <section class="tour-bar" aria-label="Guided tour" data-tour-step="{{ $step['key'] }}">
        <div class="tour-bar-top">
            <a class="tour-bar-label" href="{{ route('studio.admin.tutorial') }}">Guided tour</a>
            <span class="small muted">Step {{ $step['number'] }} of {{ $tour['total'] }} · {{ $tour['done'] }} done</span>
            <progress class="tour-progress" max="{{ $tour['total'] }}" value="{{ $tour['done'] }}" aria-label="Steps done">{{ $tour['done'] }} of {{ $tour['total'] }}</progress>
        </div>
        <p class="tour-bar-title">{{ $step['title'] }}@if ($step['status'] === 'done') <span class="badge">Done</span>@endif</p>
        <p>{{ $banner['here'] ? $step['hint'] : $step['summary'] }}</p>
        <div class="actions">
            @unless ($banner['here'])<a class="btn btn-small" href="{{ $step['url'] }}">Open {{ $step['page'] }}</a>@endunless
            @include('admin.tutorial._next', ['step' => $step, 'small' => true])
            <a class="btn btn-small btn-secondary" href="{{ route('studio.admin.tutorial.step', ['step' => $step['key']]) }}">More about this step</a>
            <form method="post" action="{{ route('studio.admin.tutorial.dismiss') }}" class="inline">@csrf<button class="link small">Hide the tour</button></form>
        </div>
    </section>
@endif
