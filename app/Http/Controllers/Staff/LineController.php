<?php

namespace App\Http\Controllers\Staff;

use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Carrier;
use App\Models\Line;
use App\Models\Plan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** BSS lines (test lines first): view csr; activate, top up, suspend: admin. */
class LineController
{
    public function index(Request $request): View
    {
        $f = $request->validate(['status' => ['nullable', Rule::in(Line::STATUSES)], 'q' => ['nullable', 'string', 'max:30'],
            'attention' => ['nullable', 'boolean']]);
        $lines = Line::with(['plan', 'carrier', 'carrierPlan', 'billingCode'])
            ->when($f['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($f['attention'] ?? null, fn ($q) => $q->whereNotNull('attention'))
            ->when($f['q'] ?? null, fn ($q, $s) => $q->where(fn ($w) => $w->where('msisdn', 'like', '%'.preg_replace('/\D/', '', $s).'%')
                ->orWhere('iccid', 'like', '%'.preg_replace('/\D/', '', $s).'%')))
            ->orderByDesc('id')->paginate(50)->withQueryString();

        return view('staff.lines.index', ['lines' => $lines, 'f' => $f]);
    }

    public function create(): View
    {
        return view('staff.lines.new', ['carriers' => Carrier::whereIn('status', ['live', 'sandbox'])->orderBy('name')->get(), 'plans' => self::plans()]);
    }

    public function store(Request $request, LineService $lines): RedirectResponse
    {
        $request->merge(['iccid' => preg_replace('/\D/', '', (string) $request->input('iccid'))]);
        $data = $request->validate([
            'carrier' => ['required', Rule::exists('carriers', 'code')],
            'plan' => ['required', Rule::exists('plans', 'id')],
            'iccid' => ['required', 'regex:/^\d{18,22}$/'],
            'zip' => ['required', 'regex:/^\d{5}$/'],
            'label' => ['nullable', 'string', 'max:100'],
        ], ['iccid.regex' => 'Enter the SIM number (18 to 22 digits).', 'zip.regex' => 'Enter a 5-digit ZIP code.']);

        try {
            $line = $lines->activate(Carrier::where('code', $data['carrier'])->sole(), Plan::findOrFail($data['plan']), $data['iccid'],
                $data['zip'], $this->by($request), $data['label'] ?? null);
        } catch (LineProblem $e) {
            $line = Line::where('iccid', $data['iccid'])->latest('id')->first();
            if ($line === null || $line->created_at->lt(now()->subMinute())) {
                return back()->withInput()->withErrors(['iccid' => $e->getMessage()]);
            }
        }

        return redirect()->route('staff.lines.show', $line)->with($line->status === 'active' ? 'ok' : 'warn',
            $line->status === 'active' ? 'Line activated.' : ($line->attention ?? 'The line is not active.'));
    }

    public function show(Line $line): View
    {
        return view('staff.lines.show', ['line' => $line->load(['plan', 'carrier', 'carrierPlan', 'homeBillingCode', 'billingCode', 'events']),
            'plans' => self::plans($line->carrier_id)]);
    }

    public function topUp(Request $request, Line $line, LineService $lines): RedirectResponse
    {
        $data = $request->validate(['plan' => ['required', Rule::exists('plans', 'id')]]);

        return $this->run(fn () => $lines->topUp($line, Plan::findOrFail($data['plan']), $this->by($request)));
    }

    public function suspend(Request $request, Line $line, LineService $lines): RedirectResponse
    {
        return $this->run(function () use ($line, $lines, $request) {
            $lines->suspend($line, $this->by($request), 'by staff');

            return 'Line suspended.';
        });
    }

    /** The number, when the carrier did not send it at activation. */
    public function number(Request $request, Line $line): RedirectResponse
    {
        $request->merge(['msisdn' => preg_replace('/\D/', '', (string) $request->input('msisdn'))]);
        $data = $request->validate(['msisdn' => ['required', 'regex:/^1?\d{10}$/', Rule::unique('lines', 'msisdn')->ignore($line->id)]],
            ['msisdn.regex' => 'Enter the 10-digit phone number.']);
        $line->update(['msisdn' => substr($data['msisdn'], -10), 'attention' => null]);
        $line->events()->create(['event' => 'number_set', 'summary' => 'Number entered by staff: '.$line->number(), 'by' => $this->by($request)]);

        return back()->with('ok', 'Number saved.');
    }

    private function run(callable $fn): RedirectResponse
    {
        try {
            return back()->with('ok', $fn());
        } catch (LineProblem $e) {
            return back()->withErrors(['line' => $e->getMessage()]);
        }
    }

    /** Active plans with a carrier plan (on this carrier when given). */
    private static function plans(?int $carrierId = null)
    {
        return Plan::where('status', 'active')->orderBy('display_order')->orderBy('name')->get()
            ->filter(fn (Plan $p) => $p->activeMappings()->contains(fn ($m) => $carrierId === null || $m->carrier_id === $carrierId))->values();
    }

    private function by(Request $request): string
    {
        return $request->user()->name.' <'.$request->user()->email.'>';
    }
}
