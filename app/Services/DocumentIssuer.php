<?php

namespace App\Services;

use App\Support\RecordEvents;
use App\Support\VerificationLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use setasign\Fpdi\FpdiException;
use Throwable;

/**
 * Issues an outgoing letter or circular: reserves its yearly number, stamps the uploaded PDF
 * and stores the stamped copy as the final file. Issuing an issued record returns its result again.
 */
class DocumentIssuer
{
    public function __construct(private PdfStamper $stamper) {}

    /** @param int|null $number An admin may pick the number instead of the next one in sequence. */
    public function issue(int $id, string $documentType, int $actorId, ?int $number = null, string $stampMode = 'ar'): array
    {
        $writtenFile = null;
        try {
            return DB::transaction(function () use ($id, $documentType, $actorId, $number, $stampMode, &$writtenFile) {
                $record = DB::table('correspondence_records')->where('id', $id)->where('record_type', $documentType)->lockForUpdate()->first();
                abort_if($record === null, 404);
                $reservation = $this->reservation($id);
                if (DB::table('issuances')->where('record_id', $id)->exists()) {
                    return $this->result($id, $reservation);
                }
                abort_unless($record->approval_status === 'submitted', 409, 'أرسل المسودة للاعتماد قبل الإصدار.');

                $currentSigner = DB::table('signers')->where('id', $record->signer_id)->where('active', true)->first();
                abort_if($currentSigner === null, 422, 'اختر موقعًا مفعلًا قبل إصدار الكتاب.');
                $original = DB::table('attachments')->where('record_id', $id)
                    ->where('attachment_role', 'main')->where('media_type', 'application/pdf')
                    ->first(['id', 'storage_key']);
                $source = $original === null ? null : Storage::disk('local')->get($original->storage_key);
                abort_if($original !== null && $source === null, 422, 'ملف PDF الأصلي غير متاح.');
                abort_if($source === null, 422, 'ارفع ملف PDF قبل الإصدار.');

                // A number reserved by an earlier failed attempt keeps the signer it was reserved with.
                $signer = $reservation === null ? $currentSigner : $this->reservedSigner($id);
                $reservation ??= $this->reserve($id, $documentType, $actorId, $signer, $record->draft_document_date, $number, $stampMode);
                $pdf = $this->stamper->stamp($source, $reservation);
                $this->complete($id, $actorId, $signer, $documentType, $pdf, $original, $writtenFile);

                return $this->result($id, $reservation);
            });
        } catch (Throwable $failure) {
            if ($writtenFile !== null) {
                Storage::disk('local')->delete($writtenFile);
            }
            if ($failure instanceof FpdiException) {
                abort(422, 'تعذر فتح ملف PDF للإصدار. جرب نسخة PDF قابلة للقراءة وغير محمية.');
            }
            throw $failure;
        }
    }

    private function reservation(int $id): ?object
    {
        return DB::table('issue_reservations')->where('record_id', $id)
            ->select('record_type', 'archive_year', 'registration_number', 'document_date', 'stamp_mode')
            ->selectRaw('LOWER(HEX(verification_token)) AS verification_token')->first();
    }

    private function reserve(int $id, string $documentType, int $actorId, object $signer, ?string $documentDate, ?int $chosen, string $stampMode): object
    {
        $date = $documentDate ?? now('Asia/Dubai')->toDateString();
        $sequence = ['record_type' => $documentType, 'archive_year' => (int) substr($date, 0, 4)];
        DB::table('number_sequences')->upsert([$sequence], ['record_type', 'archive_year'], ['record_type']);
        $counter = DB::table('number_sequences')->where($sequence);
        $last = $counter->lockForUpdate()->first()->last_number;
        if ($chosen !== null) {
            $this->ensureNumberFree($documentType, $sequence['archive_year'], $chosen, $id);
        }
        $number = $chosen ?? $last + 1;
        $counter->update(['last_number' => max($last, $number)]);

        DB::table('issue_reservations')->insert($sequence + [
            'record_id' => $id,
            'registration_number' => $number,
            'document_date' => $date,
            'stamp_mode' => $stampMode,
            'verification_token' => DB::raw("UNHEX('".bin2hex(random_bytes(VerificationLink::TOKEN_BYTES))."')"),
        ]);
        RecordEvents::log($id, $actorId, 'issue_number_reserved', [
            'registration_number' => $number,
            'document_date' => $date,
            'signer' => ['id' => $signer->id, 'name' => $signer->name, 'title' => $signer->title],
        ]);

        return $this->reservation($id);
    }

