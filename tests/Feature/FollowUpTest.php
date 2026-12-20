<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Reply links, deadlines and notes. */
class FollowUpTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn();
    }

    public function test_an_incoming_reply_links_only_to_an_issued_outgoing_letter(): void
    {
        $id = $this->incoming()['id'];
        $draft = $this->outgoingDraft();
        $issued = $this->issuedOutgoing()['id'];
        $link = fn ($outgoing) => $this->postJson("/api/records/$id/reply-links", ['reply_to_id' => $outgoing]);

        $link($draft)->assertJsonValidationErrors(['reply_to_id' => 'لا يمكن الربط إلا بكتاب صادر أو تعميم تم إصداره.']);
        $link($issued)->assertCreated();
        $this->getJson("/api/records/$id")->assertJsonPath('in_reply_to.0.number', 1)->assertJsonMissingPath('replies');
    }

    public function test_a_circular_receives_replies_only_after_issuance(): void
    {
        $circular = $this->post('/api/records/circular', ['signer_id' => $this->signer(), 'pdf' => $this->pdf()], ['Accept' => 'application/json'])->json('id');
        $incoming = $this->incoming(['organization_id' => $this->organization()])['id'];

        $this->postJson("/api/records/$circular/reply-links", ['reply_id' => $incoming])->assertJsonValidationErrors('reply_id');

        $this->submitAndIssue('circular', $circular);
        $this->postJson("/api/records/$circular/reply-links", ['reply_id' => $incoming])->assertCreated();
        $this->getJson("/api/records/$circular")->assertJsonPath('reply_coverage.replied_organizations', 1);
    }

    public function test_deadlines_can_only_be_extended_forwards_after_issuance(): void
    {
        $id = $this->outgoingDraft(['original_due_on' => '2026-04-01']);
        $extend = fn ($date) => $this->postJson("/api/records/$id/deadline-extensions", ['new_due_on' => $date, 'reason' => 'طلب الاتحاد المضيف']);

        $extend('2026-04-10')->assertNotFound();
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json']);
        $this->submitAndIssue('outgoing', $id);

        $extend('2026-03-30')->assertJsonValidationErrors('new_due_on');
        $extend('2026-04-10')->assertCreated();
        $extend('2026-04-10')->assertJsonValidationErrors('new_due_on');
        $extend('2026-04-20')->assertCreated();

        $this->getJson('/api/deadlines')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.id', $id)->assertJsonPath('0.due_on', '2026-04-20');
        $this->getJson("/api/records/$id")->assertJsonPath('record.due_on', '2026-04-20')
            ->assertJsonCount(2, 'deadline_extensions');
    }

    public function test_drafts_do_not_appear_in_the_deadline_list(): void
    {
        $this->outgoingDraft(['original_due_on' => '2026-04-01']);

        $this->getJson('/api/deadlines')->assertOk()->assertJsonCount(0);
    }

    public function test_an_outgoing_letter_is_marked_sent_after_issuance(): void
    {
        $draft = $this->outgoingDraft();
        $this->patchJson("/api/records/$draft/status", ['status' => 'sent'])->assertStatus(409);

        $issued = $this->issuedOutgoing()['id'];
        $this->patchJson("/api/records/$issued/status", ['status' => 'sent'])->assertNoContent();
        $this->assertNotNull(DB::table('correspondence_records')->where('id', $issued)->value('sent_at'));
    }

    public function test_notes_need_a_body_and_an_existing_record(): void
    {
        $id = $this->incoming()['id'];

        $this->postJson("/api/records/$id/notes", ['body' => ''])->assertJsonValidationErrors('body');
        $this->postJson('/api/records/999999/notes', ['body' => 'x'])->assertNotFound();
        $this->postJson("/api/records/$id/notes", ['body' => 'متابعة هاتفية'])->assertCreated();
        $this->assertDatabaseHas('notes', ['record_id' => $id, 'body' => 'متابعة هاتفية']);
    }
}
