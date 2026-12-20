<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BoardDecisionEvents
{
    public static function log(int $decision, int $actor, string $type, ?array $details = null): void
    {
        DB::table('board_decision_events')->insert([
            'board_decision_id' => $decision,
            'actor_id' => $actor,
            'event_type' => $type,
            'details' => $details === null ? null : json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'recorded_at' => now(),
        ]);
    }

    public static function forDecision(int $decision): Collection
    {
        return DB::table('board_decision_events as events')->where('events.board_decision_id', $decision)
            ->leftJoin('users', 'users.id', '=', 'events.actor_id')
            ->orderByDesc('events.recorded_at')->orderByDesc('events.id')
            ->get(['events.id', 'events.event_type', 'events.details', 'events.recorded_at', 'events.date_only', 'users.name as actor_name'])
            ->each(function (object $event): void {
                $event->details = $event->details ? json_decode($event->details, true, flags: JSON_THROW_ON_ERROR) : null;
                $event->date_only = (bool) $event->date_only;
            });
    }
}
