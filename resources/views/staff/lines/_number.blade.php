{{-- Admin: enter the number when the carrier did not send it at activation. Expects $line. --}}
@php
    $admin = auth()->user()->hasRole('admin');
    $manager = auth()->user()->hasRole('csr_manager');
@endphp
@if ($admin && $line->msisdn === null && $line->status === 'active')
    <x-section title="Phone number" lead="The carrier did not send the number at activation. Enter it from the call log or the carrier's portal.">
        <form method="post" action="{{ route('staff.lines.number', $line) }}" class="inline-form">
            @csrf
            <input type="text" inputmode="numeric" name="msisdn" maxlength="14" placeholder="10 digits" aria-label="Phone number" required>
            <button class="btn" type="submit">Save</button>
        </form>
    </x-section>
@endif
