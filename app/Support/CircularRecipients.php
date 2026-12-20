<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CircularRecipients
{
    /** Called under the circular's row lock when it is marked sent. */
    public static function snapshot(int $id): int
    {
        return DB::table('circular_recipients')->insertUsing(
            ['record_id', 'organization_id', 'organization_name'],
            DB::table('organizations')->where('is_arab_federation', true)->selectRaw('? AS record_id, id, name', [$id]),
        );
    }

    public static function forRecord(int $id, ?string $globalDueOn, bool $closed): array
    {
        $history = DB::table('circular_recipient_extensions')->where('record_id', $id)->orderByDesc('id')
            ->get(['id', 'organization_id', 'previous_due_on', 'new_due_on', 'reason', 'created_at'])
            ->groupBy('organization_id');

        $linked = self::linkedReplies()->orderBy('replies.received_on')->orderBy('replies.id')->limit(1);

        return DB::table('circular_recipients as recipients')->where('recipients.record_id', $id)
            ->select('recipients.*')
            ->selectSub((clone $linked)->select('replies.received_on'), 'linked_reply_on')
            ->selectSub((clone $linked)->selectRaw("CONCAT(replies.incoming_number, '/', replies.incoming_year)"), 'linked_reply_reference')
            ->selectSub((clone $linked)->select('replies.received_via'), 'linked_reply_method')
            ->selectSub((clone $linked)->select('replies.id'), 'linked_reply_id')
            ->orderBy('recipients.organization_name')
            ->get()->map(function ($row) use ($globalDueOn, $closed, $history) {
                $dueOn = max($globalDueOn, $row->individual_due_on);
                $replied = $row->manual_reply_on !== null || $row->linked_reply_on !== null;
                $exempt = $row->exempt_on !== null;

                return [
                    'organization_id' => (int) $row->organization_id,
                    'organization_name' => $row->organization_name,
                    'manual_reply_on' => $row->manual_reply_on,
                    'reply_method' => $row->reply_method,
                    'reply_reference' => $row->reply_reference,
                    'reply_note' => $row->reply_note,
                    'linked_reply_on' => $row->linked_reply_on,
                    'linked_reply_reference' => $row->linked_reply_reference,
                    'linked_reply_method' => $row->linked_reply_method,
                    'linked_reply_id' => $row->linked_reply_id === null ? null : (int) $row->linked_reply_id,
                    'due_on' => $dueOn,
                    'replied' => $replied,
                    'exempt' => $exempt,
                    'exemption_reason' => $row->exemption_reason,
                    'overdue' => ! $closed && ! $exempt && ! $replied && $dueOn !== null && $dueOn < DeadlineAlerts::today(),
                    'deadline_extensions' => $history->get($row->organization_id, collect())->all(),
                ];
            })->all();
    }

    public static function update(int $id, int $organizationId, array $data, int $actorId): void
    {
        DB::transaction(function () use ($id, $organizationId, $data, $actorId) {
            $record = DB::table('correspondence_records')->where('id', $id)->lockForUpdate()->first();
            abort_unless($record?->tracks_circular_replies && $record->requires_reply, 404);

            $recipient = DB::table('circular_recipients')->where('record_id', $id)->where('organization_id', $organizationId);
            $previous = $recipient->first();
            abort_if($previous === null, 404);
            $identity = ['organization_id' => $organizationId, 'organization_name' => $previous->organization_name];

            $reply = self::replyChanges($previous, $data);
            self::apply($recipient, $previous, $reply, $id, $actorId, 'circular_recipient_reply_changed', $identity);
            $exemption = self::exemptionChanges($previous, $data);
            self::apply($recipient, $previous, $exemption, $id, $actorId, 'circular_recipient_exemption_changed', $identity);
            if (isset($data['new_due_on'])) {
                abort_if($record->deadline_closed_at !== null, 409, 'لا يمكن تمديد مهلة أغلقت يدويًا.');
                self::extend($id, $recipient, $previous, $data, $actorId, $identity);
            }
        });
    }

    private static function replyChanges(object $previous, array $data): array
    {
        $metadata = array_intersect_key($data, array_flip(['reply_method', 'reply_reference', 'reply_note']));
        $replied = (bool) ($data['replied'] ?? ($previous->manual_reply_on !== null));
        if ($replied) {
            return $metadata + ['manual_reply_on' => $data['manual_reply_on'] ?? $previous->manual_reply_on ?? DeadlineAlerts::today()];
        }
        if (! array_key_exists('replied', $data)) {
            if ($metadata !== [] || isset($data['manual_reply_on'])) {
                throw ValidationException::withMessages(['replied' => 'سجل الرد قبل إضافة تفاصيله.']);
            }

            return [];
        }

        return ['manual_reply_on' => null, 'reply_method' => null, 'reply_reference' => null, 'reply_note' => null];
    }

    private static function exemptionChanges(object $previous, array $data): array
    {
        if (! array_key_exists('exempt', $data)) {
            return [];
        }
        if (! $data['exempt']) {
            return ['exempt_on' => null, 'exemption_reason' => null];
        }
        $reason = $data['exemption_reason'] ?? $previous->exemption_reason;
        if (trim($reason ?? '') === '') {
            throw ValidationException::withMessages(['exemption_reason' => 'اكتب سبب الإعفاء من الرد.']);
        }

        return ['exempt_on' => $previous->exempt_on ?? DeadlineAlerts::today(), 'exemption_reason' => $reason];
    }

    private static function apply(Builder $recipient, object $previous, array $data, int $id, int $actorId, string $event, array $identity): void
    {
        $changes = array_filter($data, fn ($value, $key) => $value !== $previous->$key, ARRAY_FILTER_USE_BOTH);
        if ($changes !== []) {
            $recipient->update($changes);
            RecordEvents::log($id, $actorId, $event, $identity + $changes, array_intersect_key((array) $previous, $changes));
        }
    }

    private static function extend(int $id, Builder $recipient, object $previous, array $data, int $actorId, array $identity): void
    {
        $globalDueOn = DB::table('current_deadlines')->where('record_id', $id)->value('due_on');
        $previousDueOn = max($globalDueOn, $previous->individual_due_on);
        if ($previousDueOn !== null && $data['new_due_on'] <= $previousDueOn) {
            throw ValidationException::withMessages(['new_due_on' => 'المهلة الجديدة لازم تكون بعد المهلة الحالية للاتحاد.']);
        }
        $changes = array_intersect_key($data, ['new_due_on' => true]) + ['reason' => $data['extension_reason']];
        $recipient->update(['individual_due_on' => $data['new_due_on']]);
        DB::table('circular_recipient_extensions')->insert($changes + [
            'record_id' => $id,
            'organization_id' => $previous->organization_id,
            'previous_due_on' => $previousDueOn,
            'created_by' => $actorId,
        ]);
        RecordEvents::log($id, $actorId, 'circular_recipient_deadline_extended', $identity + $changes, ['due_on' => $previousDueOn]);
    }

    /** Uses the outer record alias "records". */
    public static function pendingCount(): Builder
    {
        return self::pending()->selectRaw('COUNT(*)');
    }

    /** Uses the outer record alias "records" and global deadline alias "deadlines". */
    public static function earliestPendingDueOn(): Builder
    {
        return self::pending()->selectRaw('MIN('.self::effectiveDueOn().')');
    }

    public static function overdueCount(): Builder
    {
        return self::pending()->whereNull('records.deadline_closed_at')
            ->whereRaw(self::effectiveDueOn().' < ?', [DeadlineAlerts::today()])->selectRaw('COUNT(*)');
    }

    private static function effectiveDueOn(): string
    {
        return 'CASE
            WHEN recipients.individual_due_on IS NULL THEN deadlines.due_on
            WHEN deadlines.due_on IS NULL THEN recipients.individual_due_on
            ELSE GREATEST(deadlines.due_on, recipients.individual_due_on)
        END';
    }

    private static function pending(): Builder
    {
        return self::forOuterRecord()->whereNull('recipients.exempt_on')->whereNull('recipients.manual_reply_on')
            ->whereNotExists(self::linkedReplies()->selectRaw('1'));
    }

    public static function federationStats(string $from, string $today): array
    {
        $replied = '(recipients.manual_reply_on IS NOT NULL OR linked_reply_on IS NOT NULL)';
        $pending = "recipients.exempt_on IS NULL AND NOT $replied AND records.deadline_closed_at IS NULL";

        return self::withLinkedReplyDates(DB::table('circular_recipients as recipients'))
            ->join('organizations', 'organizations.id', '=', 'recipients.organization_id')
            ->join('correspondence_records as records', 'records.id', '=', 'recipients.record_id')
            ->join('issue_reservations as issued', 'issued.record_id', '=', 'records.id')
            ->leftJoin('current_deadlines as deadlines', 'deadlines.record_id', '=', 'records.id')
            ->whereBetween('issued.document_date', [$from, $today])
            ->groupBy('organizations.id', 'organizations.name')
            ->orderBy('organizations.name')
            ->select('organizations.id as organization_id', 'organizations.name as organization_name')
            ->selectRaw('COUNT(*) AS circulars, SUM(recipients.exempt_on IS NOT NULL) AS exempt')
            ->selectRaw("SUM(recipients.exempt_on IS NULL AND $replied) AS replied, SUM($pending) AS pending")
            ->selectRaw('SUM(CASE WHEN '.$pending.' AND ('.self::effectiveDueOn().') < ? THEN 1 ELSE 0 END) AS overdue', [$today])
            ->get()->map(function ($row) {
                $required = $row->circulars - $row->exempt;

                return [
                    'organization_id' => (int) $row->organization_id,
                    'organization_name' => $row->organization_name,
                    'circulars' => (int) $row->circulars,
                    'exempt' => (int) $row->exempt,
                    'required' => $required,
                    'replied' => (int) $row->replied,
                    'pending' => (int) $row->pending,
                    'overdue' => (int) $row->overdue,
                    'closed_without_reply' => $required - $row->replied - $row->pending,
                    'rate' => $required === 0 ? null : round($row->replied / $required, 3),
                ];
            })->all();
    }

    /** Late replies remain late when other recipients had an extension. */
    public static function lateReply(): Builder
    {
        return self::withLinkedReplyDates(self::forOuterRecord())
            ->whereNull('recipients.exempt_on')
            ->whereRaw('('.self::replyDateSql().') > ('.self::effectiveDueOn().')')
            ->selectRaw('1')->limit(1);
    }

    /** Date when all tracked recipients had replied. Uses the outer record alias "records". */
    public static function completedOn(): Builder
    {
        $replyDate = 'COALESCE(recipients.exempt_on, '.self::replyDateSql().')';

        return self::withLinkedReplyDates(self::forOuterRecord())->selectRaw("MAX($replyDate)")
            ->havingRaw("COUNT(*) = COUNT($replyDate)");
    }

    private static function replyDateSql(): string
    {
        return 'CASE
            WHEN manual_reply_on IS NULL THEN linked_reply_on
            WHEN linked_reply_on IS NULL THEN manual_reply_on
            ELSE LEAST(manual_reply_on, linked_reply_on)
        END';
    }

    private static function withLinkedReplyDates(Builder $query): Builder
    {
        return $query->leftJoinSub(DB::table('record_reply_links as links')
            ->join('correspondence_records as replies', 'replies.id', '=', 'links.reply_record_id')
            ->where('replies.record_type', 'incoming')
            ->groupBy('links.target_record_id', 'replies.organization_id')
            ->select('links.target_record_id', 'replies.organization_id')
            ->selectRaw('MIN(replies.received_on) AS linked_reply_on'), 'linked', function ($join) {
                $join->on('linked.target_record_id', '=', 'recipients.record_id')
                    ->on('linked.organization_id', '=', 'recipients.organization_id');
            });
    }

    private static function forOuterRecord(): Builder
    {
        return DB::table('circular_recipients as recipients')->whereColumn('recipients.record_id', 'records.id');
    }

    private static function linkedReplies(): Builder
    {
        return DB::table('record_reply_links as links')
            ->join('correspondence_records as replies', 'replies.id', '=', 'links.reply_record_id')
            ->whereRaw("replies.record_type = 'incoming'")
            ->whereColumn('links.target_record_id', 'recipients.record_id')
            ->whereColumn('replies.organization_id', 'recipients.organization_id');
    }
}
