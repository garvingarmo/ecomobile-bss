<?php

namespace App\Api;

use App\Models\Channel;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * The same reference twice (a retry after a timeout) returns the first answer instead of acting twice. While the first
 * is still running, the retry gets 409 "in_progress" and should ask again later.
 */
final class Idempotent
{
    public static function run(Channel $channel, string $kind, string $reference, callable $fn): JsonResponse
    {
        try {
            $id = DB::table('api_requests')->insertGetId(['channel_id' => $channel->id, 'kind' => $kind, 'reference' => $reference,
                'state' => 'running', 'created_at' => now(), 'updated_at' => now()]);
        } catch (QueryException) {
            $row = DB::table('api_requests')->where(['channel_id' => $channel->id, 'kind' => $kind, 'reference' => $reference])->first();
            if ($row && $row->state === 'done') {
                return response()->json(json_decode((string) $row->response, true), (int) $row->status_code)->header('X-Replayed', '1');
            }

            return Neutral::error('in_progress', 'This request is still being processed: ask again in a moment.', [], 409);
        }
        try {
            /** @var JsonResponse $response */
            $response = $fn();
        } catch (\Throwable $e) {
            DB::table('api_requests')->where('id', $id)->delete();   // nothing stored: the caller may retry
            throw $e;
        }
        if (in_array($response->getStatusCode(), [422, 503], true)) {
            // refused before anything happened (422), or nothing could be done right now (503): may be sent again
            DB::table('api_requests')->where('id', $id)->delete();
        } else {
            DB::table('api_requests')->where('id', $id)->update(['state' => 'done', 'status_code' => $response->getStatusCode(),
                'response' => $response->getContent(), 'updated_at' => now()]);
        }

        return $response;
    }
}
