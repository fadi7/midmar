<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Fills a record's empty details («نص الكتاب») from the text layer of its main PDF, using pdftotext.
 * Runs after the response is sent, so uploads are not slowed down. Scanned PDFs (no text layer) are skipped.
 */
class PdfText
{
    /** Text of the first pages, or an empty string when the tool is missing or the PDF has no text. */
    public static function details(string $path, int $pageLimit = 3): string
    {
        try {
            $process = new Process([config('archive.pdf_tools.pdftotext', 'pdftotext'), '-enc', 'UTF-8', '-l', (string) $pageLimit, $path, '-'], null, null, null, 20);
            $process->run();
            $text = $process->isSuccessful() ? $process->getOutput() : '';
        } catch (Throwable) {
            $text = '';
        }
        $text = trim(preg_replace("/[ \t]*\f[ \t]*/", "\n\n", str_replace("\0", '', $text)));

        return mb_strlen(preg_replace('/[^\p{L}]/u', '', $text)) < 20 ? '' : mb_substr($text, 0, 100000);
    }

    /** Once the current transaction commits and the response is sent, extracts details for the record. */
    public static function fillDetailsLater(int $recordId, int $attachmentId, int $actorId): void
    {
        DB::afterCommit(fn () => defer(fn () => self::fillDetails($recordId, $attachmentId, $actorId), 'pdf-details:'.$attachmentId));
    }

    public static function fillDetails(int $recordId, int $attachmentId, int $actorId): void
    {
        $key = DB::table('attachments')->where('id', $attachmentId)->where('record_id', $recordId)
            ->where('media_type', 'application/pdf')->value('storage_key');
        if ($key === null || ! Storage::disk('local')->exists($key)
            || trim((string) DB::table('correspondence_records')->where('id', $recordId)->value('body_text')) !== '') {
            return;
        }
        $text = self::details(Storage::disk('local')->path($key));
        if ($text === '') {
            return;
        }

        DB::transaction(function () use ($recordId, $attachmentId, $actorId, $text) {
            $record = DB::table('correspondence_records')->where('id', $recordId)->lockForUpdate()->first(['body_text']);
            // Someone may have written the details while the text was being read.
            if ($record === null || trim((string) $record->body_text) !== '') {
                return;
            }
            DB::table('correspondence_records')->where('id', $recordId)
                ->update(['body' => '<p>'.nl2br(e($text), false).'</p>', 'body_text' => $text]);
            RecordEvents::log($recordId, $actorId, 'document_details_extracted', ['attachment_id' => $attachmentId]);
        });
    }
}
