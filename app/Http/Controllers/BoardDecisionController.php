<?php

namespace App\Http\Controllers;

use App\Services\BoardDecisionPdf;
use App\Support\BoardDecisionEvents;
use App\Support\RichText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;

/**
 * Executive board decisions, in four steps like circulars:
 * a draft is written; an approver approves it, which gives it its yearly number and date, lists the board as
 * it stands then and produces the voting memo; the votes (cast in the board's WhatsApp group) are recorded;
 * once everyone has voted it is issued, and only then does the decision's PDF exist.
 */
class BoardDecisionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $current = now(config('archive.timezone'))->year;
        $filters = $request->validate([
            'year' => 'sometimes|integer|between:1900,9999',
            'tag_id' => 'nullable|integer|exists:record_tags,id',
        ]);
        $year = (int) ($filters['year'] ?? $current);

        return response()->json([
            'year' => $year,
            'years' => DB::table('board_decisions')->whereNotNull('decision_year')->distinct()->pluck('decision_year')
                ->push($year, $current)->map(fn ($value) => (int) $value)->unique()->sortDesc()->values(),
            'next_number' => $this->nextNumber($year),
            // Drafts have no year yet, so they are listed whichever year is shown.
            'decisions' => DB::table('board_decisions as decisions')
                ->leftJoin('board_decision_votes as votes', 'votes.board_decision_id', '=', 'decisions.id')
                ->whereNull('decisions.deleted_at')
                ->when($filters['tag_id'] ?? null, fn ($query, $tag) => $query->whereExists(
                    fn ($assignment) => $assignment->selectRaw('1')->from('board_decision_tag')
                        ->whereColumn('board_decision_tag.board_decision_id', 'decisions.id')->where('tag_id', $tag)
                ))
                ->where(fn ($query) => $query->where('decisions.decision_year', $year)->orWhereNull('decisions.approved_at'))
                ->groupBy('decisions.id', 'decisions.decision_year', 'decisions.decision_number', 'decisions.decided_on',
                    'decisions.subject', 'decisions.approved_at', 'decisions.closed_at', 'decisions.issued_at', 'decisions.created_at')
                ->select('decisions.id', 'decisions.decision_year', 'decisions.decision_number', 'decisions.decided_on',
                    'decisions.subject', 'decisions.approved_at', 'decisions.closed_at', 'decisions.issued_at', 'decisions.created_at')
                ->selectRaw("CAST(COALESCE(SUM(votes.vote = 'agree'), 0) AS UNSIGNED) AS agreed")
                ->selectRaw("CAST(COALESCE(SUM(votes.vote = 'disagree'), 0) AS UNSIGNED) AS disagreed")
                ->selectRaw("CAST(COALESCE(SUM(votes.vote = 'pending'), 0) AS UNSIGNED) AS pending")
                ->selectRaw('COUNT(votes.id) AS voters')
                ->orderByRaw('decisions.approved_at IS NOT NULL')
                ->orderByDesc('decisions.decision_number')->orderByDesc('decisions.id')->get()
                ->each(function (object $decision): void {
                    foreach (['agreed', 'disagreed', 'pending', 'voters'] as $count) {
                        $decision->{$count} = (int) $decision->{$count};
                    }
                }),
        ]);
    }

    public function show(int $decision): JsonResponse
    {
        return response()->json($this->state($decision));
    }

    /** Writes a new draft. */
    public function store(Request $request): JsonResponse
    {
        $data = $this->columns($this->validated($request));
        $actor = $request->user()->id;
        $id = DB::transaction(function () use ($data, $actor): int {
            $id = DB::table('board_decisions')->insertGetId($data + [
                'created_by' => $actor,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            BoardDecisionEvents::log($id, $actor, 'created');

            return $id;
        });

        return response()->json($this->find($id), 201);
    }

    /** Edits the text: anyone who writes while it is a draft; after approval, only an admin. */
    public function update(Request $request, int $decision): JsonResponse
    {
        $current = $this->find($decision);
        if ($current->approved_at) {
            Gate::authorize('edit-record-content');
        }
        $data = $this->validated($request);

        DB::transaction(function () use ($decision, $current, $data, $request): void {
            if ($current->approved_at && isset($data['decision_number'])) {
                $this->lockSequence((int) $current->decision_year);
            }
            $current = DB::table('board_decisions')->whereNull('deleted_at')->where('id', $decision)->lockForUpdate()->first();
            abort_unless($current, 404);
            if ($current->approved_at) {
                Gate::authorize('edit-record-content');
            }
            $changes = $this->columns($data);
            if ($current->approved_at && isset($data['decision_number']) && (int) $data['decision_number'] !== (int) $current->decision_number) {
                Gate::authorize('renumber');
                $this->ensureNumberFree((int) $current->decision_year, (int) $data['decision_number'], $decision);
                $changes['decision_number'] = (int) $data['decision_number'];
            }
            $changes = array_filter($changes, fn ($value, $field) => $current->{$field} !== $value, ARRAY_FILTER_USE_BOTH);
            if ($changes !== []) {
                DB::table('board_decisions')->where('id', $decision)->update($changes + ['updated_at' => now()]);
                BoardDecisionEvents::log($decision, $request->user()->id, 'updated');
            }
        }, 3);

        return response()->json($this->state($decision));
    }

    /** Approves a draft: it takes the year's next number and today's date, and the current board is listed to vote. */
    public function approve(Request $request, int $decision): JsonResponse
    {
        $members = DB::table('executive_board_members')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get();
        if ($members->isEmpty()) {
            throw ValidationException::withMessages(['members' => 'أضف أعضاء المكتب التنفيذي من الإعدادات قبل اعتماد القرار.']);
        }
        $today = now(config('archive.timezone'));

        DB::transaction(function () use ($request, $decision, $members, $today): void {
            $this->lockSequence($today->year);
            $details = DB::table('board_decisions')->whereNull('deleted_at')->where('id', $decision)->lockForUpdate()->first();
            abort_unless($details, 404);
            abort_if($details->approved_at, 409, 'اعتُمد هذا القرار من قبل.');
            $next = $this->nextNumber($today->year);
            if ($next > 9999) {
                throw ValidationException::withMessages(['decision_number' => 'وصل ترقيم قرارات هذه السنة إلى الحد الأقصى.']);
            }
            DB::table('board_decision_sequences')->where('archive_year', $today->year)->update(['last_number' => $next]);
            DB::table('board_decisions')->where('id', $decision)->update([
                'decision_year' => $today->year,
                'decision_number' => $next,
                'decided_on' => $today->toDateString(),
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'updated_at' => now(),
            ]);
            $this->listVoters($decision, $members);
            BoardDecisionEvents::log($decision, $request->user()->id, 'approved', ['number' => $next, 'year' => $today->year]);
        }, 3);

        return response()->json($this->state($decision));
    }

    /** Records one member's vote as it arrives. Once the decision is issued, only an admin may change a vote. */
    public function vote(Request $request, int $decision, int $member): JsonResponse
    {
        $data = $request->validate(['vote' => ['required', Rule::in(array_keys(BoardDecisionPdf::VOTES))]]);

        DB::transaction(function () use ($request, $decision, $member, $data): void {
            $details = DB::table('board_decisions')->whereNull('deleted_at')->where('id', $decision)->lockForUpdate()->first();
            abort_unless($details, 404);
            abort_unless($details->approved_at, 409, 'لا يُصوَّت على القرار قبل اعتماده.');
            abort_if($details->issued_at && ! $request->user()->can('edit-record-content'), 409,
                'صدر القرار؛ تعديل الأصوات بعد الإصدار من صلاحية مدير النظام.');
            $row = DB::table('board_decision_votes')->where('board_decision_id', $decision)->where('member_id', $member);
            $previous = $row->first();
            abort_unless($previous, 404);
            if ($previous->vote === $data['vote']) {
                return;
            }
            $row->update([
                'vote' => $data['vote'],
                'voted_on' => $data['vote'] === 'pending' ? null : now(config('archive.timezone'))->toDateString(),
            ]);
            BoardDecisionEvents::log($decision, $request->user()->id, 'vote_recorded', [
                'member' => trim($previous->honorific.' '.$previous->name),
                'vote' => $data['vote'],
                'previous_vote' => $previous->vote,
            ]);
            $pending = DB::table('board_decision_votes')->where('board_decision_id', $decision)->where('vote', 'pending')->exists();
            DB::table('board_decisions')->where('id', $decision)
                ->update(['closed_at' => $pending ? null : ($details->closed_at ?? now())]);
            if ($pending && $details->closed_at) {
                BoardDecisionEvents::log($decision, $request->user()->id, 'voting_reopened');
            } elseif (! $pending && ! $details->closed_at) {
                BoardDecisionEvents::log($decision, $request->user()->id, 'voting_closed');
            }
        });

        return response()->json($this->state($decision));
    }

    /** Issues the decision once every member has voted; its final wording may be written now. */
    public function issue(Request $request, int $decision): JsonResponse
    {
        $data = $request->validate([
            'issued_statement' => 'nullable|string|max:20000',
            'decision' => 'nullable|string|max:20000',
        ]);
        $wording = RichText::sanitize($data['decision'] ?? null);
        $statement = RichText::sanitize($data['issued_statement'] ?? null);
        if (array_key_exists('issued_statement', $data) && blank(RichText::plainText($statement))) {
            throw ValidationException::withMessages(['issued_statement' => 'اكتب بيان القرار قبل إصداره.']);
        }

        DB::transaction(function () use ($decision, $wording, $statement, $request): void {
            $details = DB::table('board_decisions')->whereNull('deleted_at')->where('id', $decision)->lockForUpdate()->first();
            abort_unless($details, 404);
            abort_if($details->issued_at, 409, 'صدر هذا القرار من قبل.');
            abort_unless($details->closed_at, 409, 'لا يصدر القرار قبل أن يصوّت جميع أعضاء المكتب التنفيذي.');
            $wording = filled(RichText::plainText($wording)) ? trim($wording) : $details->decision;
            if (blank(RichText::plainText($wording))) {
                throw ValidationException::withMessages(['decision' => 'اكتب نص القرار قبل إصداره.']);
            }
            DB::table('board_decisions')->where('id', $decision)->update([
                'issued_statement' => $statement ?? $details->statement,
                'decision' => $wording,
                'issued_at' => now(),
            ]);
            BoardDecisionEvents::log($decision, $request->user()->id, 'issued');
        });

        return response()->json($this->state($decision));
    }

    /** The memo that puts the decision to the board's vote; before approval it is a draft preview without a number. */
    public function ballot(Request $request, BoardDecisionPdf $pdf, int $decision): Response
    {
        $details = $this->find($decision);

        // A draft lists the board as it stands now; an approved memo lists the members who were asked to vote.
        $voters = $details->approved_at ? $this->votes($decision)->all()
            : DB::table('executive_board_members')->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(['honorific', 'name'])->all();

        return $this->pdfResponse($request, $pdf->renderBallot($details, $voters),
            $details->approved_at ? 'تصويت-'.sprintf('%02d', $details->decision_number).'-'.$details->decision_year.'.pdf' : 'مسودة-مذكرة-تصويت.pdf',
            $details->approved_at ? 'ballot-'.$details->decision_number.'-'.$details->decision_year.'.pdf' : 'ballot-draft.pdf');
    }

    /** The issued decision. */
    public function pdf(Request $request, BoardDecisionPdf $pdf, int $decision): Response
    {
        $details = $this->find($decision);
        abort_unless($details->issued_at, 409, 'لم يصدر القرار بعد.');

        return $this->pdfResponse($request, $pdf->render($details, $this->votes($decision)->all()),
            'قرار-'.sprintf('%02d', $details->decision_number).'-'.$details->decision_year.'.pdf',
            'decision-'.$details->decision_number.'-'.$details->decision_year.'.pdf');
    }

    public function destroy(Request $request, int $decision): Response
    {
        $details = $this->find($decision);
        if ($details->approved_at) {
            abort_unless($request->user()->canDeleteAnything(), 403, 'حذف القرارات المعتمدة يتطلب مدير نظام مع التحقق بخطوتين.');
        }
        DB::table('board_decisions')->where('id', $decision)->update(['deleted_at' => now()]);

        return response()->noContent();
    }

    private function pdfResponse(Request $request, string $content, string $name, string $fallback): Response
    {
        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $request->boolean('inline') ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT, $name, $fallback),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'decision_number' => 'nullable|integer|min:1|max:9999',
            'subject' => 'required|string|max:300',
            'statement' => 'required|string|max:20000',
            'proposal' => 'nullable|string|max:20000',
            'decision' => 'nullable|string|max:20000',
        ]);
        foreach (['statement', 'proposal', 'decision'] as $field) {
            if (array_key_exists($field, $data)) {
                $data[$field] = RichText::sanitize($data[$field]);
            }
        }
        if (blank(RichText::plainText($data['statement']))) {
            throw ValidationException::withMessages(['statement' => 'اكتب نص مذكرة التصويت.']);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function columns(array $data): array
    {
        return [
            'subject' => trim($data['subject']),
            'statement' => trim($data['statement']),
            'proposal' => trim($data['proposal'] ?? ''),
        ] + (array_key_exists('decision', $data) ? [
            'decision' => filled(RichText::plainText($data['decision'])) ? trim($data['decision']) : null,
        ] : []);
    }

    /** Copies each member's name and position as they are now, so the decision stays the same if the board changes. */
    private function listVoters(int $decision, Collection $members): void
    {
        DB::table('board_decision_votes')->insert($members->map(fn (object $member): array => [
            'board_decision_id' => $decision,
            'member_id' => $member->id,
            'honorific' => $member->honorific,
            'name' => $member->name,
            'position' => $member->position,
            'vote' => 'pending',
            'voted_on' => null,
            'sort_order' => $member->sort_order,
        ])->all());
    }

    private function nextNumber(int $year): int
    {
        return max(
            (int) DB::table('board_decisions')->where('decision_year', $year)->max('decision_number'),
            (int) DB::table('board_decision_sequences')->where('archive_year', $year)->value('last_number'),
        ) + 1;
    }

    private function lockSequence(int $year): void
    {
        DB::table('board_decision_sequences')->insertOrIgnore(['archive_year' => $year, 'last_number' => 0]);
        DB::table('board_decision_sequences')->where('archive_year', $year)->lockForUpdate()->first();
    }

    private function ensureNumberFree(int $year, int $number, int $except): void
    {
        $taken = DB::table('board_decisions')->where('decision_year', $year)->where('decision_number', $number)
            ->where('id', '<>', $except)->exists();
        if ($taken) {
            throw ValidationException::withMessages(['decision_number' => "الرقم $number مستخدم لقرار آخر في سنة $year."]);
        }
    }

    private function find(int $decision): object
    {
        $details = DB::table('board_decisions')->whereNull('deleted_at')->find($decision);
        abort_unless($details, 404);

        return $details;
    }

    /** @return array{decision: object, votes: Collection, events: Collection} */
    private function state(int $decision): array
    {
        return [
            'decision' => $this->find($decision),
            'votes' => $this->votes($decision),
            'events' => BoardDecisionEvents::forDecision($decision),
        ];
    }

    private function votes(int $decision): Collection
    {
        return DB::table('board_decision_votes')->where('board_decision_id', $decision)
            ->orderBy('sort_order')->orderBy('id')->get(['member_id', 'honorific', 'name', 'position', 'vote', 'voted_on']);
    }
}
