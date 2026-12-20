<?php

namespace App\Http\Controllers;

use App\Http\Requests\RecordSearchRequest;
use App\Http\Requests\UpdateCircularRecipientRequest;
use App\Rules\PlainTextMax;
use App\Support\AttachmentName;
use App\Support\CircularRecipients;
use App\Support\DeadlineAlerts;
use App\Support\Deletion;
use App\Support\OrganizationLogo;
use App\Support\RecordEvents;
use App\Support\RecordSearch;
use App\Support\RecordTags;
use App\Support\ReplyLinks;
use App\Support\RichText;
use App\Support\VerificationLink;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer;

/** The record list, a record's full file, its status (archived / sent), tags and deletion. */
class RecordController extends Controller
{
    private const TYPE_LABELS = ['incoming' => 'وارد', 'outgoing' => 'صادر', 'circular' => 'تعميم'];

    public function years()
    {
        return DB::table('correspondence_records as records')
            ->leftJoin('issue_reservations as reservations', 'reservations.record_id', '=', 'records.id')
            ->selectRaw('DISTINCT COALESCE(records.incoming_year, reservations.archive_year, YEAR(records.draft_document_date), YEAR(records.created_at)) AS archive_year')
            ->orderByDesc('archive_year')->pluck('archive_year')->map(fn ($year) => (int) $year);
    }

    public function activity()
    {
        return DB::table('record_events as events')
            ->join('correspondence_records as records', 'records.id', '=', 'events.record_id')
            ->leftJoin('users', 'users.id', '=', 'events.actor_id')
            ->orderByDesc('events.id')->limit(10)
            ->get(['events.id', 'events.record_id', 'events.event_type', 'events.recorded_at',
                'records.record_type', 'records.subject', 'users.name as actor']);
    }

    public function index(RecordSearchRequest $request)
    {
        $page = RecordSearch::query($request->validated(), $request->user())->paginate(15);

        return $page->setCollection(collect(RecordSearch::present($page->getCollection())));
    }

