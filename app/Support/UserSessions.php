<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Browser sessions of a user, from the database session store.
 *
 * A raw session id is the cookie value, so it never leaves the server: each session is named by a hash of its id.
 */
class UserSessions
{
    /**
     * @return list<array{id: string, ip_address: ?string, browser: string, platform: string, last_active_at: string, current: bool}>
     */
    public static function forUser(int $userId, ?string $currentSessionId): array
    {
        return DB::table('sessions')->where('user_id', $userId)->orderByDesc('last_activity')
            ->get(['id', 'ip_address', 'user_agent', 'last_activity'])
            ->map(fn ($session) => [
                'id' => self::publicId($session->id),
                'ip_address' => $session->ip_address,
                'browser' => self::browser((string) $session->user_agent),
                'platform' => self::platform((string) $session->user_agent),
                'last_active_at' => date(DATE_ATOM, (int) $session->last_activity),
                'current' => $currentSessionId !== null && hash_equals($session->id, $currentSessionId),
            ])->all();
    }

    /** Ends one session of the user, named by its public id; false when there is no such session. */
    public static function end(int $userId, string $publicId): bool
    {
        $id = DB::table('sessions')->where('user_id', $userId)->pluck('id')
            ->first(fn (string $id) => hash_equals(self::publicId($id), $publicId));

        return $id !== null && DB::table('sessions')->where('id', $id)->delete() > 0;
    }

    /**
     * Ends every session of the user except, optionally, one (the caller's own),
     * and voids "remember me" cookies so they cannot open a new session.
     */
    public static function endAll(int $userId, ?string $exceptSessionId = null): int
    {
        DB::table('users')->where('id', $userId)->update(['remember_token' => Str::random(60)]);

        return DB::table('sessions')->where('user_id', $userId)
            ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '<>', $exceptSessionId))
            ->delete();
    }

    private static function publicId(string $sessionId): string
    {
        return substr(hash_hmac('sha256', $sessionId, (string) config('app.key')), 0, 16);
    }

    private static function browser(string $agent): string
    {
        return match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => 'متصفح آخر',
        };
    }

    private static function platform(string $agent): string
    {
        return match (true) {
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') || str_contains($agent, 'iPad') => 'iOS',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Mac OS') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'غير معروف',
        };
    }
}
