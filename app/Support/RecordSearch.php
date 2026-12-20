<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The filtered record list shared by GET /api/records and the Excel export.
 *
 * Text search: words of at least innodb_ft_min_token_size letters use the FULLTEXT(subject, body_text)
 * index (boolean mode, prefix match); body_text is the plain text of the (possibly HTML) body.
 * Shorter words, numbers and symbols fall back to LIKE on subject and body_text. Organization names,
 * source numbers and registration numbers are always matched with LIKE.
 * InnoDB indexes full-text changes at commit.
 */
class RecordSearch
{
    private const DIGITS = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];

    private static ?int $minTokenSize = null;

    /** @var list<string>|null */
    private static ?array $stopwords = null;

    public static function query(array $filters, User $user): Builder
    {
        $query = DB::table('correspondence_records as records')
            ->leftJoin('organizations as organizations', 'organizations.id', '=', 'records.organization_id')
            ->leftJoin('issuances as issuances', 'issuances.record_id', '=', 'records.id')
            ->leftJoin('issue_reservations as reservations', 'reservations.record_id', '=', 'records.id')
            ->select('records.id', 'records.subject', 'records.record_type', 'records.received_on',
                'organizations.name as organization', 'issuances.issued_at',
                'reservations.document_date', 'records.draft_document_date', 'records.incoming_status', 'records.sent_at',
                'records.approval_status', 'records.approval_submitted_at', 'records.source_document_number',
                'records.organization_id', 'organizations.logo_path', 'organizations.logo_storage_key')
            ->selectRaw('COALESCE(records.incoming_number, reservations.registration_number) AS registration_number')
            ->selectRaw('COALESCE(records.incoming_year, reservations.archive_year) AS number_year')
            ->selectRaw("(SELECT a.id FROM attachments a WHERE a.record_id = records.id AND a.attachment_role = 'main' LIMIT 1) AS main_attachment_id")
            ->selectRaw("(SELECT a.media_type FROM attachments a WHERE a.record_id = records.id AND a.attachment_role = 'main' LIMIT 1) AS main_attachment_type")
            ->selectRaw('(SELECT COUNT(*) FROM attachments a WHERE a.record_id = records.id) AS attachments_count')
            ->selectRaw('(SELECT COUNT(*) FROM record_reply_links l WHERE l.target_record_id = records.id) AS reply_count');

        $date = 'COALESCE(records.received_on, reservations.document_date, records.draft_document_date)';
        if (! empty($filters['date_from'])) {
            $query->whereRaw("$date >= ?", [$filters['date_from']]);
        }
        if (! empty($filters['date_to'])) {
            $query->whereRaw("$date <= ?", [$filters['date_to']]);
        }
        if (! empty($filters['organization_id'])) {
            $query->where('records.organization_id', $filters['organization_id']);
        }
        if (! empty($filters['received_via'])) {
            $query->where('records.received_via', $filters['received_via']);
        }
        if (! empty($filters['year'])) {
            $query->whereRaw('COALESCE(records.incoming_year, reservations.archive_year, YEAR(records.draft_document_date), YEAR(records.created_at)) = ?', [$filters['year']]);
        }
        if (! empty($filters['number'])) {
            $query->whereRaw('COALESCE(records.incoming_number, reservations.registration_number) = ?', [$filters['number']]);
        }
        if (isset($filters['has_attachments']) && $filters['has_attachments'] !== null) {
            $attachments = fn ($files) => $files->selectRaw('1')->from('attachments')->whereColumn('attachments.record_id', 'records.id');
            filter_var($filters['has_attachments'], FILTER_VALIDATE_BOOLEAN) ? $query->whereExists($attachments) : $query->whereNotExists($attachments);
        }
        // Same meaning as the interface's status badge.
        match ($filters['status'] ?? null) {
            'pending_archive' => $query->where('records.record_type', 'incoming')->where(fn ($q) => $q->where('records.incoming_status', '<>', 'archived')->orWhereNull('records.incoming_status')),
            'archived' => $query->where('records.record_type', 'incoming')->where('records.incoming_status', 'archived'),
            'sent' => $query->where('records.record_type', '<>', 'incoming')->whereNotNull('records.sent_at'),
            'issued' => $query->where('records.record_type', '<>', 'incoming')->whereNull('records.sent_at')->whereNotNull('issuances.record_id'),
            'draft' => $query->where('records.record_type', '<>', 'incoming')->whereNull('records.sent_at')->whereNull('issuances.record_id')
                ->where('records.approval_status', '<>', 'submitted'),
            'submitted' => $query->where('records.record_type', '<>', 'incoming')->whereNull('issuances.record_id')
                ->where('records.approval_status', 'submitted'),
            default => null,
        };

        if (! empty($filters['type'])) {
            $query->where('records.record_type', $filters['type']);
        }
        if (($filters['type'] ?? null) === 'circular') {
            $query->addSelect('records.tracks_circular_replies', 'records.deadline_closed_at')
                ->leftJoin('current_deadlines as deadlines', 'deadlines.record_id', '=', 'records.id')
                ->selectSub(CircularRecipients::pendingCount(), 'pending_recipients')
                ->selectSub(CircularRecipients::overdueCount(), 'overdue_recipients')
                ->selectSub(DB::table('circular_recipients')->whereColumn('record_id', 'records.id')->whereNull('exempt_on')->selectRaw('COUNT(*)'), 'required_recipients');
        }
        if (! empty($filters['issued'])) {
            $query->whereNotNull('issuances.record_id');
        }
        if (! empty($filters['approval_status'])) {
            $query->where('records.approval_status', $filters['approval_status']);
        }
        if (! empty($filters['awaiting_approval'])) {
            $query->where('records.approval_status', 'submitted');
            if (! $user->canApprove()) {
                $query->whereRaw('0 = 1');
            }
        }
        if (isset($filters['tag_id'])) {
            $query->whereExists(fn ($assignments) => $assignments->selectRaw('1')->from('organization_tag_assignments')
                ->whereColumn('organization_id', 'records.organization_id')
                ->where('tag_id', $filters['tag_id']));
        }
        if (isset($filters['record_tag_id'])) {
            $query->whereExists(fn ($tags) => $tags->selectRaw('1')->from('record_tag')
                ->whereColumn('record_tag.record_id', 'records.id')
                ->where('record_tag.tag_id', $filters['record_tag_id']));
        }
        foreach (['organization_tag_ids' => ['organization_tag_assignments', 'organization_id'], 'record_tag_ids' => ['record_tag', 'record_id']] as $filter => [$table, $key]) {
            foreach ($filters[$filter] ?? [] as $tagId) {
                $query->whereExists(fn ($tags) => $tags->selectRaw('1')->from($table)
                    ->whereColumn($key, $key === 'organization_id' ? 'records.organization_id' : 'records.id')
                    ->where('tag_id', $tagId));
            }
        }
        if (($filters['follow_up'] ?? null) === 'no_reply') {
            $query->where('records.requires_reply', true)->whereNotExists(fn ($links) => $links->selectRaw('1')->from('record_reply_links')->whereColumn('target_record_id', 'records.id'))
                ->whereNotExists(fn ($replies) => $replies->selectRaw('1')->from('circular_recipients')
                    ->whereColumn('record_id', 'records.id')->whereNotNull('manual_reply_on'));
        }
        if (($filters['follow_up'] ?? null) === 'needs_action') {
            $query->where(fn ($work) => $work
                ->where(fn ($incoming) => $incoming->where('records.record_type', 'incoming')->where(function ($pending) {
                    $pending->whereNull('records.incoming_status')->orWhere('records.incoming_status', '<>', 'archived')
                        ->orWhereNotExists(fn ($links) => $links->selectRaw('1')->from('record_reply_links')->whereColumn('target_record_id', 'records.id'));
                }))
                ->orWhere(fn ($draft) => $draft->where('records.record_type', '<>', 'incoming')->whereNull('records.sent_at'))
                ->orWhere(fn ($circular) => $circular->where('records.tracks_circular_replies', true)
                    ->whereNull('records.deadline_closed_at')
                    ->whereRaw('('.CircularRecipients::pendingCount()->toSql().') > 0', CircularRecipients::pendingCount()->getBindings()))
                ->orWhereIn('records.id', DeadlineAlerts::openDeadlines()->select('records.id')));
        }
        if (isset($filters['q']) && trim($filters['q']) !== '') {
            self::search($query, trim($filters['q']));
        }

        return match ($filters['sort'] ?? 'priority') {
            'newest' => $query->orderByDesc('records.id'),
            'oldest' => $query->orderBy('records.id'),
            'subject' => $query->orderBy('records.subject')->orderByDesc('records.id'),
            // Default: drafts first, then what still needs handling (incoming not archived, issued but not sent),
            // then the rest; within each group by number, latest year and highest number first.
            default => $query
                ->orderByRaw("CASE
                    WHEN records.record_type <> 'incoming' AND issuances.record_id IS NULL THEN 0
                    WHEN records.record_type = 'incoming' AND (records.incoming_status IS NULL OR records.incoming_status <> 'archived') THEN 1
                    WHEN records.record_type <> 'incoming' AND records.sent_at IS NULL THEN 1
                    ELSE 2 END")
                ->orderByRaw('COALESCE(records.incoming_year, reservations.archive_year) DESC')
                ->orderByRaw('COALESCE(records.incoming_number, reservations.registration_number) DESC')
                ->orderByDesc('records.id'),
        };
    }

    /** Replaces the helper columns of list rows with organization_logo_url and the record's tags. */
    public static function present(iterable $rows): array
    {
        $rows = collect($rows)->all();
        $tags = RecordTags::forRecords(array_map(fn ($row) => $row->id, $rows));
        foreach ($rows as $row) {
            OrganizationLogo::present($row);
            $row->tags = $tags[$row->id] ?? [];
            $row->main_attachment_id = $row->main_attachment_id === null ? null : (int) $row->main_attachment_id;
            $row->attachments_count = (int) $row->attachments_count;
            $row->reply_count = (int) $row->reply_count;
        }

        return $rows;
    }

    private static function search(Builder $query, string $text): void
    {
        $digits = self::latinDigits($text);
        if (preg_match('#^(\d{1,10})\s*[/／]\s*(\d{4})$#', $digits, $number)) {
            $query->whereRaw('COALESCE(records.incoming_number, reservations.registration_number) = ?', [(int) $number[1]])
                ->whereRaw('COALESCE(records.incoming_year, reservations.archive_year) = ?', [(int) $number[2]]);

            return;
        }

        $like = self::pattern($text);
        $fulltext = self::booleanQuery($text);
        $query->where(function ($query) use ($like, $fulltext, $text) {
            if ($fulltext !== null) {
                $query->whereRaw('MATCH (records.subject, records.body_text) AGAINST (? IN BOOLEAN MODE)', [$fulltext]);
            } else {
                $query->whereRaw("records.subject LIKE ? ESCAPE '!'", [$like])
                    ->orWhereRaw("records.body_text LIKE ? ESCAPE '!'", [$like]);
            }
            // Folded comparison: diacritics, alef/yeh variants and Arabic-Indic digits match their plain forms.
            if (preg_match('/[\p{Arabic}\d\x{0660}-\x{0669}\x{06F0}-\x{06F9}]/u', $text)) {
                foreach (['records.subject', 'records.body_text', 'organizations.name', 'records.source_document_number'] as $field) {
                    $query->orWhereRaw(self::normalizedSql($field)." LIKE ? ESCAPE '!'", [$like]);
                }
            }
            $query->orWhereExists(fn ($notes) => $notes->selectRaw('1')->from('notes')
                ->whereColumn('notes.record_id', 'records.id')
                ->whereRaw(self::normalizedSql("REGEXP_REPLACE(notes.body, '<[^>]+>', '')")." LIKE ? ESCAPE '!'", [$like]));
            $query->orWhereExists(fn ($events) => $events->selectRaw('1')->from('record_events')
                ->whereColumn('record_events.record_id', 'records.id')
                ->whereRaw(self::normalizedSql("REGEXP_REPLACE(CONCAT_WS(' ', event_type, note_text, JSON_REMOVE(new_values, '$.body', '$.body_text'), JSON_REMOVE(old_values, '$.body', '$.body_text')), '<[^>]+>', '')")." LIKE ? ESCAPE '!'", [$like]));
            $query->orWhereRaw("organizations.name LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("records.source_document_number LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("COALESCE(records.incoming_number, reservations.registration_number) LIKE ? ESCAPE '!'", [$like]);
        });
    }

    /** Arabic-Indic and Persian digits as 0-9. */
    public static function latinDigits(string $text): string
    {
        return strtr($text, self::DIGITS);
    }

    public static function normalize(string $text): string
    {
        return strtr(preg_replace('/[\x{0640}\x{064B}-\x{065F}\x{0670}]/u', '', self::latinDigits($text)), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي']);
    }

    private static function pattern(string $text): string
    {
        return '%'.strtr(self::normalize($text), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    private static function normalizedSql(string $value): string
    {
        // Only diacritics and tatweel are removed; the class must not reach U+0660-U+0669, the Arabic-Indic digits.
        $expression = "REGEXP_REPLACE($value, '[\\\\x{0640}\\\\x{064B}-\\\\x{065F}\\\\x{0670}]', '')";
        foreach (['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ي'] + self::DIGITS as $from => $to) {
            $expression = "REPLACE($expression, '$from', '$to')";
        }

        return $expression;
    }

    /** "+word*" for each word, or null when a word is too short, a stopword or not made of letters. */
    public static function booleanQuery(string $text): ?string
    {
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || count($words) > 10) {
            return null;
        }
        foreach ($words as $word) {
            if (! preg_match('/^\p{L}[\p{L}\p{M}]*$/u', $word)
                || mb_strlen($word) < self::minTokenSize()
                || in_array(mb_strtolower($word), self::stopwords(), true)) {
                return null;
            }
        }

        return implode(' ', array_map(fn ($word) => '+'.$word.'*', $words));
    }

    private static function minTokenSize(): int
    {
        if (self::$minTokenSize === null) {
            try {
                self::$minTokenSize = (int) DB::selectOne('SELECT @@innodb_ft_min_token_size AS size')->size;
            } catch (Throwable) {
                self::$minTokenSize = 3;
            }
        }

        return max(1, self::$minTokenSize);
    }

    /** @return list<string> */
    private static function stopwords(): array
    {
        if (self::$stopwords === null) {
            try {
                self::$stopwords = DB::table('information_schema.INNODB_FT_DEFAULT_STOPWORD')->pluck('value')->all();
            } catch (Throwable) {
                self::$stopwords = [];
            }
        }

        return self::$stopwords;
    }
}
