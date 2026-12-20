<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Replies are links between two records (record_reply_links), many-to-many:
 * (a) an incoming record replies to an issued outgoing letter or an issued circular;
 * (b) an outgoing letter (any state) replies to an incoming record.
 * Each change is logged on both records ('reply_linked' / 'reply_unlinked').
 */
class ReplyLinks
{
    /** Throws a 422 on $field unless $replyId may reply to $targetId. */
    public static function assertPair(int $replyId, int $targetId, string $field): void
    {
        $fail = fn (string $message) => throw ValidationException::withMessages([$field => $message]);
        if ($replyId === $targetId) {
            $fail('لا يمكن ربط المعاملة بنفسها.');
        }
        $records = DB::table('correspondence_records')->whereIn('id', [$replyId, $targetId])->pluck('record_type', 'id');
        $reply = $records[$replyId] ?? null;
        $target = $records[$targetId] ?? null;
        if ($reply === null || $target === null) {
            $fail('المعاملة المحددة غير موجودة.');
        }

        if ($reply === 'incoming') {
            if ($target === 'incoming') {
                $fail('الوارد يكون ردًا على كتاب صادر أو تعميم فقط.');
            }
            if (! DB::table('issuances')->where('record_id', $targetId)->exists()) {
                $fail('لا يمكن الربط إلا بكتاب صادر أو تعميم تم إصداره.');
            }
        } elseif ($reply === 'outgoing') {
            if ($target !== 'incoming') {
                $fail('الكتاب الصادر يكون ردًا على معاملة واردة فقط.');
            }
        } else {
            $fail('التعميم لا يكون ردًا على معاملة.');
        }
    }

    /**
     * Checks reply_to_ids of a record that is being created ($replyType: incoming or outgoing),
     * before its id exists. Errors land on "$field.$index".
     *
     * @param  list<int>  $targetIds
     */
    public static function assertTargetsFor(string $replyType, array $targetIds, string $field = 'reply_to_ids'): void
    {
        $records = DB::table('correspondence_records')->whereIn('id', $targetIds ?: [0])->pluck('record_type', 'id');
        $issued = DB::table('issuances')->whereIn('record_id', $targetIds ?: [0])->pluck('record_id')->map(fn ($id) => (int) $id)->all();
        $errors = [];
        foreach (array_values($targetIds) as $index => $targetId) {
            $target = $records[$targetId] ?? null;
            $message = match (true) {
                $target === null => 'المعاملة المحددة غير موجودة.',
                $replyType === 'incoming' && $target === 'incoming' => 'الوارد يكون ردًا على كتاب صادر أو تعميم فقط.',
                $replyType === 'incoming' && ! in_array($targetId, $issued, true) => 'لا يمكن الربط إلا بكتاب صادر أو تعميم تم إصداره.',
                $replyType === 'outgoing' && $target !== 'incoming' => 'الكتاب الصادر يكون ردًا على معاملة واردة فقط.',
                default => null,
            };
            if ($message !== null) {
                $errors["$field.$index"] = $message;
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Creates the link (call inside a transaction, after assertPair).
     *
     * @return array{link: object, created: bool}
     */
    public static function link(int $replyId, int $targetId, int $actorId): array
    {
        $created = DB::table('record_reply_links')->insertOrIgnore([
            'reply_record_id' => $replyId,
            'target_record_id' => $targetId,
            'created_by' => $actorId,
        ]) === 1;
        if ($created) {
            self::logBoth('reply_linked', $replyId, $targetId, $actorId);
        }
        $link = DB::table('record_reply_links')->where('reply_record_id', $replyId)->where('target_record_id', $targetId)
            ->first(['id', 'reply_record_id', 'target_record_id', 'created_by', 'created_at']);

        return ['link' => $link, 'created' => $created];
    }

    /** Removes the link between two records, whichever replies to which. */
    public static function unlink(int $firstId, int $secondId, int $actorId): bool
    {
        $links = DB::table('record_reply_links')
            ->where(fn ($q) => $q->where('reply_record_id', $firstId)->where('target_record_id', $secondId))
            ->orWhere(fn ($q) => $q->where('reply_record_id', $secondId)->where('target_record_id', $firstId))
            ->lockForUpdate()->get();
        foreach ($links as $link) {
            DB::table('record_reply_links')->where('id', $link->id)->delete();
            self::logBoth('reply_unlinked', (int) $link->reply_record_id, (int) $link->target_record_id, $actorId);
        }

        return $links->isNotEmpty();
    }

    /** Records that reply to $recordId ('received') or that $recordId replies to ('in_reply_to'). */
    public static function related(int $recordId, string $direction): array
    {
        $received = $direction === 'received';

        return DB::table('record_reply_links as links')
            ->join('correspondence_records as records', 'records.id', '=', $received ? 'links.reply_record_id' : 'links.target_record_id')
            ->leftJoin('organizations', 'organizations.id', '=', 'records.organization_id')
            ->leftJoin('issuances', 'issuances.record_id', '=', 'records.id')
            ->leftJoin('issue_reservations as reservations', 'reservations.record_id', '=', 'records.id')
            ->where($received ? 'links.target_record_id' : 'links.reply_record_id', $recordId)
            ->select('records.id', 'records.record_type', 'records.subject', 'records.organization_id',
                'organizations.name as organization', 'organizations.logo_path', 'organizations.logo_storage_key',
                'issuances.issued_at', 'links.created_at as linked_at')
            ->selectRaw('COALESCE(records.incoming_number, reservations.registration_number) AS number')
            ->selectRaw('COALESCE(records.incoming_year, reservations.archive_year) AS year')
            ->selectRaw('COALESCE(records.received_on, reservations.document_date, records.draft_document_date) AS date')
            ->selectRaw("(SELECT a.id FROM attachments a WHERE a.record_id = records.id AND a.attachment_role = 'main' LIMIT 1) AS main_attachment_id")
            ->selectRaw("(SELECT a.media_type FROM attachments a WHERE a.record_id = records.id AND a.attachment_role = 'main' LIMIT 1) AS main_attachment_type")
            ->orderByRaw('COALESCE(records.received_on, reservations.document_date, records.draft_document_date)')->orderBy('records.id')
            ->get()
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'record_type' => $row->record_type,
                'number' => $row->number === null ? null : (int) $row->number,
                'year' => $row->year === null ? null : (int) $row->year,
                'subject' => $row->subject,
                'date' => $row->date,
                'organization_id' => $row->organization_id === null ? null : (int) $row->organization_id,
                'organization' => $row->organization,
                'organization_logo_url' => OrganizationLogo::url($row->organization_id, $row->logo_path, $row->logo_storage_key),
                'main_attachment_id' => $row->main_attachment_id === null ? null : (int) $row->main_attachment_id,
                'main_attachment_type' => $row->main_attachment_type,
                'issued_at' => $row->issued_at,
                'linked_at' => $row->linked_at,
            ])->all();
    }

    private static function logBoth(string $type, int $replyId, int $targetId, int $actorId): void
    {
        $values = ['reply_record_id' => $replyId, 'target_record_id' => $targetId];
        RecordEvents::log($replyId, $actorId, $type, $values);
        RecordEvents::log($targetId, $actorId, $type, $values);
    }
}
