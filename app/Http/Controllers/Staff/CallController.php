<?php

namespace App\Http\Controllers\Staff;

use App\Models\SensitiveAccess;
use App\Models\SupplierCall;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The log of every call to an aggregator. The full answer opens only on purpose (admin, with a reason, recorded). */
class CallController
{
    public function index(Request $request): View
    {
        $f = $request->validate([
            'supplier' => ['nullable', 'string', 'max:20'],
            'outcome' => ['nullable', 'in:success,warning,failed,unknown'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $calls = SupplierCall::query()
            ->when($f['supplier'] ?? null, fn ($q, $v) => $q->where('supplier', $v))
            ->when($f['outcome'] ?? null, fn ($q, $v) => $q->where('outcome', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('transaction_id', $v)
                ->orWhere('operation', 'like', "%{$v}%")->orWhere('error_code', $v)))
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        return view('staff.calls.index', ['calls' => $calls, 'f' => $f, 'suppliers' => array_keys(config('suppliers'))]);
    }

    public function show(SupplierCall $call): View
    {
        return view('staff.calls.show', ['call' => $call]);
    }

    public function full(Request $request, SupplierCall $call): View
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:255']]);

        SensitiveAccess::create([
            'subject_type' => 'supplier_call', 'subject_ref' => (string) $call->id, 'what' => 'full_answer',
            'by' => $request->user()->name.' <'.$request->user()->email.'>', 'reason' => $data['reason'], 'source' => 'call_log',
        ]);

        return view('staff.calls.show', ['call' => $call, 'full' => $call->response_full, 'reason' => $data['reason']]);
    }
}
