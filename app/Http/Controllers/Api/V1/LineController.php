<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\Idempotent;
use App\Api\Neutral;
use App\Lines\LineProblem;
use App\Lines\LineService;
use App\Models\Line;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** A BSS line by its number: look-up, and top-up (renew, change plan, or restore after non-payment). */
class LineController
{
    public function show(string $number): JsonResponse
    {
        $line = self::find($number);

        return $line ? response()->json(['line' => Neutral::line($line)]) : Neutral::error('not_found', 'No BSS line with this number.', [], 404);
    }

    /**
     * Top-up (paid by the caller): the same plan renews; another plan changes the plan from today; a suspended line comes
     * back; a line waiting for payment starts its plan. Body: reference (own, unique), plan (code).
     */
    public function topUp(Request $request, string $number, LineService $lines): JsonResponse
    {
        $reference = trim((string) $request->input('reference'));
        if (! preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $reference)) {
            return Neutral::error('invalid', 'Send your own top-up reference (1-64 letters, digits, . _ : -).', ['reference' => 'Required.']);
        }

        return Idempotent::run($request->attributes->get('channel'), 'top_up', $reference, function () use ($request, $number, $lines) {
            $line = self::find($number);
            if ($line === null) {
                return Neutral::error('not_found', 'No BSS line with this number.', [], 404);
            }
            $plan = $request->filled('plan') ? Neutral::plan((string) $request->input('plan')) : $line->plan;
            if ($plan === null) {
                return Neutral::error('invalid', 'Unknown plan code.', ['plan' => 'Unknown.']);
            }
            if (! in_array($line->status, ['pending_payment', 'active', 'hotlined', 'suspended'], true)) {
                return Neutral::error('invalid', 'This line cannot be topped up now (it is '.str_replace('_', ' ', $line->status).').', ['number' => 'Not topped up.']);
            }
            try {
                $message = $lines->topUp($line, $plan, $request->attributes->get('channel')->name.' (API)');
            } catch (LineProblem $e) {
                return Neutral::error('refused', $e->getMessage(), [], 502);
            }

            return response()->json(['ok' => true, 'message' => Neutral::text($message), 'line' => Neutral::line($line->fresh())]);
        });
    }

    public static function find(string $number): ?Line
    {
        $n = substr(preg_replace('/\D/', '', $number), -10);

        return strlen($n) === 10 ? Line::where('msisdn', $n)->whereNotIn('status', ['failed'])->latest('id')->first() : null;
    }
}
