<?php

namespace App\Http\Controllers;

use App\Http\Requests\DraftRequest;
use App\Services\DocumentIssuer;
use App\Support\AttachmentName;
use App\Support\CreateWithPdf;
use App\Support\RecordEvents;
use App\Support\ReplyLinks;
use App\Support\RichText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

/** Outgoing letters and circulars: drafts, the original PDF, issuance and the issued PDF. */
class OutgoingController extends Controller
{
    public function store(DraftRequest $request, string $documentType): JsonResponse
    {
        $data = $this->draftData($request);
        $actor = $request->user()->id;
        $replyTo = array_map('intval', $data['reply_to_ids'] ?? []);
        unset($data['reply_to_ids']);
        ReplyLinks::assertTargetsFor('outgoing', $replyTo);
        if ($documentType === 'circular') {
            $request->validate(['pdf' => 'required']);
        }

        $result = CreateWithPdf::run($request, function () use ($request, $data, $actor, $documentType, $replyTo) {
            if ($documentType === 'circular' && empty($data['subject'])) {
                $filename = $request->file('pdf')->getClientOriginalName();
                $data['subject'] = mb_substr(trim(pathinfo($filename, PATHINFO_FILENAME)), 0, 512) ?: 'تعميم';
            }
            $id = DB::table('correspondence_records')->insertGetId(RichText::withBodyText($data) + [
                'record_type' => $documentType,
                'created_by' => $actor,
                'approval_status' => 'draft',
            ]);
            RecordEvents::log($id, $actor, 'draft_created', array_diff_key(RichText::withBodyText($data), ['body_text' => true]));
            foreach ($replyTo as $target) {
                ReplyLinks::link($id, $target, $actor);
            }

            return ['id' => $id];
        });

        return response()->json($result, 201);
    }

    public function update(DraftRequest $request, string $documentType, int $id): JsonResponse
    {
        $data = $this->draftData($request);
        if ($documentType === 'circular' && empty($data['subject'])) {
            unset($data['subject']);
        }
        if (array_key_exists('body', $data)) {
            $data['body'] = RichText::sanitize($data['body']);
        }

        DB::transaction(function () use ($request, $id, $data, $documentType) {
            $record = $this->record($id, $documentType, lock: true);
            abort_if(DB::table('issue_reservations')->where('record_id', $id)->exists(), 409, 'تم حجز رقم الكتاب ولا يمكن تعديل المسودة.');
            $this->ensureDraft($record);

            $oldValues = array_intersect_key((array) $record, $data);
            if (array_key_exists('requires_reply', $oldValues)) {
                $oldValues['requires_reply'] = (int) $oldValues['requires_reply'];
            }
            $changed = array_filter($data, fn ($value, $key) => $value !== $oldValues[$key], ARRAY_FILTER_USE_BOTH);
            if ($changed !== []) {
                $columns = array_key_exists('body', $changed) ? RichText::withBodyText($changed) : $changed;
                DB::table('correspondence_records')->where('id', $id)->update($columns);
                RecordEvents::log($id, $request->user()->id, 'draft_updated', $changed, array_intersect_key($oldValues, $changed));
            }
        });

        return response()->json(['id' => $id]);
    }

    private function draftData(DraftRequest $request): array
    {
        $data = $request->validated();
        if (array_key_exists('requires_reply', $data)) {
            $data['requires_reply'] = (int) $data['requires_reply'];
        }

        return $data;
    }

    public function attachOriginal(Request $request, string $documentType, int $id): JsonResponse
    {
        $request->validate(['pdf' => 'required']);
        $result = CreateWithPdf::run($request, function () use ($id, $documentType) {
            $record = $this->record($id, $documentType, lock: true);
            abort_if(DB::table('issuances')->where('record_id', $id)->exists()
                || DB::table('attachments')->where('record_id', $id)->where('attachment_role', 'main')->exists(),
                409, 'تم رفع ملف الكتاب بالفعل.');
            $this->ensureDraft($record);

            return ['id' => $id];
        });

        return response()->json($result, 201);
    }

