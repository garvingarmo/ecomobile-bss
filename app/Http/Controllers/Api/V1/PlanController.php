<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Plan;
use App\Plans\PlanCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Plans for a channel (the portal reads its plans here). No carrier names in the answers. */
class PlanController
{
    public function index(Request $request, PlanCatalog $catalog): JsonResponse
    {
        $f = $request->validate([
            'channel' => ['nullable', 'string', 'max:20'],
            'state' => ['nullable', 'string', 'size:2'],
            'zip' => ['nullable', 'digits:5'],
            'network' => ['nullable', 'in:tmo,att'],
            'sim' => ['nullable', 'in:physical,esim,byod'],
            'carrier' => ['nullable', 'string', 'max:20'],   // the SIM's source, from the SIM look-up; never shown to dealers
            'group' => ['nullable', 'string', 'max:20'],
        ]);
        $f['channel'] ??= $request->attributes->get('channel')?->code;
        $result = $catalog->available($f);

        return response()->json($result, isset($result['error']) ? 422 : 200);
    }

    /**
     * GET /plans/sync: every plan with every shared detail, for the app's own copy. Send If-None-Match with the last
     * version: 304 when nothing changed (cheap to ask every few minutes); the app's Resync button asks without it.
     */
    public function sync(Request $request, PlanCatalog $catalog): \Symfony\Component\HttpFoundation\Response
    {
        $s = $catalog->sync();
        $etag = '"'.$s['version'].'"';
        if (trim((string) $request->header('If-None-Match')) === $etag) {
            return response('', 304)->header('ETag', $etag);
        }

        return response()->json($s)->header('ETag', $etag);
    }

    public function show(Request $request, Plan $plan, PlanCatalog $catalog): JsonResponse
    {
        abort_unless(in_array($plan->status, ['active', 'hidden'], true), 404);

        return response()->json($catalog->present($plan, $request->query('state')));
    }
}
