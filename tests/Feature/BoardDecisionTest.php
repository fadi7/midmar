<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BoardDecisionTest extends TestCase
{
    /** @var list<string> The board the migrations put in place, read before each test starts from an empty board. */
    private array $defaultBoard = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->defaultBoard = DB::table('executive_board_members')->orderBy('sort_order')->pluck('name')->all();
        DB::table('executive_board_members')->delete();
    }

    public function test_the_current_board_is_added_by_default(): void
    {
        $this->assertSame(['عضو مثال 3', 'عضو مثال 4', 'عضو مثال 5', 'عضو مثال 6', 'عضو مثال 7'], $this->defaultBoard);
    }

    public function test_a_decision_goes_from_draft_to_approval_to_votes_to_issue(): void
    {
        $this->signIn();
        $president = $this->addMember('الدكتور', 'عضو مثال 3');
        $member = $this->addMember('السيدة', 'عضو مثال 6');
        $third = $this->addMember('السيد', 'عضو مثال 5');

        // A draft has no number, but its memo can already be previewed.
        $id = $this->postJson('/api/board-decisions', $this->decision())->assertCreated()
            ->assertJsonPath('decision_number', null)->json('id');
        $this->assertStringStartsWith('%PDF', $this->get("/api/board-decisions/$id/ballot")->assertOk()->getContent());
        $this->putJson("/api/board-decisions/$id/votes/$president", ['vote' => 'agree'])->assertStatus(409);

        // Approval gives the year's number and lists the board as it stands then.
        $this->putJson("/api/board-decisions/$id", $this->decision(['subject' => 'موضوع معدّل']))->assertOk();
        $this->postJson("/api/board-decisions/$id/approve")->assertOk()
            ->assertJsonPath('decision.decision_number', 1)->assertJsonPath('decision.subject', 'موضوع معدّل')->assertJsonCount(3, 'votes');
        $this->postJson("/api/board-decisions/$id/approve")->assertStatus(409);
        $second = $this->postJson('/api/board-decisions', $this->decision())->json('id');
        $this->postJson("/api/board-decisions/$second/approve")->assertOk()->assertJsonPath('decision.decision_number', 2);

        // Later changes to the board leave the approved decision as it was.
        $this->patchJson("/api/board-members/$member", ['name' => 'اسم جديد', 'sort_order' => null])->assertNoContent();
        $this->addMember('السيد', 'عضو جديد');

        $this->postJson("/api/board-decisions/$id/issue")->assertStatus(409);
        $this->putJson("/api/board-decisions/$id/votes/$president", ['vote' => 'agree'])->assertOk()->assertJsonPath('decision.closed_at', null);
        $this->putJson("/api/board-decisions/$id/votes/$member", ['vote' => 'abstain'])->assertOk();
        $closed = $this->putJson("/api/board-decisions/$id/votes/$third", ['vote' => 'agree'])->assertOk()
            ->assertJsonPath('votes.1.name', 'عضو مثال 6')->json('decision.closed_at');
        $this->assertNotNull($closed);
        $this->putJson("/api/board-decisions/$id/votes/$third", ['vote' => 'pending'])->assertOk()
            ->assertJsonPath('events.0.event_type', 'voting_reopened');
        $this->putJson("/api/board-decisions/$id/votes/$third", ['vote' => 'agree'])->assertOk()
            ->assertJsonPath('events.0.event_type', 'voting_closed')
            ->assertJsonPath('events.1.details.member', 'السيد عضو مثال 5');

        // Every vote is in; the decision needs its wording, then it is issued and its PDF exists.
        $this->get("/api/board-decisions/$id/pdf")->assertStatus(409);
        $this->postJson("/api/board-decisions/$id/issue")->assertJsonValidationErrors('decision');
        $this->postJson("/api/board-decisions/$id/issue", [
            'issued_statement' => '<p><strong>البيان النهائي</strong></p>',
            'decision' => 'قرر المكتب التنفيذي اعتماد الجدول.',
        ])->assertOk()
            ->assertJsonPath('events.0.event_type', 'issued')
            ->assertJsonFragment(['previous_vote' => 'agree', 'vote' => 'pending', 'member' => 'السيد عضو مثال 5'])
            ->assertJsonPath('decision.issued_statement', '<p><strong>البيان النهائي</strong></p>')
            ->assertJsonPath('decision.statement', $this->decision()['statement']);
        $this->postJson("/api/board-decisions/$id/issue")->assertStatus(409);

        $this->getJson('/api/board-decisions?year='.now(config('archive.timezone'))->year)->assertOk()
            ->assertJsonPath('next_number', 3)->assertJsonPath('decisions.1.agreed', 2)->assertJsonPath('decisions.1.pending', 0);
        $pdf = $this->get("/api/board-decisions/$id/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $this->assertStringContainsString(rawurlencode('قرار-01-'), $pdf->headers->get('Content-Disposition'));
    }

    public function test_clerks_write_drafts_and_approvers_approve_and_record_votes(): void
    {
        $admin = $this->signIn();
        $member = $this->addMember('السيد', 'عضو مثال 5');

        $this->signIn(['clerk']);
        $id = $this->postJson('/api/board-decisions', $this->decision())->assertCreated()->json('id');
        $this->putJson("/api/board-decisions/$id", $this->decision())->assertOk();
        $this->postJson("/api/board-decisions/$id/approve")->assertForbidden();
        $this->postJson('/api/board-members', ['honorific' => 'السيد', 'name' => 'عضو', 'position' => 'عضو'])->assertForbidden();

        $this->signIn(['approver']);
        $this->postJson("/api/board-decisions/$id/approve")->assertOk();
        $this->putJson("/api/board-decisions/$id", $this->decision())->assertForbidden();
        $this->putJson("/api/board-decisions/$id/votes/$member", ['vote' => 'maybe'])->assertJsonValidationErrors('vote');
        $this->putJson("/api/board-decisions/$id/votes/$member", ['vote' => 'disagree'])->assertOk();
        $this->postJson("/api/board-decisions/$id/issue", ['decision' => 'نص القرار.'])->assertOk();
        $this->putJson("/api/board-decisions/$id/votes/$member", ['vote' => 'agree'])->assertStatus(409);
        $this->deleteJson("/api/board-decisions/$id")->assertForbidden();

        $this->actingAs($admin);
        $this->putJson("/api/board-decisions/$id/votes/$member", ['vote' => 'agree'])->assertOk()->assertJsonPath('votes.0.vote', 'agree');
    }

    public function test_settings_control_decision_number_and_only_the_admin_can_delete_drafts(): void
    {
        $this->signIn();
        $this->addMember('السيد', 'عضو مثال 5');
        $year = now(config('archive.timezone'))->year;
        $settings = ['type' => 'board_decision', 'year' => $year];
        $this->patchJson('/api/system-settings', $settings + ['next_number' => 25])->assertNoContent();
        $this->getJson('/api/system-settings?year='.$year)->assertOk()
            ->assertJsonFragment(['type' => 'board_decision', 'minimum' => 1, 'next_number' => 25]);

        $draft = $this->postJson('/api/board-decisions', [
            'subject' => 'موضوع القرار',
            'statement' => '<p dir="ltr"><strong>النص المنسق</strong></p><table><tbody><tr><td><p>خلية</p></td></tr></tbody></table>',
        ])->assertCreated()->json('id');
        $statement = $this->getJson("/api/board-decisions/$draft")->assertOk()->json('decision.statement');
        $this->assertStringContainsString('<p dir="ltr"><strong>النص المنسق</strong></p>', $statement);
        $this->assertStringContainsString('<table>', $statement);
        $this->get("/api/board-decisions/$draft/ballot")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson("/api/board-decisions/$draft/approve")->assertOk()->assertJsonPath('decision.decision_number', 25);
        $this->patchJson('/api/system-settings', $settings + ['next_number' => 25])->assertUnprocessable();

        $this->signIn(['clerk']);
        $other = $this->postJson('/api/board-decisions', $this->decision())->assertCreated()->json('id');
        $this->deleteJson("/api/board-decisions/$other")->assertForbidden();
        $this->signIn();
        $this->deleteJson("/api/board-decisions/$other")->assertNoContent();
    }

    public function test_a_decision_can_have_private_attachments_notes_and_tags(): void
    {
        $this->signIn(['clerk']);
        Storage::fake('local');
        $id = $this->postJson('/api/board-decisions', $this->decision())->assertCreated()->json('id');
        $other = $this->postJson('/api/board-decisions', $this->decision())->assertCreated()->json('id');
        $tag = $this->postJson('/api/record-tags', ['name' => 'بطولة'])->assertCreated()->json('id');
        $url = "/api/board-decisions/$id";
        $file = $this->post("$url/attachments", [
            'file' => UploadedFile::fake()->createWithContent('memo.txt', 'Board meeting attachment'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->postJson("$url/notes", ['body' => '<p><strong>مراجعة داخلية</strong></p>'])->assertCreated();
        $this->putJson("$url/tags", ['tag_ids' => [$tag]])->assertNoContent();
        $this->getJson("$url/resources")->assertOk()
            ->assertJsonPath('attachments.0.original_name', 'memo.txt')
            ->assertJsonMissingPath('attachments.0.storage_key')
            ->assertJsonPath('notes.0.body', '<p><strong>مراجعة داخلية</strong></p>')
            ->assertJsonPath('tags.0.name', 'بطولة');
        $this->getJson($url)->assertOk()
            ->assertJsonPath('events.0.event_type', 'tags_changed')
            ->assertJsonPath('events.1.event_type', 'note_added')
            ->assertJsonPath('events.2.details.name', 'memo.txt');
        $this->get("$url/attachments/$file")->assertOk()->assertDownload('memo.txt');
        $this->get("/api/board-decisions/$other/attachments/$file")->assertNotFound();
        $this->getJson("/api/board-decisions?tag_id=$tag")->assertOk()
            ->assertJsonCount(1, 'decisions')->assertJsonPath('decisions.0.id', $id);
        $this->putJson("$url/tags", ['tag_ids' => []])->assertNoContent();
        $this->getJson("$url/resources")->assertJsonCount(0, 'tags');
    }

    public function test_approval_needs_board_members(): void
    {
        $this->signIn();
        $id = $this->postJson('/api/board-decisions', $this->decision())->assertCreated()->json('id');
        $this->postJson("/api/board-decisions/$id/approve")->assertJsonValidationErrors('members');
        $this->assertNull(DB::table('board_decisions')->where('id', $id)->value('approved_at'));
    }

    private function addMember(string $honorific, string $name): int
    {
        return $this->postJson('/api/board-members', ['honorific' => $honorific, 'name' => $name, 'position' => 'عضو'])->assertCreated()->json('id');
    }

    private function decision(array $overrides = []): array
    {
        return $overrides + [
            'subject' => 'اعتماد نقاط درع التفوق العام لسنة 2025',
            'statement' => 'يسر الأمانة العامة أن ترفق جدول نقاط درع التفوق العام.',
            'proposal' => 'وعليه، يُقترح اعتماد جدول النقاط.',
        ];
    }
}
