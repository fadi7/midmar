<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Permanent deletion of records and their items. Nothing approved or issued can be deleted,
 * except by a system admin signed in with Google Authenticator, who may delete anything with its files.
 * Every deletion leaves one row in deletion_log, the only trace once the record's events are gone.
 *
 * Who: data entry, approvers and admins (the `delete` gate). AI agents only for items they entered
 * themselves, within archive.agent_delete_window_minutes, never on an issued record and never on a
 * record that holds a registration number (keeps official numbering gap-free).
 */
class Deletion
{
    public static function record(User $user, int $id): void
    {
        $files = DB::transaction(function () use ($user, $id) {
            $record = DB::table('correspondence_records')->where('id', $id)->lockForUpdate()->first();
            abort_if($record === null, 404);
            if (! $user->canDeleteAnything()) {
                abort_if($record->approval_status === 'approved' || self::issuedOrReserved($id), 409,
                    'لا يمكن حذف كتاب معتمد أو صادر.');
                // A numbered incoming record stays so the registration sequence has no gaps (only an admin with two-factor may break it).
                abort_if($record->incoming_number !== null, 409,
                    'لا يمكن حذف وارد له رقم قيد، حفاظًا على تسلسل الأرقام.');
                self::authorizeAgent($user, 'correspondence_records', $record, $id);
            }
            $number = DB::table('issue_reservations')->where('record_id', $id)->value(DB::raw("CONCAT(registration_number, '/', archive_year)"));

            $files = [
                ...DB::table('attachments')->where('record_id', $id)->pluck('storage_key'),
                ...DB::table('issued_document_versions')->where('record_id', $id)->pluck('storage_key'),
            ];
            // Issued documents (admins with two-factor only): the issuance and its reservation go too; its QR link stops verifying.
            DB::table('issuances')->where('supersedes_record_id', $id)->update(['supersedes_record_id' => null]);
            DB::table('issuances')->where('record_id', $id)->delete();
            DB::table('issue_reservations')->where('record_id', $id)->delete();
            DB::table('record_events')->where('record_id', $id)->delete();
            DB::table('notes')->where('record_id', $id)->delete();
            DB::table('attachments')->where('record_id', $id)->delete();
            DB::table('record_tag')->where('record_id', $id)->delete();
            DB::table('record_reply_links')->where('reply_record_id', $id)->orWhere('target_record_id', $id)->delete();
            DB::table('deadline_extensions')->where('record_id', $id)->delete();
            DB::table('correspondence_records')->where('id', $id)->delete();
            self::log($user, 'record', $id, $record, $record->subject, $number);

            return $files;
        });
        self::deleteFiles($files);
    }

    public static function attachment(User $user, int $recordId, int $attachmentId): void
    {
        $files = DB::transaction(function () use ($user, $recordId, $attachmentId) {
            $record = DB::table('correspondence_records')->where('id', $recordId)->lockForUpdate()->first();
            $attachment = DB::table('attachments')->where('record_id', $recordId)->where('id', $attachmentId)->first();
            abort_if($record === null || $attachment === null, 404);
            if ($user->canDeleteAnything()) {
                abort_if(DB::table('issuances')->where('final_attachment_id', $attachmentId)->exists(), 409,
                    'هذا هو ملف الكتاب الصادر نفسه؛ لحذفه احذف الكتاب كاملًا.');
            } else {
                abort_if($record->approval_status === 'approved' || self::issuedOrReserved($recordId), 409,
                    'لا يمكن حذف مرفقات كتاب معتمد أو صادر.');
                self::authorizeAgent($user, 'attachments', $attachment, $recordId);
            }

            DB::table('attachments')->where('id', $attachmentId)->delete();
            RecordEvents::log($recordId, $user->id, 'attachment_deleted',
                ['attachment_id' => $attachmentId, 'original_name' => $attachment->original_name]);
            self::log($user, 'attachment', $attachmentId, $record, $attachment->original_name);

            return [$attachment->storage_key];
        });
        self::deleteFiles($files);
    }

