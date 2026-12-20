<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAttachmentRequest;
use App\Support\AttachmentName;
use App\Support\Deletion;
use App\Support\PdfText;
use App\Support\RecordEvents;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Main incoming files and supplementary files for archive records. */
class AttachmentController extends Controller
{
    public function store(StoreAttachmentRequest $request, string $id)
    {
        $data = $request->validated();
        $record = DB::table('correspondence_records')->where('id', $id)->first(['record_type']);
        abort_if($record === null, 404);
        if ($data['attachment_role'] === 'main') {
            abort_unless($request->user()->canWrite() && $record->record_type === 'incoming', 403);
        }
        $file = $data['file'];
        $digest = hash_file('sha256', $file->getRealPath(), true);
        abort_if($digest === false, 500);
        $key = $file->store('incoming', 'local');
        abort_if($key === false, 500);
        try {
            $attachmentId = DB::transaction(function () use ($request, $data, $file, $digest, $key, $id) {
                abort_unless(DB::table('correspondence_records')->where('id', $id)->lockForUpdate()->first(), 404);
                $attachmentId = DB::table('attachments')->insertGetId([
                    'record_id' => $id,
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'storage_key' => $key,
                    'media_type' => $file->getMimeType() ?? 'application/octet-stream',
                    'byte_size' => $file->getSize(),
                    'sha256' => $digest,
                    'attachment_role' => $data['attachment_role'],
                    'created_by' => $request->user()->id,
                ]);
                RecordEvents::log($id, $request->user()->id, 'attachment_added', [
                    'attachment_id' => $attachmentId,
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                ]);
                if ($data['attachment_role'] === 'main' && $file->getMimeType() === 'application/pdf') {
                    PdfText::fillDetailsLater((int) $id, $attachmentId, $request->user()->id);
                }

                return $attachmentId;
            });
        } catch (\Throwable $failure) {
            Storage::disk('local')->delete($key);
            if ($failure instanceof UniqueConstraintViolationException && $data['attachment_role'] === 'main') {
                throw ValidationException::withMessages(['attachment_role' => 'يوجد مرفق رئيسي لهذه المعاملة.']);
            }
            throw $failure;
        }

        return response()->json(['id' => $attachmentId], 201);
    }

    /** Downloads the file; with ?inline=1, PDFs and images open in the browser instead. */
    public function show(Request $request, string $id, string $attachmentId)
    {
        $attachment = DB::table('attachments')->where('record_id', $id)->where('id', $attachmentId)
            ->whereExists(fn ($records) => $records->selectRaw('1')->from('correspondence_records')
                ->whereColumn('correspondence_records.id', 'attachments.record_id'))
            ->first();
        abort_if($attachment === null || ! Storage::disk('local')->exists($attachment->storage_key), 404);

        return self::send($attachment->storage_key, AttachmentName::forAttachment($id, $attachment),
            $attachment->media_type, $request->boolean('inline'));
    }

    /** File types the browser may render in place; anything else is always downloaded. */
    public const VIEWABLE = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    public static function send(string $storageKey, string $name, string $mediaType, bool $inline)
    {
        $inline = $inline && in_array($mediaType, self::VIEWABLE, true);

        return Storage::disk('local')->response($storageKey, $name, [
            'Content-Type' => $mediaType,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], $inline ? 'inline' : 'attachment');
    }

    /** Permanently deletes an attachment and its file, unless the record was approved or issued. */
    public function destroy(Request $request, string $id, string $attachmentId)
    {
        Deletion::attachment($request->user(), (int) $id, (int) $attachmentId);

        return response()->noContent();
    }
}