    private function reservedSigner(int $id): object
    {
        $values = DB::table('record_events')->where('record_id', $id)
            ->where('event_type', 'issue_number_reserved')->orderByDesc('id')->value('new_values');
        $snapshot = $values === null ? null : json_decode($values)->signer ?? null;
        abort_if($snapshot === null, 409, 'بيانات الموقع المحجوزة غير متاحة.');

        return $snapshot;
    }

    private function complete(int $id, int $actorId, object $signer, string $documentType, string $pdf, ?object $original, ?string &$writtenFile): void
    {
        $key = 'outgoing/'.Str::uuid().'.pdf';
        if (! Storage::disk('local')->put($key, $pdf)) {
            throw new RuntimeException('Unable to store outgoing PDF.');
        }
        $writtenFile = $key;
        $attachment = [
            'original_name' => $documentType.'.pdf',
            'storage_key' => $key,
            'media_type' => 'application/pdf',
            'byte_size' => strlen($pdf),
            'sha256' => DB::raw("UNHEX('".hash('sha256', $pdf)."')"),
            'attachment_role' => 'main',
        ];
        if ($original === null) {
            $file = DB::table('attachments')->insertGetId(['record_id' => $id] + $attachment);
        } else {
            $file = $original->id;
            DB::table('attachments')->where('record_id', $id)->where('id', $file)->update($attachment);
            DB::afterCommit(function () use ($original) {
                try {
                    if (! Storage::disk('local')->delete($original->storage_key)) {
                        report(new RuntimeException('Unable to remove the source PDF after issuance.'));
                    }
                } catch (Throwable $failure) {
                    report($failure);
                }
            });
        }
        DB::table('issuances')->insert([
            'record_id' => $id,
            'final_attachment_id' => $file,
            'signer_id' => $signer->id,
            'signer_name' => $signer->name,
            'signer_title' => $signer->title,
        ]);
        DB::table('correspondence_records')->where('id', $id)->update([
            'approval_status' => 'approved',
            'approval_decided_by' => $actorId,
            'approval_decided_at' => now(),
            'approval_return_note' => null,
        ]);
        RecordEvents::log($id, $actorId, 'document_issued', []);
    }