    /** Data entry sends a draft with its PDF to the approvers. */
    public function submit(Request $request, string $documentType, int $id): JsonResponse
    {
        DB::transaction(function () use ($request, $documentType, $id) {
            $record = $this->record($id, $documentType, lock: true);
            if ($record->approval_status === 'submitted') {
                return;
            }
            $this->ensureDraft($record);
            abort_unless(DB::table('attachments')->where('record_id', $id)->where('attachment_role', 'main')->exists(),
                422, 'ارفع ملف PDF قبل الإرسال للاعتماد.');

            DB::table('correspondence_records')->where('id', $id)->update([
                'approval_status' => 'submitted',
                'approval_submitted_by' => $request->user()->id,
                'approval_submitted_at' => now(),
                'approval_decided_by' => null,
                'approval_decided_at' => null,
            ]);
            RecordEvents::log($id, $request->user()->id, 'submitted_for_approval', ['approval_status' => 'submitted'], ['approval_status' => 'draft']);
        });

        return response()->json($this->approvalState($id));
    }

    /** An approver sends a submitted draft back for changes, with a note. */
    public function returnToDraft(Request $request, string $documentType, int $id): JsonResponse
    {
        $data = $request->validate(['note' => 'required|string|max:5000']);
        DB::transaction(function () use ($request, $documentType, $id, $data) {
            $record = $this->record($id, $documentType, lock: true);
            abort_unless($record->approval_status === 'submitted', 409, 'لا يمكن إعادة إلا كتاب مرسل للاعتماد.');

            DB::table('correspondence_records')->where('id', $id)->update([
                'approval_status' => 'draft',
                'approval_decided_by' => $request->user()->id,
                'approval_decided_at' => now(),
                'approval_return_note' => $data['note'],
            ]);
            RecordEvents::log($id, $request->user()->id, 'approval_returned',
                ['approval_status' => 'draft'], ['approval_status' => 'submitted'], ['note_text' => $data['note']]);
        });

        return response()->json($this->approvalState($id));
    }

    public function issue(Request $request, DocumentIssuer $issuer, string $documentType, int $id): JsonResponse
    {
        $data = $request->validate([
            'pdf' => 'prohibited',
            'stamp_mode' => $documentType === 'outgoing' ? 'sometimes|in:ar,en,none' : 'prohibited',
            'registration_number' => 'nullable|integer|min:1|max:999999',
        ], [
            'registration_number.integer' => 'رقم الصادر يجب أن يكون رقمًا صحيحًا.',
            'registration_number.min' => 'رقم الصادر يجب أن يكون 1 أو أكثر.',
            'registration_number.max' => 'رقم الصادر كبير جدًا.',
        ]);
        $number = $data['registration_number'] ?? null;
        if ($number !== null) {
            Gate::authorize('renumber');
        }

        return response()->json($issuer->issue($id, $documentType, $request->user()->id, $number, $data['stamp_mode'] ?? 'ar'));
    }

    /**
     * Admin: gives an issued letter or circular a new number. The issued file carries the old stamp,
     * so the clean (unstamped) PDF is uploaded again and stamped with the new number.
     */
    public function renumber(Request $request, DocumentIssuer $issuer, string $documentType, int $id): JsonResponse
    {
        $data = $request->validate([
            'registration_number' => 'required|integer|min:1|max:999999',
            'reason' => 'required|string|max:1000',
            'pdf' => 'required|file|mimes:pdf|max:20480',
        ], [
            'registration_number.required' => 'أدخل رقم الصادر الجديد.',
            'registration_number.integer' => 'رقم الصادر يجب أن يكون رقمًا صحيحًا.',
            'registration_number.min' => 'رقم الصادر يجب أن يكون 1 أو أكثر.',
            'registration_number.max' => 'رقم الصادر كبير جدًا.',
            'reason.required' => 'اكتب سبب تغيير الرقم.',
            'reason.max' => 'سبب التغيير طويل جدًا.',
            'pdf.required' => 'ارفع نسخة PDF الأصلية غير المختومة ليُختم عليها الرقم الجديد.',
            'pdf.file' => 'ملف PDF غير صالح.',
            'pdf.mimes' => 'الملف يجب أن يكون PDF.',
            'pdf.max' => 'حجم ملف PDF أكبر من المسموح.',
        ]);

        return response()->json($issuer->renumber($id, $documentType, $request->user()->id,
            (int) $data['registration_number'], trim($data['reason']), $request->file('pdf')->get()));
    }

