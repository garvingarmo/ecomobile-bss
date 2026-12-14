@extends('layouts.staff')
@section('title', $line->number())
@section('content')
    @php
        $admin = auth()->user()->hasRole('admin');
        $manager = auth()->user()->hasRole('csr_manager');   // line changes: CSR Manager and admin
        $suspendPlan = (string) $line->carrier->setting('suspend_plan');
        $grace = $line->plan->lifecycle()['grace_days']['value'];
    @endphp
    <x-head :title="$line->number()" :status="$line->status" :back="route('staff.lines')" back-label="Lines">
        <x-slot:meta>@if ($line->customer)<span>Customer <a href="{{ route('staff.customers.show', $line->customer) }}"><b>{{ $line->customer->name() }}</b></a> <span class="code">{{ $line->customer->accountLabel() }}</span></span>@endif<span>SIM <b class="code">{{ $line->iccid }}</b></span><span>Carrier <b>{{ $line->carrier->name }}</b></span>@if ($line->label)<span>Label <b>{{ $line->label }}</b></span>@endif</x-slot:meta>
    </x-head>
    @if ($errors->any())<div class="msg bad" data-flash>{{ $errors->first() }}</div>@endif
    @if ($line->attention)<div class="msg {{ str_starts_with($line->attention, 'Urgent') ? 'bad' : 'warn' }}">{{ $line->attention }}</div>@endif

    @include('staff.lines._port')

    @if (\App\Inventory\EsimQr::isEsim($line) && ! in_array($line->status, ['failed', 'deactivated'], true))
        <x-section title="eSIM" lead="The QR the customer scans to install the eSIM. Each look is recorded with who and why.">
            <form method="post" action="{{ route('staff.lines.esim', $line) }}" target="_blank" class="inline-form">
                @csrf
                <input type="text" name="reason" required minlength="5" maxlength="200" placeholder="Why (e.g. customer reinstalling the eSIM)" aria-label="Why the QR is needed" style="min-width:320px">
                <button class="btn" type="submit">Show eSIM QR</button>
            </form>
        </x-section>
    @endif

    <x-section title="Line">
        <x-facts cols="2" :items="[
            'Plan (paid for)' => $line->plan->name.' · '.$line->plan->code,
            'Plan at the carrier' => ($line->carrierPlan?->code ?? '–').($line->carrierPlan && $line->carrierPlan->code === $suspendPlan ? ' (suspend plan)' : ($line->carrierPlan ? ' · '.$line->carrierPlan->name : '')),
            'Billing code now' => $line->billingCode?->code ?? '–',
            'Home billing code' => ($line->homeBillingCode?->code ?? '–').' (comes back on a top-up of the same plan)',
            'Paid through' => $line->paid_through ? Fmt::dateTime($line->paid_through) : '–',
            'Hotlined' => $line->hotlined ? 'Yes' : 'No',
            'Suspended since' => $line->suspended_at ? Fmt::dateTime($line->suspended_at).' · grace '.$grace.' days' : '–',
            'Phone IMEI' => $line->imei ?? '–',
            'Activated' => $line->activated_at ? Fmt::dateTime($line->activated_at) : '–',
        ]" />
    </x-section>

    @if ($manager && in_array($line->status, ['pending_payment', 'active', 'hotlined', 'suspended'], true))
        <x-section title="Top up" :lead="$line->status === 'pending_payment'
            ? 'The payment is added to the account wallet and the period is taken from it. The line waits on the activation plan: the top-up moves it to the plan (the plan period starts today), then the hotline comes off.'
            : ($line->status === 'suspended'
            ? 'The payment is added to the account wallet and the period is taken from it. Returning: the billing code goes back first and must be confirmed, then the plan, then the hotline comes off. The same plan gets back the home code; another plan gets that plan\'s code.'
            : 'The payment is added to the account wallet and the period is taken from it. The same plan renews it; another plan changes the plan (and the billing code to that plan\'s code) from today.'.($line->status === 'hotlined' ? ' The customer\'s suspension stays on.' : ''))">
            <form method="post" action="{{ route('staff.lines.top-up', $line) }}" class="inline-form">
                @csrf
                <select name="plan" aria-label="Plan">@foreach ($plans as $p)<option value="{{ $p->id }}" @selected($p->id === $line->plan_id)>{{ $p->name }}{{ $p->id === $line->plan_id ? ' (same plan)' : '' }}</option>@endforeach</select>
                <select name="method" aria-label="Paid by"><option value="cash">Cash</option><option value="card">Card at the store</option><option value="other">Other</option></select>
                <span class="hint">Wallet {{ Fmt::money((int) $line->customer?->wallet_cents) }}; only what it is short of is taken as a payment.</span>
                <button class="btn" type="submit">{{ match ($line->status) { 'suspended' => 'Top up and restore', 'pending_payment' => 'Top up and start the plan', default => 'Top up' } }}</button>
            </form>
        </x-section>
        @if ($line->status === 'active')
            <x-section title="Suspend" lead="At the customer's request, e.g. a lost or stolen phone: the line is hotlined. The plan, balances, renewals and payments carry on.">
                <form method="post" action="{{ route('staff.lines.suspend', $line) }}" class="inline-form" data-confirm="Suspend this line (hotline)?">
                    @csrf
                    <select name="reason" aria-label="Reason" required><option value="">Reason…</option>@foreach (\App\Lines\LineService::HOTLINE_REASONS as $k => $l)<option value="{{ $k }}">{{ $l }}</option>@endforeach</select>
                    <button class="btn ghost" type="submit">Suspend line</button>
                </form>
            </x-section>
        @elseif ($line->status === 'hotlined')
            <x-section title="Suspended by request" lead="The line is hotlined at the customer's request. The plan and renewals carry on.">
                <form method="post" action="{{ route('staff.lines.unsuspend', $line) }}" data-confirm="Remove the hotline?">
                    @csrf
                    <button class="btn" type="submit">Remove hotline</button>
                </form>
            </x-section>
        @endif
        @include('staff.lines._wifi')
        @include('staff.lines._unpaid-test')
    @endif

    @if ($manager && ! $line->byTelgoo5())
        @include('staff.lines._changes', ['l' => $line])
    @endif

    @include('staff.lines._number')

    @include('staff.lines._ild')

    @include('staff.lines._steps')
@endsection
