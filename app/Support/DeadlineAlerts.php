<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Reply deadlines for issued records. Tracked circulars require a reply per recipient. */
class DeadlineAlerts
{
    public static function today(): string
    {
        return now(config('archive.timezone'))->toDateString();
    }

    public static function defaultDays(): int
    {
        return max(0, (int) config('archive.deadline_alert_days', 7));
    }

    public static function openDeadlines(): Builder
    {
        $completion = CircularRecipients::completedOn();

        return self::deadlines()->whereNull('records.deadline_closed_at')
            ->whereRaw(self::dueOnSql().' IS NOT NULL')
            ->where(function (Builder $query) use ($completion) {
                $query->where(fn (Builder $tracked) => $tracked->where('records.tracks_circular_replies', true)
                    ->whereRaw('('.$completion->toSql().') IS NULL', $completion->getBindings()))
                    ->orWhere(fn (Builder $legacy) => $legacy->where('records.tracks_circular_replies', false)
                        ->whereNotExists(self::legacyReplies()->selectRaw('1')));
            });
    }

    public static function deadlines(): Builder
    {
        return DB::table('issuances')
            ->join('issue_reservations as issued', 'issued.record_id', '=', 'issuances.record_id')
            ->join('correspondence_records as records', 'records.id', '=', 'issued.record_id')
            ->leftJoin('current_deadlines as deadlines', 'deadlines.record_id', '=', 'records.id')
            ->where('records.requires_reply', true)
            ->where(fn (Builder $query) => $query->whereNotNull('deadlines.due_on')
                ->orWhereExists(DB::table('circular_recipients')->selectRaw('1')
                    ->whereColumn('circular_recipients.record_id', 'records.id')->whereNotNull('individual_due_on')));
    }

    public static function dueOnSql(): string
    {
        return 'COALESCE(('.CircularRecipients::earliestPendingDueOn()->toSql().'), deadlines.due_on)';
    }

    /** Fall back to the latest individual deadline when all recipients finished and there is no global deadline. */
    public static function calendarDueOnSql(): string
    {
        $latest = DB::table('circular_recipients')->whereColumn('circular_recipients.record_id', 'records.id')
            ->selectRaw('MAX(individual_due_on)');

        $pending = CircularRecipients::pendingCount();

        return 'COALESCE('.self::dueOnSql().', CASE WHEN records.deadline_closed_at IS NOT NULL
            OR ('.$pending->toSql().') = 0 THEN ('.$latest->toSql().') END)';
    }

    public static function calendarQuery(string $today): Builder
    {
        $dueOn = self::calendarDueOnSql();
        $query = self::deadlines()
            ->select('records.id', 'records.subject', 'records.record_type', 'issued.registration_number', 'records.deadline_closed_at')
            ->selectRaw("$dueOn AS due_on, DATEDIFF($dueOn, ?) AS days_left", [$today])
            ->whereRaw("$dueOn IS NOT NULL");

        return self::withReplyCompletion($query);
    }

    public static function forRecord(int $id): ?array
    {
        $today = self::today();
        $row = self::calendarQuery($today)->where('records.id', $id)->first();

        return $row === null ? null : self::presentDeadline($row, $today);
    }

    public static function presentDeadline(object $row, string $today): array
    {
        $daysLeft = (int) $row->days_left;
        $window = self::defaultDays();
        $status = match (true) {
            $row->deadline_closed_at !== null => 'closed',
            $row->reply_completed_on !== null => 'complete',
            $daysLeft < 0 => 'overdue',
            $daysLeft <= $window => 'soon',
            default => 'later',
        };

        return [
            'due_on' => $row->due_on,
            'days_left' => $daysLeft,
            'today' => $today,
            'alert_days' => $window,
            'status' => $status,
        ];
    }

    /** The date when the required replies were complete, independent of manual closure. */
    public static function withReplyCompletion(Builder $query): Builder
    {
        $tracked = CircularRecipients::completedOn();
        $legacy = self::legacyReplies()->selectRaw('MIN(COALESCE(replies.received_on, DATE(replies.created_at)))');

        return $query->selectRaw('CASE WHEN records.tracks_circular_replies THEN ('.$tracked->toSql().')
            ELSE ('.$legacy->toSql().') END AS reply_completed_on', [...$tracked->getBindings(), ...$legacy->getBindings()]);
    }

    private static function legacyReplies(): Builder
    {
        return DB::table('record_reply_links as links')
            ->join('correspondence_records as replies', 'replies.id', '=', 'links.reply_record_id')
            ->whereColumn('links.target_record_id', 'records.id');
    }

    /** @return array{days: int, today: string, counts: array{overdue: int, due_soon: int, total: int}, items: list<array>} */
    public static function summary(?int $days = null): array
    {
        $days ??= self::defaultDays();
        $today = self::today();
        $dueOn = self::dueOnSql();
        $items = self::openDeadlines()
            ->leftJoin('organizations', 'organizations.id', '=', 'records.organization_id')
            ->whereRaw("$dueOn <= DATE_ADD(?, INTERVAL ? DAY)", [$today, $days])
            ->orderBy('due_on')->orderBy('records.id')
            ->select('records.id', 'records.subject', 'records.record_type', 'issued.registration_number',
                'issued.archive_year', 'organizations.name as organization', 'records.tracks_circular_replies')
            ->selectRaw("$dueOn AS due_on")
            ->selectSub(CircularRecipients::pendingCount(), 'pending_recipients')
            ->selectRaw("DATEDIFF($dueOn, ?) AS days_left", [$today])
            ->get()
            ->map(fn ($item) => (array) $item + ['overdue' => $item->days_left < 0])
            ->map(function ($item) {
                $item['days_left'] = (int) $item['days_left'];
                $item['pending_recipients'] = $item['tracks_circular_replies'] ? (int) $item['pending_recipients'] : null;
                unset($item['tracks_circular_replies']);

                return $item;
            })->all();
        $overdue = count(array_filter($items, fn ($item) => $item['overdue']));

        return [
            'days' => $days,
            'today' => $today,
            'counts' => ['overdue' => $overdue, 'due_soon' => count($items) - $overdue, 'total' => count($items)],
            'items' => $items,
        ];
    }
}
