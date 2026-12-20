<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreNoteRequest;
use App\Support\Deletion;
use App\Support\RecordEvents;
use App\Support\RichText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Free-text notes on a record's timeline. */
class NoteController extends Controller
{
    public function store(StoreNoteRequest $request, string $id)
    {
        $data = $request->validated();
        $data['body'] = RichText::sanitize($data['body'], RichText::SHORT);
        abort_unless(DB::table('correspondence_records')->where('id', $id)->exists(), 404);

        $noteId = DB::transaction(function () use ($request, $id, $data) {
            $noteId = DB::table('notes')->insertGetId(['record_id' => $id, 'body' => $data['body'], 'created_by' => $request->user()->id]);
            RecordEvents::log($id, $request->user()->id, 'note_added', extra: [
                'note_id' => $noteId,
                'note_text' => $data['body'],
            ]);

            return $noteId;
        });

        return response()->json(['id' => $noteId], 201);
    }

    public function destroy(Request $request, string $id, string $noteId)
    {
        Deletion::note($request->user(), (int) $id, (int) $noteId);

        return response()->noContent();
    }

    /** Removes a history entry (system admins with two-factor). */
    public function destroyEvent(Request $request, string $id, string $eventId)
    {
        Deletion::event($request->user(), (int) $id, (int) $eventId);

        return response()->noContent();
    }
}
