<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/** Appends an entry to a record's audit timeline (record_events). */
class RecordEvents
{
    public static function log(int|string $recordId, int $actorId, string $type, ?array $new = null, ?array $old = null, array $extra = []): void
    {
        DB::table('record_events')->insert($extra + self::channel($actorId) + [
            'record_id' => $recordId,
            'actor_id' => $actorId,
            'event_type' => $type,
            'new_values' => self::json($new),
            'old_values' => self::json($old),
        ]);
    }

    /** Whether the actor is an AI agent, and the name of the API token used, if any. */
    private static function channel(int $actorId): array
    {
        $user = Auth::user();
        if (! $user instanceof User || (int) $user->getKey() !== $actorId) {
            $user = User::query()->find($actorId);
        }
        $token = $user?->currentAccessToken();

        return [
            'via_agent' => (bool) ($user?->is_agent ?? false),
            'access_token_name' => $token instanceof PersonalAccessToken ? mb_substr($token->name, 0, 255) : null,
        ];
    }

    private static function json(?array $values): ?string
    {
        return $values === null ? null : json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
