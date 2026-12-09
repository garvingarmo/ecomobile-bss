<?php

namespace App\Http\Controllers\Staff;

use App\Models\Line;
use App\Models\LineRequest;
use App\Telgoo5\Bridge;
use App\Telgoo5\Unavailable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * SIM and eSIM swaps need two people (owner, Dec 9 2026, as Maven): staff ask (with the caller verified), another
 * admin approves, and only then is the swap sent. The requester can withdraw it; an admin can refuse it.
 */
class LineRequestController
{
    public function store(Request $request, Line $line): RedirectResponse
    {
        $d = $request->validate(['kind' => ['required', Rule::in(array_keys(LineRequest::KINDS))],
            'new_sim' => ['nullable', 'required_if:kind,sim_swap', 'regex:/^\d{18,22}F?$/i'],
            'sim_reason' => ['required', Rule::in(array_keys(Bridge::SIM_REASONS))], 'reason' => ['required', 'string', 'min:3', 'max:200']],
            ['new_sim.required_if' => 'Enter the new SIM number.', 'new_sim.regex' => 'The SIM number is 18 to 22 digits.']);
        $back = redirect()->route('staff.customers.show', ['customer' => $line->customer_id, 'tab' => 'lines', 'line' => $line->id]);
        abort_unless(\App\Models\CallerVerification::current($line->customer, $request->user()) !== null, 403, 'Verify the caller first.');
        if (! $line->byTelgoo5()) {
            return $back->withErrors(['line' => 'SIM swaps for lines the BSS runs come with the carrier connection.']);
        }
        if (LineRequest::where('line_id', $line->id)->where('status', 'pending')->exists()) {
            return $back->withErrors(['line' => 'A SIM swap is already waiting for approval on this line.']);
        }
        $r = LineRequest::create(['line_id' => $line->id, 'kind' => $d['kind'], 'reason' => $d['reason'], 'requested_by' => $request->user()->id,
            'detail' => ['new_sim' => rtrim((string) ($d['new_sim'] ?? ''), 'Ff'), 'sim_reason' => $d['sim_reason']]]);
        $line->events()->create(['event' => 'swap_requested', 'summary' => LineRequest::KINDS[$r->kind].' asked for, waiting for a second person to approve ('.$d['reason'].')',
            'by' => $this->by($request)]);

        return $back->with('ok', LineRequest::KINDS[$r->kind].' asked for. A CSR Manager (not you) approves it under Approvals before it is sent.');
    }

    public function index(): View
    {
        return view('staff.approvals', [
            'pending' => LineRequest::with(['line.customer', 'requester'])->where('status', 'pending')->orderBy('id')->get(),
            'recent' => LineRequest::with(['line.customer', 'requester', 'decider'])->where('status', '!=', 'pending')->latest('decided_at')->limit(50)->get(),
        ]);
    }

    public function approve(Request $request, LineRequest $lineRequest, Bridge $bridge): RedirectResponse
    {
        if ($lineRequest->status !== 'pending') {
            return back()->withErrors(['line' => 'This request is no longer waiting.']);
        }
        if ($lineRequest->requested_by === $request->user()->id) {
            return back()->withErrors(['line' => 'Someone else must approve a request you asked for.']);
        }
        $line = $lineRequest->line;
        $d = (array) $lineRequest->detail;
        $by = $this->by($request).' (approved; asked by '.$lineRequest->requester?->name.': '.$lineRequest->reason.')';
        $lineRequest->update(['status' => 'failed', 'decided_by' => $request->user()->id, 'decided_at' => now(), 'outcome' => 'sending…']);   // never sent twice
        try {
            $r = $line->msisdn ? $bridge->changeSim((string) $line->msisdn, (string) ($d['new_sim'] ?? ''), $lineRequest->kind === 'esim_swap', (string) ($d['sim_reason'] ?? 'courtesy'), $by, $line)
                : ['ok' => false, 'message' => 'The line has no number.'];
        } catch (Unavailable $e) {
            $r = ['ok' => false, 'message' => 'Telgoo5 did not answer; nothing was sent: '.$e->getMessage()];
        }
        $lineRequest->update(['status' => $r['ok'] ? 'done' : 'failed', 'outcome' => mb_substr($r['message'], 0, 255)]);

        return $r['ok'] ? back()->with('ok', $r['message']) : back()->withErrors(['line' => $r['message']]);
    }

    /** Refused by an admin, or withdrawn by the one who asked. */
    public function reject(Request $request, LineRequest $lineRequest): RedirectResponse
    {
        $own = $lineRequest->requested_by === $request->user()->id;
        abort_unless($own || $request->user()->hasRole('admin'), 403);
        if ($lineRequest->status === 'pending') {
            $lineRequest->update(['status' => $own ? 'cancelled' : 'rejected', 'decided_by' => $request->user()->id, 'decided_at' => now(),
                'outcome' => $own ? 'Withdrawn by the one who asked.' : 'Refused.']);
            $lineRequest->line->events()->create(['event' => 'swap_'.($own ? 'withdrawn' : 'refused'), 'summary' => LineRequest::KINDS[$lineRequest->kind].($own ? ' request withdrawn' : ' request refused'),
                'by' => $this->by($request)]);
        }

        return back()->with('ok', $own ? 'Request withdrawn.' : 'Request refused.');
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}
