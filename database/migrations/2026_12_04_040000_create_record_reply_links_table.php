<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every reply is now a link between two records:
 * an incoming record answering an issued outgoing letter or circular, or an outgoing letter answering an incoming record.
 * Manual replies are converted (letter replies become links, the rest become notes) and the replies table is dropped.
 */
return new class extends Migration
{
    private const CHANNELS = ['email' => 'بريد إلكتروني', 'outgoing' => 'كتاب صادر', 'other' => 'أخرى'];

    public function up(): void
    {
        DB::statement(<<<'SQL'
CREATE TABLE record_reply_links (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    reply_record_id BIGINT UNSIGNED NOT NULL,
    target_record_id BIGINT UNSIGNED NOT NULL,
    created_by BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    UNIQUE (reply_record_id, target_record_id),
    INDEX (target_record_id),
    CONSTRAINT record_reply_links_not_self CHECK (reply_record_id <> target_record_id),
    FOREIGN KEY (reply_record_id) REFERENCES correspondence_records(id),
    FOREIGN KEY (target_record_id) REFERENCES correspondence_records(id),
    FOREIGN KEY (created_by) REFERENCES users(id)
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        if (DB::getSchemaBuilder()->hasTable('replies')) {
            $this->convertReplies();
        }
    }

    public function down(): void
    {
        throw new LogicException('Manual replies were converted to links and notes. Restore a backup to reverse this migration.');
    }

    /** Converts the old manual replies (letter replies become links, the rest notes), then drops the table. */
    public function convertReplies(): void
    {
        $replies = DB::table('replies as replies')
            ->join('correspondence_records as records', 'records.id', '=', 'replies.record_id')
            ->leftJoin('organizations as respondents', 'respondents.id', '=', 'replies.respondent_organization_id')
            ->orderBy('replies.id')
            ->get(['replies.*', 'records.record_type as target_type', 'records.created_by as record_creator',
                'respondents.name as respondent_organization']);

        foreach ($replies as $reply) {
            $actor = $reply->created_by ?? $reply->record_creator;
            if ($reply->channel === 'outgoing' && $reply->outgoing_record_id !== null && $reply->target_type === 'incoming') {
                DB::table('record_reply_links')->insertOrIgnore([
                    'reply_record_id' => $reply->outgoing_record_id,
                    'target_record_id' => $reply->record_id,
                    'created_by' => $actor,
                    'created_at' => $reply->created_at,
                ]);

                continue;
            }

            $parts = array_filter([
                self::CHANNELS[$reply->channel] ?? $reply->channel,
                $reply->replied_on,
                trim(implode(' / ', array_filter([$reply->respondent_name, $reply->respondent_organization]))) ?: null,
                $reply->email_reference,
            ]);
            $text = 'رد مسجل سابقًا: '.implode(' · ', $parts).' — '.$reply->summary;
            $noteId = DB::table('notes')->insertGetId([
                'record_id' => $reply->record_id,
                'body' => $text,
                'created_at' => $reply->created_at,
                'created_by' => $actor,
            ]);
            DB::table('record_events')->insert([
                'record_id' => $reply->record_id,
                'actor_id' => $actor,
                'event_type' => 'note_added',
                'note_id' => $noteId,
                'note_text' => $text,
            ]);
        }

        DB::statement('DROP TABLE replies');
    }
};