    /** The filtered list as an .xlsx workbook (Arabic headers, right-to-left sheet). */
    public function export(RecordSearchRequest $request)
    {
        $path = tempnam(sys_get_temp_dir(), 'records');
        $writer = new Writer;
        $writer->openToFile($path);
        $sheet = $writer->getCurrentSheet();
        $sheet->setName('المعاملات');
        $sheet->setSheetView((new SheetView)->withRightToLeft(true)->withFreezeRow(2));
        $sheet->setColumnWidth(12, 1);
        $sheet->setColumnWidth(10, 2);
        $sheet->setColumnWidth(60, 3);
        $sheet->setColumnWidth(35, 4);
        $sheet->setColumnWidth(14, 5, 6);
        $sheet->setColumnWidth(18, 7);
        $sheet->setColumnWidth(30, 8);

        $writer->addRow(Row::fromValuesWithStyle(
            ['رقم القيد', 'النوع', 'الموضوع', 'الجهة', 'التاريخ', 'رقم المصدر', 'الحالة', 'الوسوم'],
            new Style(fontBold: true, backgroundColor: 'D9E2F3'),
        ));
        RecordSearch::query($request->validated(), $request->user())
            ->chunk(500, function ($chunk) use ($writer) {
                foreach (RecordSearch::present($chunk) as $record) {
                    $writer->addRow(Row::fromValues([
                        $record->registration_number === null ? '' : (int) $record->registration_number,
                        self::TYPE_LABELS[$record->record_type] ?? $record->record_type,
                        $record->subject,
                        $record->organization ?? '',
                        $record->received_on ?? $record->document_date ?? $record->draft_document_date ?? '',
                        $record->source_document_number ?? '',
                        $this->statusLabel($record),
                        implode('، ', array_column($record->tags, 'name')),
                    ]));
                }
            });
        $writer->close();

        return response()->download($path, 'records-'.now(config('archive.timezone'))->format('Y-m-d').'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store',
        ])->deleteFileAfterSend();
    }

    public function updateContent(Request $request, int $id)
    {
        DB::transaction(function () use ($request, $id) {
            $record = DB::table('correspondence_records')->where('id', $id)->lockForUpdate()
                ->first(['record_type', 'subject', 'body', 'organization_id']);
            abort_if($record === null, 404);
            $data = $request->validate([
                'subject' => 'sometimes|required|string|max:512',
                'body' => ['sometimes', ...PlainTextMax::rules(100000)],
                'organization_id' => match ($record->record_type) {
                    'outgoing' => 'sometimes|required|integer|exists:organizations,id',
                    'incoming' => 'sometimes|nullable|integer|exists:organizations,id',
                    default => 'exclude',
                },
            ]);
            if (isset($data['organization_id'])) {
                $data['organization_id'] = (int) $data['organization_id'];
            }
            $content = RichText::withBodyText($data);
            $values = array_filter(array_intersect_key($content, $data),
                fn ($value, $field) => $value !== $record->{$field}, ARRAY_FILTER_USE_BOTH);
            if ($values === []) {
                return;
            }
            $old = array_intersect_key((array) $record, $values);
            $columns = array_key_exists('body', $values) ? $values + ['body_text' => $content['body_text']] : $values;
            DB::table('correspondence_records')->where('id', $id)->update($columns);
            RecordEvents::log($id, $request->user()->id, 'record_content_updated', $values, $old);
        });

        return response()->noContent();
    }

    public function show(string $id)
    {
        $record = DB::table('correspondence_records as records')
            ->leftJoin('organizations', 'organizations.id', '=', 'records.organization_id')
            ->leftJoin('issuances', 'issuances.record_id', '=', 'records.id')
            ->leftJoin('issue_reservations as reservations', 'reservations.record_id', '=', 'records.id')
            ->leftJoin('current_deadlines as deadlines', 'deadlines.record_id', '=', 'records.id')
            ->leftJoin('users as submitters', 'submitters.id', '=', 'records.approval_submitted_by')
            ->leftJoin('users as deciders', 'deciders.id', '=', 'records.approval_decided_by')
            ->where('records.id', $id)
            ->select('records.*', 'organizations.name as organization', 'organizations.logo_path',
                'organizations.logo_storage_key', 'issuances.issued_at', 'issuances.final_attachment_id',
                'reservations.archive_year', 'reservations.document_date', 'deadlines.due_on',
                'submitters.name as approval_submitted_by_name', 'deciders.name as approval_decided_by_name')
            ->selectRaw('CASE WHEN issuances.record_id IS NOT NULL THEN LOWER(HEX(reservations.verification_token)) END AS verification_token')
            ->selectRaw('COALESCE(records.incoming_number, reservations.registration_number) AS registration_number')
            ->first();
        abort_if($record === null, 404);
        $record->verification_url = $record->verification_token ? VerificationLink::url($record->verification_token) : null;
        unset($record->verification_token);
        OrganizationLogo::present($record);

        // Records that reply to this one, and the records this one replies to.
        $received = ReplyLinks::related($record->id, 'received');
        $links = ['replies_received' => $received, 'in_reply_to' => ReplyLinks::related($record->id, 'in_reply_to')];
        if ($record->record_type === 'circular') {
            $record->tracks_circular_replies = (bool) $record->tracks_circular_replies;
            $record->requires_reply = (bool) $record->requires_reply;
            $links['circular_recipients'] = CircularRecipients::forRecord((int) $id, $record->due_on, $record->deadline_closed_at !== null);
            $links['reply_coverage'] = [
                'replied_organizations' => collect($received)->pluck('organization_id')->filter()->unique()->count(),
            ];
        }

        return $links + [
            'record' => $record,
            'deadline_status' => DeadlineAlerts::forRecord((int) $id),
            'document_versions' => $record->issued_at ? DB::table('issued_document_versions')->where('record_id', $id)
                ->orderByDesc('id')->get(['id', 'registration_number', 'archive_year', 'issued_at', 'superseded_at', 'reason', 'sha256']) : [],
            'tags' => RecordTags::forRecords([$record->id])[$record->id] ?? [],
            'attachments' => AttachmentName::apply($id, DB::table('attachments')->where('record_id', $id)->orderBy('id')
                ->get(['id', 'original_name', 'attachment_role', 'media_type', 'byte_size'])),
            'deadline_extensions' => DB::table('deadline_extensions')->where('record_id', $id)
                ->orderByDesc('id')->get(['id', 'previous_due_on', 'new_due_on', 'reason', 'reference_text', 'created_at']),
            'events' => DB::table('record_events as events')
                ->leftJoin('users as actors', 'actors.id', '=', 'events.actor_id')
                ->where('events.record_id', $id)
                ->orderByDesc('events.recorded_at')->orderByDesc('events.id')
                ->get(['events.id', 'events.event_type', 'events.recorded_at', 'events.note_id', 'events.note_text',
                    'events.old_values', 'events.new_values', 'actors.name as actor_name',
                    'events.via_agent', 'events.access_token_name'])
                ->map(function ($event) {
                    $event->old_values = json_decode($event->old_values ?? 'null');
                    $event->new_values = json_decode($event->new_values ?? 'null');
                    $event->via_agent = (bool) $event->via_agent;
                    $event->channel_label = $event->via_agent ? 'عبر وكيل ذكي' : null;

                    return $event;
                }),
            'notes' => DB::table('notes')->where('record_id', $id)
                ->orderByDesc('id')->get(['id', 'body', 'created_at']),
        ];
    }

    /** Incoming records can be archived; issued letters and circulars can be marked sent. */
    public function updateStatus(Request $request, string $id)
    {
        $data = $request->validate(['status' => ['required', Rule::in(['archived', 'sent'])]]);
        DB::transaction(function () use ($id, $request, $data) {
            $record = DB::table('correspondence_records')->where('id', $id)->lockForUpdate()->first();
            abort_if($record === null, 404);
            $next = $data['status'];
            if ($record->record_type === 'incoming') {
                abort_unless($next === 'archived', 409, 'الإجراء المتاح للوارد هو الأرشفة.');
                if ($record->incoming_status === 'archived') {
                    return;
                }
                $current = 'pending_archive';
                $changes = ['incoming_status' => $next];
            } else {
                abort_unless($next === 'sent' && DB::table('issuances')->where('record_id', $id)->exists(),
                    409, 'يجب اعتماد الكتاب قبل تسجيل الإرسال.');
                if ($record->sent_at !== null) {
                    return;
                }
                $current = 'issued';
                $changes = ['sent_at' => now()];
                if ($record->record_type === 'circular' && $record->requires_reply) {
                    $changes['tracks_circular_replies'] = true;
                    $count = CircularRecipients::snapshot((int) $id);
                    RecordEvents::log($id, $request->user()->id, 'circular_recipients_captured', ['recipient_count' => $count]);
                }
            }
            DB::table('correspondence_records')->where('id', $id)->update($changes);
            RecordEvents::log($id, $request->user()->id, 'status_changed', ['status' => $next], ['status' => $current]);
        });

        return response()->noContent();
    }

    public function updateCircularRecipient(UpdateCircularRecipientRequest $request, string $id, string $organizationId)
    {
        CircularRecipients::update((int) $id, (int) $organizationId, $request->validated(), $request->user()->id);

        return response()->noContent();
    }

    /** Replaces the record's tags. */
    public function syncTags(Request $request, string $id)
    {
        $data = $request->validate([
            'tag_ids' => 'present|array|max:50',
            'tag_ids.*' => 'required|integer|distinct|exists:record_tags,id',
        ]);
        DB::transaction(function () use ($request, $id, $data) {
            $record = DB::table('correspondence_records')->where('id', $id)->lockForUpdate()->first();
            abort_if($record === null, 404);
            $old = DB::table('record_tag')->where('record_id', $id)->orderBy('tag_id')->pluck('tag_id')->map(fn ($tag) => (int) $tag)->all();
            $new = array_map('intval', $data['tag_ids']);
            sort($new);
            if ($old === $new) {
                return;
            }
            DB::table('record_tag')->where('record_id', $id)->delete();
            DB::table('record_tag')->insert(array_map(fn ($tag) => ['record_id' => $id, 'tag_id' => $tag], $new));
            RecordEvents::log($id, $request->user()->id, 'tags_changed', ['tag_ids' => $new], ['tag_ids' => $old]);
        });

        return ['tags' => RecordTags::forRecords([(int) $id])[(int) $id] ?? []];
    }

    /** Permanently deletes a record that was not approved or issued, with its files and history. */
    public function destroy(Request $request, string $id)
    {
        Deletion::record($request->user(), (int) $id);

        return response()->noContent();
    }

    private function statusLabel(object $record): string
    {
        if ($record->record_type === 'incoming') {
            return $record->incoming_status === 'archived' ? 'مؤرشف' : 'بانتظار الأرشفة';
        }
        if ($record->issued_at !== null) {
            return $record->sent_at !== null ? 'صادر ومرسل' : 'صادر';
        }

        return $record->approval_status === 'submitted' ? 'بانتظار الاعتماد' : 'مسودة';
    }
}
