<?php

namespace App\Http\Controllers\Staff;

use App\Carriers\Functions;
use App\Carriers\RequestQueue;
use App\Models\Carrier;
use App\Models\CarrierRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The carrier request queue: what waits, what is unclear, what was done. Actions: admin. */
class QueueController
{
    public function index(Request $request): View
    {
        $f = $request->validate([
            'carrier' => ['nullable', 'string', 'max:20'],
            'status' => ['nullable', 'in:open,waiting,sending,unclear,done,refused,expired,cancelled'],
        ]);
        $status = $f['status'] ?? 'open';

        $requests = CarrierRequest::query()
            ->when($f['carrier'] ?? null, fn ($q, $v) => $q->where('carrier', $v))
            ->when($status === 'open', fn ($q) => $q->whereIn('status', ['waiting', 'sending', 'unclear']), fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')->paginate(50)->withQueryString();

        return view('staff.queue.index', ['requests' => $requests, 'f' => $f + ['status' => $status],
            'carriers' => Carrier::orderBy('id')->pluck('name', 'code')]);
    }

    public function show(CarrierRequest $carrierRequest): View
    {
        return view('staff.queue.show', ['r' => $carrierRequest, 'label' => Functions::label($carrierRequest->function)]);
    }

    public function act(Request $request, CarrierRequest $carrierRequest, RequestQueue $queue): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'in:resend,done,cancel'], 'reason' => ['required', 'string', 'min:5', 'max:200']]);
        $by = $request->user()->name.' <'.$request->user()->email.'>: '.$data['reason'];

        $ok = match ($data['action']) {
            'resend' => $queue->resend($carrierRequest, $by),
            'done' => $queue->markDone($carrierRequest, $by),
            'cancel' => $queue->cancel($carrierRequest, $by),
        };

        return back()->with('ok', $ok ? 'Done.' : 'Not possible in this request\'s current state.');
    }
}
