<?php

namespace App\Http\Controllers\Realtime;

use App\Events\MatchLiveUpdated;
use App\Http\Controllers\Controller;
use App\Services\Realtime\MatchRealtimeNotifier;
use Illuminate\Http\JsonResponse;

/**
 * Socket settings and the current state for the mobile app.
 */
class RealtimeController extends Controller
{
    /**
     * GET /api/realtime/config
     * What the app needs to open the socket (public values only, never the secret).
     */
    public function config(): JsonResponse
    {
        $driver = config('broadcasting.default');

        $connection = match ($driver) {
            'pusher' => [
                'key' => config('broadcasting.connections.pusher.key'),
                'cluster' => config('broadcasting.connections.pusher.options.cluster'),
                'host' => null,
                'port' => 443,
                'scheme' => 'https',
            ],
            'reverb' => [
                'key' => config('broadcasting.connections.reverb.key'),
                'cluster' => 'mt1', // Pusher clients need a value; Reverb ignores it
                'host' => config('broadcasting.connections.reverb.public.host'),
                'port' => config('broadcasting.connections.reverb.public.port'),
                'scheme' => config('broadcasting.connections.reverb.public.scheme'),
            ],
            default => null,
        };

        return response()->json([
            'success' => true,
            'data' => [
                'enabled' => $connection !== null && !empty($connection['key']),
                'driver' => $driver,
                'connection' => $connection,
                'event' => 'match.updated',
                'channels' => [
                    'match' => 'match.{match_id}',
                    'list' => MatchLiveUpdated::LIST_CHANNEL,
                ],
            ],
        ]);
    }

    /**
     * GET /api/realtime/match/{id}
     * Same payload as the socket event. Call it when the screen opens or the socket reconnects.
     */
    public function match(int $id, MatchRealtimeNotifier $notifier): JsonResponse
    {
        $payload = $notifier->payload($id, 'snapshot');

        if (!$payload) {
            return response()->json(['success' => false, 'message' => 'Record not found'], 200);
        }

        return response()->json(['success' => true, 'data' => $payload]);
    }
}
