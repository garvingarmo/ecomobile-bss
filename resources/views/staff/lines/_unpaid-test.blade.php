{{-- Admin: suspend for non-payment now, for tests (line page and profile). Expects $line. --}}
@php
    $admin = auth()->user()->hasRole('admin');
    $manager = auth()->user()->hasRole('csr_manager');
@endphp
@php
    $suspendPlan = (string) $line->carrier->setting('suspend_plan');
@endphp
@if ($admin && (in_array($line->status, ['active', 'hotlined'], true) || ($line->status === 'suspended' && $line->attention)))
    <details class="section edit-block" style="padding:0 18px">
        <summary class="edit-summary">Non-payment suspension (for testing)</summary>
        <p class="hint">Normally automatic: when the plan expires unpaid, the line moves to {{ $line->carrier->name }} plan {{ $suspendPlan ?: '(not set)' }}, hotlined; the customer keeps {{ $line->plan->name }} and a top-up brings it back.</p>
        <form method="post" action="{{ route('staff.lines.suspend-unpaid', $line) }}" data-confirm="Suspend this line for non-payment now (suspend plan)?" style="padding-bottom:16px">
            @csrf
            <button class="btn ghost" type="submit" @disabled($suspendPlan === '')>{{ $line->status === 'suspended' ? 'Retry' : 'Suspend for non-payment now' }}</button>
        </form>
    </details>
@endif
