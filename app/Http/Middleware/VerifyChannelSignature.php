<?php

namespace App\Http\Middleware;

use App\Channels\Signature;
use App\Models\Channel;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets a request in only if it is signed by an active channel (see App\Channels\Signature).
 * A signature can be used once (replays are refused) and only within 5 minutes.
 */
class VerifyChannelSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $keyId = (string) $request->header('X-Key-Id', '');
        $timestamp = (string) $request->header('X-Timestamp', '');
        $signature = strtolower((string) $request->header('X-Signature', ''));

        if ($keyId === '' || ! ctype_digit($timestamp) || $signature === '') {
            return $this->refuse('Missing signature headers.');
        }
        if (abs(time() - (int) $timestamp) > Signature::WINDOW_SECONDS) {
            return $this->refuse('Timestamp too old or in the future.');
        }

        $channel = Channel::where('key_id', $keyId)->where('active', true)->first();
        if ($channel === null) {
            return $this->refuse('Unknown key.');
        }
        if (! $channel->allowsIp($request->ip())) {
            \Illuminate\Support\Facades\Log::warning('API key used from an IP address not allowed', ['channel' => $channel->code, 'ip' => $request->ip()]);

            return $this->refuse('This key is not allowed from this IP address.');
        }

        $path = '/'.ltrim($request->getPathInfo(), '/');
        // The query exactly as sent: getQueryString() re-sorts parameters, which would break any client that doesn't.
        $query = (string) $request->server('QUERY_STRING', '');
        $expected = Signature::make($channel->secret, $timestamp, $request->getMethod(),
            $query ? "{$path}?{$query}" : $path, $request->getContent());

        if (! hash_equals($expected, $signature)) {
            return $this->refuse('Bad signature.');
        }
        if (! Cache::add('sig:'.$signature, 1, Signature::WINDOW_SECONDS * 2)) {
            return $this->refuse('Signature already used.');
        }

        if ($channel->last_used_at === null || $channel->last_used_at->lt(now()->subMinute())) {
            $channel->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        $request->attributes->set('channel', $channel);

        return $next($request);
    }

    private function refuse(string $why): Response
    {
        return response()->json(['error' => ['code' => 'unauthorized', 'message' => $why]], 401);
    }
}
