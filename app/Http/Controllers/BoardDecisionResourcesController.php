<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreNoteRequest;
use App\Support\BoardDecisionEvents;
use App\Support\RichText;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class BoardDecisionResourcesController extends Controller
{
    public function show(int $decision): JsonResponse
    {
        abort_unless($this->decision($decision)->exists(), 404);

        return response()->json([
            'attachments' => DB::table('board_decision_attachments')->where('board_decision_id', $decision)
                ->latest('id')->get(['id', 'original_name', 'media_type', 'byte_size', 'created_at']),
            'notes' => DB::table('board_decision_notes as notes')->where('notes.board_decision_id', $decision)
                ->leftJoin('users', 'users.id', '=', 'notes.created_by')->latest('notes.id')
                ->get(['notes.id', 'notes.body', 'notes.created_at', 'users.name as author']),
            'tags' => DB::table('board_decision_tag as assignment')->where('assignment.board_decision_id', $decision)
                ->join('record_tags as tags', 'tags.id', '=', 'assignment.tag_id')->orderBy('tags.name')
                ->get(['tags.id', 'tags.name']),
        ]);
    }

    public function storeAttachment(Request $request, int $decision): JsonResponse
    {
        $file = $request->validate(['file' => 'required|file|mimes:pdf,png,jpg,jpeg,docx,xlsx,pptx,txt|max:20480'])['file'];
        abort_unless($this->decision($decision)->exists(), 404);
        $key = $file->store('board-decisions', 'local');
        abort_if($key === false, 500);

        try {
            $id = DB::transaction(function () use ($decision, $file, $key, $request): int {
                abort_unless($this->decision($decision)->lockForUpdate()->first(), 404);

                $name = mb_substr($file->getClientOriginalName(), 0, 255);
                $attachment = DB::table('board_decision_attachments')->insertGetId([
                    'board_decision_id' => $decision,
                    'original_name' => $name,
                    'storage_key' => $key,
                    'media_type' => $file->getMimeType() ?? 'application/octet-stream',
                    'byte_size' => $file->getSize(),
                    'created_by' => $request->user()->id,
                ]);
                BoardDecisionEvents::log($decision, $request->user()->id, 'attachment_added', ['id' => $attachment, 'name' => $name]);

                return $attachment;
            });
        } catch (Throwable $error) {
            Storage::disk('local')->delete($key);
            throw $error;
        }

        return response()->json(['id' => $id], 201);
    }

    public function attachment(Request $request, int $decision, int $attachment): StreamedResponse
    {
        abort_unless($this->decision($decision)->exists(), 404);
        $file = DB::table('board_decision_attachments')->where('board_decision_id', $decision)->find($attachment);
        abort_unless($file && Storage::disk('local')->exists($file->storage_key), 404);

        return AttachmentController::send($file->storage_key, $file->original_name, $file->media_type, $request->boolean('inline'));
    }

    public function storeNote(StoreNoteRequest $request, int $decision): JsonResponse
    {
        $body = RichText::sanitize($request->validated('body'), RichText::SHORT);
        if (blank(RichText::plainText($body))) {
            throw ValidationException::withMessages(['body' => 'اكتب نص الملاحظة.']);
        }
        $id = DB::transaction(function () use ($request, $decision, $body): int {
            abort_unless($this->decision($decision)->lockForUpdate()->first(), 404);

            $note = DB::table('board_decision_notes')->insertGetId([
                'board_decision_id' => $decision,
                'body' => $body,
                'created_by' => $request->user()->id,
            ]);
            BoardDecisionEvents::log($decision, $request->user()->id, 'note_added', ['body' => $body]);

            return $note;
        });

        return response()->json(['id' => $id], 201);
    }

    public function syncTags(Request $request, int $decision): Response
    {
        $ids = $request->validate([
            'tag_ids' => 'present|array|list|max:50',
            'tag_ids.*' => 'required|integer|distinct|exists:record_tags,id',
        ])['tag_ids'];

        $ids = array_map('intval', $ids);
        sort($ids);
        DB::transaction(function () use ($decision, $ids, $request): void {
            abort_unless($this->decision($decision)->lockForUpdate()->first(), 404);
            $assignments = DB::table('board_decision_tag')->where('board_decision_id', $decision);
            $previous = $assignments->orderBy('tag_id')->pluck('tag_id')->map(fn ($id) => (int) $id)->all();
            if ($previous === $ids) {
                return;
            }
            $assignments->delete();
            DB::table('board_decision_tag')->insert(array_map(
                fn ($id) => ['board_decision_id' => $decision, 'tag_id' => $id],
                $ids,
            ));
            $names = DB::table('record_tags')->whereIn('id', array_merge($ids, $previous))->pluck('name', 'id');
            BoardDecisionEvents::log($decision, $request->user()->id, 'tags_changed', [
                'added' => $names->only(array_diff($ids, $previous))->values()->all(),
                'removed' => $names->only(array_diff($previous, $ids))->values()->all(),
            ]);
        });

        return response()->noContent();
    }

    private function decision(int $id): Builder
    {
        return DB::table('board_decisions')->where('id', $id)->whereNull('deleted_at');
    }
}
