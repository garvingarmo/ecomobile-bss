<?php

namespace App\Http\Controllers\Api\V1;

use App\Api\Neutral;
use App\Lines\LineProblem;
use App\Lines\LineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Live checks before an order (read-only): a SIM, or a number to port. */
class CheckController
{
    public function sim(Request $request, LineService $lines): JsonResponse
    {
        $d = $request->validate(['network' => ['required', 'string'], 'iccid' => ['required', 'string', 'max:30']]);
        $carrier = Neutral::carrierFor($d['network']);
        if ($carrier === null) {
            return Neutral::error('invalid', 'Unknown network, or not taking activations now.', ['network' => 'Unknown.']);
        }
        try {
            $note = $lines->simCheck($carrier, preg_replace('/\D/', '', $d['iccid']));
        } catch (LineProblem $e) {
            return response()->json(['ok' => false, 'message' => Neutral::text($e->getMessage())]);
        }

        return response()->json(['ok' => true, 'message' => Neutral::text('SIM '.$note.'.')]);
    }

    public function port(Request $request, LineService $lines): JsonResponse
    {
        $d = $request->validate(['network' => ['required', 'string'], 'number' => ['required', 'string', 'max:20'], 'iccid' => ['nullable', 'string', 'max:30']]);
        $carrier = Neutral::carrierFor($d['network']);
        if ($carrier === null) {
            return Neutral::error('invalid', 'Unknown network, or not taking activations now.', ['network' => 'Unknown.']);
        }
        $number = substr(preg_replace('/\D/', '', $d['number']), -10);
        try {
            $note = $lines->portCheck($carrier, $number, preg_replace('/\D/', '', (string) ($d['iccid'] ?? '')) ?: '0');
        } catch (LineProblem $e) {
            return response()->json(['ok' => false, 'message' => Neutral::text($e->getMessage())]);
        }

        return response()->json(['ok' => true, 'message' => Neutral::text('Number '.$note.'.')]);
    }
}
