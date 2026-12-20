<?php

namespace App\Http\Controllers;

use App\Support\VerificationLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** The public page opened from the QR code on an issued document. */
class VerificationController extends Controller
{
    public function __invoke(Request $request, string $token)
    {
        $hex = VerificationLink::toHex($token);
        abort_if($hex === null, 404);

        if (! $request->expectsJson()) {
            return response()->view('archive', ['verificationPath' => $request->path()])
                ->header('Cache-Control', 'no-store');
        }

        $record = DB::table('issue_reservations as reservations')
            ->join('issuances', 'issuances.record_id', '=', 'reservations.record_id')
            ->join('attachments', 'attachments.id', '=', 'issuances.final_attachment_id')
            ->join('correspondence_records as records', 'records.id', '=', 'reservations.record_id')
            ->leftJoin('issuances as replacement', 'replacement.supersedes_record_id', '=', 'issuances.record_id')
            ->whereIn('reservations.record_type', ['outgoing', 'circular'])
            ->whereRaw('reservations.verification_token = UNHEX(?)', [$hex])
            ->select('reservations.record_type', 'reservations.registration_number', 'reservations.document_date', 'records.subject',
                'issuances.record_id', 'issuances.signer_name', 'issuances.signer_title')
            ->selectRaw('LOWER(HEX(attachments.sha256)) AS sha256, replacement.record_id IS NOT NULL AS superseded')
            ->first();
        abort_if($record === null, 404);

        $versions = DB::table('issued_document_versions')->where('record_id', $record->record_id)
            ->orderByDesc('id')->get(['registration_number', 'archive_year', 'sha256', 'superseded_at']);
        unset($record->record_id);
        if ($versions->isNotEmpty()) {
            $record->previous_versions = $versions;
        }

        return response()->json($record)->header('Cache-Control', 'no-store');
    }
}
