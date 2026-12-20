<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Download names for a record's files: "وارد 15-2026.pdf", "صادر 3-2026.pdf", "تعميم 7-2026.pdf".
 * The first file (main first, then by id) takes the bare name; the rest get " (2)", " (3)"…
 * A record without a number yet keeps each file's original name.
 */
class AttachmentName
{
    private const WORDS = ['incoming' => 'وارد', 'outgoing' => 'صادر', 'circular' => 'تعميم'];

    /** The name stem for a record, or null when it has no number yet. */
    public static function stem(int|string $recordId): ?string
    {
        $record = DB::table('correspondence_records as records')
            ->leftJoin('issue_reservations as reservations', 'reservations.record_id', '=', 'records.id')
            ->where('records.id', $recordId)
            ->first(['records.record_type', 'records.incoming_number', 'records.incoming_year',
                'reservations.registration_number', 'reservations.archive_year']);
        if ($record === null) {
            return null;
        }
        $number = $record->incoming_number ?? $record->registration_number;
        $year = $record->incoming_year ?? $record->archive_year;

        return $number && $year ? self::WORDS[$record->record_type].' '.$number.'-'.$year : null;
    }

    /** Adds `download_name` to each attachment (needs id, original_name, attachment_role). */
    public static function apply(int|string $recordId, Collection $attachments): Collection
    {
        $stem = self::stem($recordId);
        $order = $attachments->sortBy(fn ($file) => [$file->attachment_role === 'main' ? 0 : 1, $file->id])->values()
            ->mapWithKeys(fn ($file, $index) => [$file->id => $index + 1]);

        return $attachments->map(function ($file) use ($stem, $order) {
            $file->download_name = self::name($stem, $file->original_name, $order[$file->id]);

            return $file;
        });
    }

    /** The download name for one attachment of a record. */
    public static function forAttachment(int|string $recordId, object $attachment): string
    {
        $siblings = DB::table('attachments')->where('record_id', $recordId)
            ->get(['id', 'original_name', 'attachment_role']);
        if (! $siblings->contains('id', $attachment->id)) {
            $siblings->push($attachment);
        }

        return self::apply($recordId, $siblings)->firstWhere('id', $attachment->id)->download_name;
    }

    private static function name(?string $stem, string $original, int $position): string
    {
        if ($stem === null) {
            return $original;
        }
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));

        return $stem.($position > 1 ? ' ('.$position.')' : '').($extension !== '' ? '.'.$extension : '');
    }
}
