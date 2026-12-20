<?php

namespace App\Support;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class CreateWithPdf
{
    /** The callback inserts the record and returns its id and response fields. */
    public static function run(Request $request, Closure $create): array
    {
        $request->validate(['pdf' => 'nullable|file|mimes:pdf|max:20480']);
        $file = $request->file('pdf');
        $key = $file?->storeAs('documents', Str::uuid().'.pdf', 'local');
        abort_if($key === false, 500);

        try {
            return DB::transaction(function () use ($create, $request, $file, $key) {
                $result = $create();
                if ($file !== null) {
                    $id = DB::table('attachments')->insertGetId([
                        'record_id' => $result['id'],
                        'attachment_role' => 'main',
                        'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                        'storage_key' => $key,
                        'media_type' => 'application/pdf',
                        'byte_size' => $file->getSize(),
                        'sha256' => hash_file('sha256', $file->getRealPath(), true),
                        'created_by' => $request->user()->id,
                    ]);
                    RecordEvents::log($result['id'], $request->user()->id, 'attachment_added', [
                        'attachment_id' => $id,
                        'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    ]);
                    PdfText::fillDetailsLater((int) $result['id'], $id, $request->user()->id);
                }

                return $result;
            }, 3);
        } catch (Throwable $failure) {
            if ($key !== null) {
                Storage::disk('local')->delete($key);
            }
            throw $failure;
        }
    }
}
