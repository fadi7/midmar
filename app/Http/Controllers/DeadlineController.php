<?php

namespace App\Http\Controllers;

use App\Http\Requests\ExtendDeadlineRequest;
use App\Support\DeadlineAlerts;
use App\Support\RecordEvents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Reply deadlines of issued letters and circulars. */
class DeadlineController extends Controller
{
    public function index()
    {
        $today = DeadlineAlerts::today();

        return DeadlineAlerts::calendarQuery($today)->orderBy('due_on')->orderBy('records.id')->get()
            ->map(fn ($row) => DeadlineAlerts::presentDeadline($row, $today) + (array) $row);
    }

    /** Overdue deadlines and those due within ?days= (default config archive.deadline_alert_days). */
    public function alerts(Request $request)
    {
        $data = $request->validate(['days' => 'nullable|integer|min:0|max:365']);

        return DeadlineAlerts::summary(isset($data['days']) ? (int) $data['days'] : null);
    }

    public function extend(ExtendDeadlineRequest $request, string $id)
    {
        $data = $request->validated();
        $extensionId = DB::transaction(function () use ($request, $id, $data) {
            $record = DB::table('correspondence_records')->where('id', $id)->lockForUpdate()->first();
            abort_if($record === null || $record->original_due_on === null, 404);
            abort_unless($record->requires_reply && DB::table('issuances')->where('record_id', $id)->exists(), 404);
            abort_if($record->deadline_closed_at !== null, 409, 'لا يمكن تمديد مهلة أغلقت يدويًا.');
            $previous = DB::table('current_deadlines')->where('record_id', $id)->value('due_on');
            if ($data['new_due_on'] <= $previous) {
                throw ValidationException::withMessages(['new_due_on' => 'المهلة الجديدة لازم تكون بعد المهلة الحالية.']);
            }
            $extensionId = DB::table('deadline_extensions')->insertGetId($data + [
                'record_id' => $id, 'record_type' => $record->record_type,
                'previous_due_on' => $previous, 'created_by' => $request->user()->id,
            ]);
            RecordEvents::log($id, $request->user()->id, 'deadline_extended', $data, ['due_on' => $previous]);

            return $extensionId;
        });

        return response()->json(['id' => $extensionId], 201);
    }

    /** Closes a deadline that needs no further follow-up (e.g. answered by phone), with an optional note. */
    public function close(Request $request, string $id)
    {
        $data = $request->validate(['note' => 'nullable|string|max:5000']);
        DB::transaction(function () use ($request, $id, $data) {
            $record = DB::table('correspondence_records')->where('id', $id)->lockForUpdate()->first();
            abort_if($record === null || ! DeadlineAlerts::deadlines()->where('records.id', $id)->exists(), 404);
            if ($record->deadline_closed_at !== null) {
                return;
            }
            if ($record->record_type === 'circular' && trim($data['note'] ?? '') === '') {
                throw ValidationException::withMessages(['note' => 'اكتب سبب إغلاق متابعة التعميم.']);
            }
            DB::table('correspondence_records')->where('id', $id)->update(['deadline_closed_at' => now()]);
            RecordEvents::log($id, $request->user()->id, 'deadline_closed', ['closed' => true],
                extra: isset($data['note']) ? ['note_text' => $data['note']] : []);
        });

        return response()->noContent();
    }
}
