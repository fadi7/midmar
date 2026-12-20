<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreIncomingRequest;
use App\Support\CreateWithPdf;
use App\Support\RecordEvents;
use App\Support\ReplyLinks;
use App\Support\RichText;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class IncomingController extends Controller
{
    /** Registers incoming correspondence with the next number for its year of receipt. */
    public function store(StoreIncomingRequest $request)
    {
        $data = RichText::withBodyText($request->validated());
        $data['incoming_status'] = 'pending_archive';
        $data['incoming_year'] = (int) substr($data['received_on'], 0, 4);
        $data['record_type'] = 'incoming';
        $data['created_by'] = $request->user()->id;
        $replyTo = array_map('intval', $data['reply_to_ids'] ?? []);
        unset($data['reply_to_ids']);
        ReplyLinks::assertTargetsFor('incoming', $replyTo);

        $result = CreateWithPdf::run($request, function () use ($data, $replyTo) {
            // One counter row per year serialises registrations of that year only.
            DB::table('incoming_sequences')->insertOrIgnore(['archive_year' => $data['incoming_year'], 'last_number' => 0]);
            $counter = fn () => DB::table('incoming_sequences')->where('archive_year', $data['incoming_year']);
            $last = max(
                (int) $counter()->lockForUpdate()->value('last_number'),
                (int) DB::table('correspondence_records')->where('incoming_year', $data['incoming_year'])->max('incoming_number'),
            );
            if ($last >= 4294967295) {
                throw ValidationException::withMessages(['received_on' => 'استُنفدت أرقام القيد لسنة الوصول.']);
            }

            $data['incoming_number'] = (int) $last + 1;
            $counter()->update(['last_number' => $data['incoming_number']]);
            $id = DB::table('correspondence_records')->insertGetId($data);
            RecordEvents::log($id, $data['created_by'], 'incoming_registered', array_diff_key($data, ['body_text' => true]));
            foreach ($replyTo as $target) {
                ReplyLinks::link($id, $target, $data['created_by']);
            }

            return ['id' => $id, 'incoming_number' => $data['incoming_number']];
        });

        return response()->json($result, 201);
    }
}