    /** The issued PDF, named like "صادر 3-2026.pdf"; ?inline=1 opens it in the browser. */
    public function pdf(Request $request, string $documentType, int $id)
    {
        $this->record($id, $documentType);
        $storageKey = DB::table('issuances')->join('attachments', 'attachments.id', '=', 'issuances.final_attachment_id')
            ->where('issuances.record_id', $id)->value('attachments.storage_key');
        abort_if($storageKey === null || ! Storage::disk('local')->exists($storageKey), 404);

        return AttachmentController::send($storageKey, (AttachmentName::stem($id) ?? $documentType).'.pdf',
            'application/pdf', $request->boolean('inline'));
    }

    public function version(Request $request, int $id, int $version)
    {
        $previous = DB::table('issued_document_versions')->where('record_id', $id)->where('id', $version)->first();
        abort_if($previous === null || ! Storage::disk('local')->exists($previous->storage_key), 404);

        return AttachmentController::send($previous->storage_key,
            $previous->registration_number.'-'.$previous->archive_year.'.pdf', 'application/pdf', $request->boolean('inline'));
    }

    public function destroyVersion(Request $request, int $id, int $version)
    {
        abort_unless($request->user()->canDeleteAnything(), 403, 'حذف النسخ السابقة يتطلب مدير نظام مع التحقق بخطوتين.');

        DB::transaction(function () use ($request, $id, $version) {
            abort_unless(DB::table('correspondence_records')->where('id', $id)->lockForUpdate()->first(), 404);
            $query = DB::table('issued_document_versions')->where('record_id', $id)->where('id', $version);
            $previous = $query->lockForUpdate()->first();
            abort_if($previous === null, 404);

            $query->delete();
            RecordEvents::log($id, $request->user()->id, 'document_version_deleted', [
                'version_id' => $version,
                'registration_number' => $previous->registration_number,
                'sha256' => $previous->sha256,
            ]);
            DB::afterCommit(function () use ($previous) {
                if (! Storage::disk('local')->delete($previous->storage_key)) {
                    report(new \RuntimeException('Could not remove the deleted archived version from storage.'));
                }
            });
        });

        return response()->noContent();
    }

    public function replacePdf(Request $request, DocumentIssuer $issuer, int $id): JsonResponse
    {
        $data = $request->validate([
            'pdf' => 'required|file|mimes:pdf|max:20480',
            'reason' => 'required|string|max:1000',
        ]);

        return response()->json($issuer->renumber($id, 'outgoing', $request->user()->id,
            null, trim($data['reason']), $request->file('pdf')->get()));
    }

    private function ensureDraft(object $record): void
    {
        abort_unless($record->approval_status === 'draft', 409, $record->approval_status === 'submitted'
            ? 'الكتاب مرسل للاعتماد ولا يمكن تعديله إلا بعد إعادته إلى المسودة.'
            : 'لا يمكن تعديل الكتاب بعد اعتماده.');
    }

    private function approvalState(int $id): array
    {
        $record = DB::table('correspondence_records')->where('id', $id)
            ->first(['id', 'approval_status', 'approval_submitted_at', 'approval_decided_at', 'approval_return_note']);

        return (array) $record;
    }

    private function record(int $id, string $documentType, bool $lock = false): object
    {
        $query = DB::table('correspondence_records')->where('id', $id)->where('record_type', $documentType);
        if ($lock) {
            $query->lockForUpdate();
        }
        $record = $query->first();
        abort_if($record === null, 404);

        return $record;
    }
}
