{{-- Moving on from a step: Next step, or Skip for now while Loft can see the step isn't done yet. --}}
@php
    $ready = ! $step['checked'] || $step['status'] === \App\Services\Tutorial::DONE;
    $last = $step['next'] === null;
@endphp
<form method="post" action="{{ route('studio.admin.tutorial.next', ['step' => $step['key']]) }}" class="inline">
    @csrf
    <button @class(['btn', 'btn-small' => $small ?? false, 'btn-block' => $block ?? false, 'btn-secondary' => ! $ready])>{{ $ready ? ($last ? 'Finish the tour' : 'Next step') : ($last ? 'Skip for now and finish' : 'Skip for now') }}</button>
</form>
