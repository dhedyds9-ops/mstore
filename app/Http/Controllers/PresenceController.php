<?php

namespace App\Http\Controllers;

use App\Events\UserPresenceUpdated;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class PresenceController extends Controller
{
    public function ping(Request $request): JsonResponse
    {
        $user = Auth::user();
        abort_if(! $user, 401);

        $now = now();
        $shouldUpdate = ! $user->last_seen_at || $user->last_seen_at->diffInSeconds($now) >= 15;
        if ($shouldUpdate) {
            $user->forceFill([
                'last_seen_at' => $now,
                'last_seen_ip' => (string) ($request->ip() ?? ''),
                'last_seen_user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
            ])->saveQuietly();

            if ($this->canBroadcastPresence()) {
                try {
                    broadcast(new UserPresenceUpdated(
                        userId: (int) $user->id,
                        name: (string) $user->name,
                        roleName: optional($user->role)->name,
                        online: true,
                        lastSeenAt: $now->toDateTimeString(),
                    ))->toOthers();
                } catch (Throwable $exception) {
                    Cache::put('presence.broadcast.ws_unavailable', true, now()->addMinutes(5));
                    Log::debug('Presence broadcast skipped because websocket server is unavailable.', [
                        'user_id' => (int) $user->id,
                        'error' => $exception->getMessage(),
                    ]);
                }
            }
        }

        return response()->json(['ok' => true, 'at' => $now->toDateTimeString()]);
    }

    private function canBroadcastPresence(): bool
    {
        if (Cache::get('presence.broadcast.ws_unavailable')) {
            return false;
        }

        $driver = (string) config('broadcasting.default', 'null');
        if ($driver === '' || $driver === 'null' || $driver === 'log') {
            return false;
        }

        if ($driver === 'reverb') {
            $conn = (array) config('broadcasting.connections.reverb', []);

            return ! empty($conn['key'])
                && ! empty($conn['secret'])
                && ! empty($conn['app_id'])
                && ! empty($conn['options']['host']);
        }

        if ($driver === 'pusher') {
            $conn = (array) config('broadcasting.connections.pusher', []);

            return ! empty($conn['key'])
                && ! empty($conn['secret'])
                && ! empty($conn['app_id']);
        }

        return true;
    }
}
