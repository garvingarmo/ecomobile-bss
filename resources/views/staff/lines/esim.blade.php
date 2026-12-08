@extends('layouts.staff')
@section('title', 'eSIM QR')
@section('content')
    <x-head title="eSIM QR" :back="route('staff.lines.show', $line)" back-label="Line">
        <x-slot:meta><span>{{ $line->customer?->name() }}</span><span>Number <b>{{ $line->msisdn ? $line->number() : 'not known yet' }}</b></span></x-slot:meta>
        <x-slot:actions><button type="button" class="btn" data-print>Print</button></x-slot:actions>
    </x-head>
    <x-section>
        <div class="esim-card">
            <div class="esim-qr" aria-label="eSIM QR code">{!! $qr['svg'] !!}</div>
            <div>
                <x-facts :items="[
                    'Phone number' => $line->msisdn ? $line->number() : 'Not known yet',
                    'ICCID' => $qr['iccid'],
                    'SM-DP+ address' => $qr['smdp'] ?? '–',
                    'Activation code' => $qr['matching_id'] ?? $qr['code'],
                ]" />
                <p class="hint" style="margin-top:8px">Scan the QR with the phone's camera, over Wi-Fi. Each eSIM can be installed once: do not delete it from the phone.</p>
            </div>
        </div>
        <div class="esim-steps">
            <div><h3>iPhone</h3><ol><li>Settings → Cellular (Mobile Data) → Add eSIM.</li><li>Use QR Code, and scan the code above.</li><li>Or Enter Details Manually: the SM-DP+ address and the activation code.</li><li>Follow the steps; label the line and keep it on for calls and data.</li></ol></div>
            <div><h3>Android</h3><ol><li>Settings → Network &amp; internet (Connections) → SIMs → Add eSIM / Download a SIM.</li><li>Scan the code above.</li><li>Or enter the activation code (LPA:1$…) by hand.</li><li>Turn the new SIM on for calls, texts and mobile data.</li></ol></div>
        </div>
    </x-section>
@endsection