    public static function note(User $user, int $recordId, int $noteId): void
    {
        DB::transaction(function () use ($user, $recordId, $noteId) {
            $record = DB::table('correspondence_records')->where('id', $recordId)->lockForUpdate()->first();
            $note = DB::table('notes')->where('record_id', $recordId)->where('id', $noteId)->first();
            abort_if($record === null || $note === null, 404);
            self::authorizeAgent($user, 'notes', $note, $recordId);

            DB::table('record_events')->where('note_id', $noteId)->delete();
            DB::table('notes')->where('id', $noteId)->delete();
            RecordEvents::log($recordId, $user->id, 'note_deleted', ['note_id' => $noteId]);
            self::log($user, 'note', $noteId, $record, RichText::plainText($note->body));
        });
    }

    /**
     * Removes one entry from a record's history: system admins with two-factor only.
     * A note's own entry goes through note() so the note is removed with it. Only deletion_log keeps a trace.
     */
    public static function event(User $user, int $recordId, int $eventId): void
    {
        abort_unless($user->canDeleteAnything(), 403, 'حذف أحداث السجل من صلاحية مدير النظام بعد تفعيل التحقق بخطوتين.');
        DB::transaction(function () use ($user, $recordId, $eventId) {
            $record = DB::table('correspondence_records')->where('id', $recordId)->lockForUpdate()->first();
            $event = DB::table('record_events')->where('record_id', $recordId)->where('id', $eventId)->first();
            abort_if($record === null || $event === null, 404);
            abort_if($event->note_id !== null, 409, 'هذا الحدث ملاحظة؛ احذف الملاحظة نفسها.');

            DB::table('record_events')->where('id', $eventId)->delete();
            self::log($user, 'event', $eventId, $record, $event->event_type);
        });
    }

    public static function windowMinutes(): int
    {
        return max(0, (int) config('archive.agent_delete_window_minutes', 10));
    }

    /** Agents: own entries only, within the time window, never on an issued record. */
    private static function authorizeAgent(User $user, string $table, object $item, int $recordId): void
    {
        if (! $user->is_agent) {
            return;
        }
        abort_unless((int) $item->created_by === (int) $user->id, 403, 'لا يمكن للوكيل الذكي حذف عنصر لم يُدخله بنفسه.');
        $window = self::windowMinutes();
        // UNIX_TIMESTAMP() reads created_at in the connection's time zone, so the age is right whatever the DB zone.
        $createdAt = (int) DB::table($table)->where('id', $item->id)->value(DB::raw('UNIX_TIMESTAMP(created_at)'));
        abort_if(now()->getTimestamp() - $createdAt >= $window * 60, 403, "لا يمكن الحذف بعد مرور $window دقائق على الإدخال.");
        abort_if(self::issuedOrReserved($recordId), 403, 'لا يمكن للوكيل الذكي حذف ما يخص كتابًا صادرًا.');
    }

    private static function issuedOrReserved(int $recordId): bool
    {
        return DB::table('issuances')->where('record_id', $recordId)->exists()
            || DB::table('issue_reservations')->where('record_id', $recordId)->exists();
    }

    private static function log(User $user, string $itemType, int $itemId, object $record, ?string $label, ?string $number = null): void
    {
        $token = $user->currentAccessToken();
        $number ??= $record->incoming_number !== null ? $record->incoming_number.'/'.$record->incoming_year : null;
        DB::table('deletion_log')->insert([
            'item_type' => $itemType,
            'item_id' => $itemId,
            'record_type' => $record->record_type,
            'record_id' => $record->id,
            'label' => mb_substr(trim((string) $label), 0, 512),
            'number' => $number,
            'actor_id' => $user->id,
            'via_agent' => (bool) $user->is_agent,
            'access_token_name' => $token instanceof PersonalAccessToken ? mb_substr($token->name, 0, 255) : null,
        ]);
    }

    /** @param  list<string>  $keys */
    private static function deleteFiles(array $keys): void
    {
        foreach ($keys as $key) {
            try {
                Storage::disk('local')->delete($key);
            } catch (\Throwable $failure) {
                report($failure);
            }
        }
    }
}
