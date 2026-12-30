@extends('layouts.admin')

@section('title', 'Dashboard')

@section('content')
<div class="page-head">
    <div>
        <h1>{{ $studio->name }}</h1>
        <p>{{ $studio->localNow()->format('l, F j') }}</p>
    </div>
    <div class="actions">
        <a class="btn btn-secondary btn-small" href="{{ route('studio.admin.checkin') }}">Open check-in</a>
        <a class="btn btn-small" href="{{ route('studio.admin.programs.create') }}">Add a class</a>
    </div>
</div>

@if ($webhookErrors)
    <div class="alert alert-error">{{ $webhookErrors }} Stripe {{ $webhookErrors === 1 ? 'event' : 'events' }} failed to process. Stripe will retry; if this persists, check the server logs.</div>
@endif

<div class="stats">
    <a class="stat" href="{{ route('studio.admin.members.index') }}"><strong>{{ $stats['members'] }}</strong><span>Members</span></a>
    <div class="stat"><strong>{{ $stats['new_members'] }}</strong><span>New members, last 30 days</span></div>
    @if ($stats['at_risk'] !== null)<a class="stat" href="{{ route('studio.admin.members.index', ['risk' => 'at_risk']) }}"><strong>{{ $stats['at_risk'] }}</strong><span>At high risk of leaving</span></a>@endif
    <a class="stat" href="{{ route('studio.admin.sales.index') }}">
        @if ($stats['sales_last_month'] > 0)<span class="stat-note"><em>{{ \App\Support\Money::format($stats['sales_last_month'], $studio->currency) }} by this time last month</em></span>@endif
        <strong>{{ \App\Support\Money::format($stats['sales_month'], $studio->currency) }}</strong><span>Sales this month</span>
    </a>
    @if ($stats['to_pick_up'])<a class="stat" href="{{ route('studio.admin.sales.index', ['pickup' => 1]) }}"><strong>{{ $stats['to_pick_up'] }}</strong><span>Orders to pick up</span></a>@endif
    <div class="stat"><strong>{{ $stats['memberships'] }}</strong><span>Active memberships</span></div>
    <div @class(['stat', 'warn' => $stats['past_due'] > 0])><strong>{{ $stats['past_due'] }}</strong><span>Past due</span></div>
    <div class="stat"><strong>{{ $stats['bookings_week'] }}</strong><span>Bookings, last 7 days</span></div>
    <div class="stat"><strong>{{ $stats['attended_week'] }}</strong><span>Checked in, last 7 days</span></div>
    <div class="stat"><strong>{{ $stats['waitlisted'] }}</strong><span>On waitlists</span></div>
</div>