    /**
     * Gives an issued document a new number. The issued file carries the old stamp, so the clean
     * original PDF is uploaded again and stamped afresh; the verification link stays the same.
     */
    public function renumber(int $id, string $documentType, int $actorId, ?int $number, string $reason, string $source): array
    {
        $writtenFile = null;
        try {
            return DB::transaction(function () use ($id, $documentType, $actorId, $number, $reason, $source, &$writtenFile) {
                $record = DB::table('correspondence_records')->where('id', $id)->where('record_type', $documentType)->lockForUpdate()->first();
                abort_if($record === null, 404);
                $issuance = DB::table('issuances')->where('record_id', $id)->lockForUpdate()->first();
                if ($issuance === null && $number === null) {
                    return $this->replaceDraftFile($id, $actorId, $reason, $source, $writtenFile);
                }
                abort_if($issuance === null, 409, 'تغيير الرقم متاح للكتب المعتمدة فقط؛ يمكن اختيار الرقم عند الإصدار.');
                $old = $this->reservation($id);
                if ($number !== null) {
                    abort_if((int) $old->registration_number === $number, 422, 'الرقم الجديد مطابق للرقم الحالي.');
                    $this->ensureNumberFree($documentType, (int) $old->archive_year, $number, $id);

                    DB::table('issue_reservations')->where('record_id', $id)->update(['registration_number' => $number]);
                    $sequence = DB::table('number_sequences')->where(['record_type' => $documentType, 'archive_year' => $old->archive_year]);
                    $last = (int) $sequence->lockForUpdate()->value('last_number');
                    $sequence->update(['last_number' => max($last, $number)]);
                }

                $reservation = $this->reservation($id);
                $pdf = $this->stamper->stamp($source, $reservation);
                $key = 'outgoing/'.Str::uuid().'.pdf';
                if (! Storage::disk('local')->put($key, $pdf)) {
                    throw new RuntimeException('Unable to store the re-stamped PDF.');
                }
                $writtenFile = $key;
                $previous = DB::table('attachments')->where('id', $issuance->final_attachment_id)->first();
                $previousIssuedAt = DB::table('issued_document_versions')->where('record_id', $id)
                    ->orderByDesc('id')->value('superseded_at') ?? $issuance->issued_at;
                DB::table('issued_document_versions')->insert([
                    'record_id' => $id,
                    'registration_number' => $old->registration_number,
                    'archive_year' => $old->archive_year,
                    'storage_key' => $previous->storage_key,
                    'sha256' => bin2hex($previous->sha256),
                    'issued_at' => $previousIssuedAt,
                    'superseded_at' => now(),
                    'reason' => $reason,
                ]);
                DB::table('attachments')->where('id', $issuance->final_attachment_id)->update([
                    'storage_key' => $key,
                    'byte_size' => strlen($pdf),
                    'sha256' => DB::raw("UNHEX('".hash('sha256', $pdf)."')"),
                ]);
                RecordEvents::log($id, $actorId, $number === null ? 'outgoing_pdf_replaced' : 'number_changed',
                    ['registration_number' => $reservation->registration_number], ['registration_number' => (int) $old->registration_number],
                    ['note_text' => mb_substr($reason, 0, 1000)]);

                return $this->result($id, $reservation);
            });
        } catch (Throwable $failure) {
            if ($writtenFile !== null) {
                Storage::disk('local')->delete($writtenFile);
            }
            if ($failure instanceof FpdiException) {
                abort(422, 'تعذر فتح ملف PDF. جرب نسخة PDF قابلة للقراءة وغير محمية.');
            }
            throw $failure;
        }
    }

    private function replaceDraftFile(int $id, int $actorId, string $reason, string $source, ?string &$writtenFile): array
    {
        $original = DB::table('attachments')->where('record_id', $id)->where('attachment_role', 'main')->first();
        abort_if($original === null, 422, 'ارفع الملف الرئيسي الأول من المسودة.');
        $key = 'outgoing/'.Str::uuid().'.pdf';
        if (! Storage::disk('local')->put($key, $source)) {
            throw new RuntimeException('Unable to store the replacement PDF.');
        }
        $writtenFile = $key;
        DB::table('attachments')->where('id', $original->id)->update([
            'storage_key' => $key,
            'byte_size' => strlen($source),
            'sha256' => hex2bin(hash('sha256', $source)),
            'media_type' => 'application/pdf',
        ]);
        DB::afterCommit(function () use ($original) {
            try {
                Storage::disk('local')->delete($original->storage_key);
            } catch (Throwable $failure) {
                report($failure);
            }
        });
        RecordEvents::log($id, $actorId, 'outgoing_pdf_replaced', extra: ['note_text' => $reason]);

        return ['id' => $id];
    }

    private function ensureNumberFree(string $documentType, int $year, int $number, int $exceptId): void
    {
        $taken = DB::table('issue_reservations')->where('record_type', $documentType)->where('archive_year', $year)
            ->where('registration_number', $number)->where('record_id', '<>', $exceptId)->exists();
        abort_if($taken, 422, 'الرقم '.$number.' مستخدم لكتاب آخر في عام '.$year.'.');
    }

    private function result(int $id, object $reservation): array
    {
        return [
            'id' => $id,
            'status' => 'issued',
            'registration_number' => $reservation->registration_number,
            'document_date' => $reservation->document_date,
            'pdf_url' => url('/api/records/'.$reservation->record_type.'/'.$id.'/pdf'),
            'verification_url' => VerificationLink::url($reservation->verification_token),
        ];
    }
}