<div class="split">
    <section>
        <h2>Today</h2>
        @if ($todaySessions->isEmpty())
            <div class="card empty">No classes today.</div>
        @else
            <div class="card card-flush table-wrap">
                <table class="table">
                    <thead><tr><th>Time</th><th>Class</th><th>Booked</th><th>Waitlist</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($todaySessions as $s)
                        <tr @class(['is-cancelled' => $s->isCancelled()])>
                            <td class="nowrap">{{ $studio->local($s->starts_at)->format('g:i A') }}</td>
                            <td>{{ $s->program->title }}@if ($s->isCancelled()) <span class="badge badge-muted">Cancelled</span>@endif</td>
                            <td>{{ $s->bookedCount() }} / {{ $s->capacity }}</td>
                            <td>{{ $s->waitlistCount() }}</td>
                            <td class="right"><a href="{{ route('studio.admin.sessions.show', ['session' => $s]) }}">Roster</a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <h2 class="section-gap">Next 7 days</h2>
        @if ($week->sum('classes') === 0)
            <div class="card empty">No classes in the next 7 days. <a href="{{ route('studio.admin.programs.index') }}">Check your classes and seasons</a>.</div>
        @else
            <div class="card card-flush table-wrap">
                <table class="table">
                    <thead><tr><th>Day</th><th>Classes</th><th>Booked</th><th>Waitlist</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($week as $day)
                        <tr>
                            <td class="nowrap">{{ $day['date']->format('D, M j') }}</td>
                            <td>{{ $day['classes'] ?: '–' }}@if ($day['cancelled']) <span class="badge badge-muted">{{ $day['cancelled'] }} cancelled</span>@endif</td>
                            <td>@if ($day['classes']){{ $day['booked'] }} / {{ $day['capacity'] }}@if ($day['full']) <span class="badge badge-warn">{{ $day['full'] }} full</span>@endif @else – @endif</td>
                            <td>{{ $day['waitlist'] ?: '–' }}</td>
                            <td class="right">@if ($day['classes'] || $day['cancelled'])<a href="{{ $day['url'] }}">Classes</a>@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <h2 class="section-gap">Recent activity</h2>
        @if ($activity->isEmpty())
            <div class="card empty">Bookings, sign-ups, purchases and signed waivers show up here.</div>
        @else
            <div class="card">
                <ul class="activity">
                    @foreach ($activity as $a)
                        <li>
                            <span>@if ($a['url'])<a href="{{ $a['url'] }}">{{ $a['who'] }}</a>@else{{ $a['who'] }}@endif <span class="muted">· {{ $a['what'] }}</span></span>
                            <time class="small muted nowrap" datetime="{{ $a['when']->toIso8601String() }}">{{ $a['when']->isSameDay($studio->localNow()) ? $a['when']->format('g:i A') : ($a['when']->gt($studio->localNow()->subDays(6)->startOfDay()) ? $a['when']->format('D g:i A') : $a['when']->format('M j')) }}</time>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif
    </section>
    <div class="dash-side">
    <aside class="card attention">
        <h2>Needs attention</h2>
        @forelse ($attention as $list)
            <section class="attention-list" id="attention-{{ $list['key'] }}">
                <h3>{{ $list['title'] }} <span class="badge badge-warn">{{ $list['count'] }}</span></h3>
                <p class="small muted">{{ $list['hint'] }}</p>
                <ul>
                    @foreach ($list['rows'] as $row)
                        <li><a href="{{ $row['url'] }}">{{ $row['label'] }}</a> <span class="small muted">{{ $row['detail'] }}</span></li>
                    @endforeach
                </ul>
                @if ($list['more'])<p class="small muted" style="margin:.25rem 0 0">{{ $list['more'] }}</p>@endif
            </section>
        @empty
            <p class="small muted" style="margin:0">Nothing needs you right now: no failed payments, memberships running out, missing waivers or unpaid links.</p>
        @endforelse
    </aside>
    <aside class="card">
        {{-- The setup checklist goes once every step is done; the schedule link stays. --}}
        @php($scheduleUrl = route('studio.schedule'))
        @php($scheduleLink = preg_replace('#^https?://#', '', $scheduleUrl))
        @if (collect($checklist)->every('done'))
            <h2>Your schedule</h2>
            <p class="small">Share this link, or put it on your website and Instagram. Members book, sign and pay from it.</p>
            <p class="small" style="margin:0"><a href="{{ $scheduleUrl }}"><code>{{ $scheduleLink }}</code></a></p>
        @else
            <h2>Setup</h2>
            <ul class="checklist">
                @foreach ($checklist as $step)
                    <li @class(['done' => $step['done']])><span class="dot" aria-hidden="true">{{ $step['done'] ? '✓' : '' }}</span><a href="{{ $step['url'] }}">{{ $step['label'] }}</a><span class="sr-only">{{ $step['done'] ? '(done)' : '(to do)' }}</span></li>
                @endforeach
            </ul>
            <p class="small" style="margin:.9rem 0 0">Want a hand? The <a href="{{ route('studio.admin.tutorial') }}">guided tour</a> walks you through each step.</p>
            <hr>
            <p class="small" style="margin:0">Share your schedule:<br><a href="{{ $scheduleUrl }}"><code>{{ $scheduleLink }}</code></a></p>
        @endif
    </aside>
    </div>
</div>
@endsection
