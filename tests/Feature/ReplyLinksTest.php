<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Replies are links between two records: an incoming record answers an issued letter or circular,
 * or an outgoing letter answers an incoming record.
 */
class ReplyLinksTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn(['clerk', 'approver']);
    }

    private function issuedCircular(): int
    {
        $id = $this->post('/api/records/circular', ['signer_id' => $this->signer(), 'pdf' => $this->pdf()], ['Accept' => 'application/json'])->json('id');
        $this->submitAndIssue('circular', $id);

        return $id;
    }

    private function eventValues(int $recordId, string $type): ?array
    {
        return json_decode(DB::table('record_events')->where('record_id', $recordId)->where('event_type', $type)->value('new_values') ?? 'null', true);
    }

    public function test_an_incoming_record_replies_to_an_issued_letter_from_either_side(): void
    {
        $letter = $this->issuedOutgoing()['id'];
        $incoming = $this->incoming()['id'];

        $this->postJson("/api/records/$incoming/reply-links", ['reply_to_id' => $letter])->assertCreated()
            ->assertJsonPath('reply_record_id', $incoming)->assertJsonPath('target_record_id', $letter);
        // The same pair again, from the other side, changes nothing.
        $this->postJson("/api/records/$letter/reply-links", ['reply_id' => $incoming])->assertOk();
        $this->assertSame(1, DB::table('record_reply_links')->count());
        foreach ([$incoming, $letter] as $id) {
            $this->assertSame(['reply_record_id' => $incoming, 'target_record_id' => $letter], $this->eventValues($id, 'reply_linked'));
        }
        $this->assertSame(2, DB::table('record_events')->where('event_type', 'reply_linked')->count());
    }

    public function test_an_outgoing_letter_in_any_state_replies_to_an_incoming_record(): void
    {
        $incoming = $this->incoming()['id'];
        $draft = $this->outgoingDraft();

        $this->postJson("/api/records/$draft/reply-links", ['reply_to_id' => $incoming])->assertCreated()
            ->assertJsonPath('reply_record_id', $draft)->assertJsonPath('target_record_id', $incoming);
        $this->getJson("/api/records/$incoming")->assertJsonPath('replies_received.0.id', $draft)
            ->assertJsonPath('replies_received.0.record_type', 'outgoing')
            ->assertJsonPath('replies_received.0.issued_at', null)
            ->assertJsonCount(0, 'in_reply_to')
            ->assertJsonMissingPath('reply_coverage');
    }

    public function test_invalid_pairs_are_refused(): void
    {
        $incoming = $this->incoming()['id'];
        $other = $this->incoming()['id'];
        $draft = $this->outgoingDraft();
        $circular = $this->issuedCircular();
        $letter = $this->issuedOutgoing()['id'];

        $this->postJson("/api/records/$incoming/reply-links", ['reply_to_id' => $other])
            ->assertJsonValidationErrors(['reply_to_id' => 'الوارد يكون ردًا على كتاب صادر أو تعميم فقط.']);
        $this->postJson("/api/records/$incoming/reply-links", ['reply_to_id' => $draft])
            ->assertJsonValidationErrors(['reply_to_id' => 'لا يمكن الربط إلا بكتاب صادر أو تعميم تم إصداره.']);
        $this->postJson("/api/records/$circular/reply-links", ['reply_to_id' => $incoming])
            ->assertJsonValidationErrors(['reply_to_id' => 'التعميم لا يكون ردًا على معاملة.']);
        $this->postJson("/api/records/$letter/reply-links", ['reply_to_id' => $circular])
            ->assertJsonValidationErrors(['reply_to_id' => 'الكتاب الصادر يكون ردًا على معاملة واردة فقط.']);
        $this->postJson("/api/records/$incoming/reply-links", ['reply_to_id' => $incoming])
            ->assertJsonValidationErrors(['reply_to_id' => 'لا يمكن ربط المعاملة بنفسها.']);
        $this->postJson("/api/records/$incoming/reply-links", ['reply_to_id' => 999999])->assertJsonValidationErrors('reply_to_id');
        $this->postJson("/api/records/$incoming/reply-links", ['reply_to_id' => $letter, 'reply_id' => $draft])->assertJsonValidationErrors('reply_to_id');
        $this->postJson("/api/records/$incoming/reply-links", [])->assertJsonValidationErrors(['reply_to_id', 'reply_id']);
        $this->postJson('/api/records/999999/reply-links', ['reply_to_id' => $letter])->assertNotFound();
        $this->assertSame(0, DB::table('record_reply_links')->count());
    }

    public function test_a_circular_collects_several_replies_and_counts_the_organizations(): void
    {
        $circular = $this->issuedCircular();
        $jordan = $this->organization('الاتحاد الأردني للدراجات');
        $egypt = $this->organization();
        $first = $this->incoming(['organization_id' => $jordan, 'received_on' => '2026-12-02', 'reply_to_ids' => [$circular]])['id'];
        $second = $this->incoming(['organization_id' => $jordan, 'received_on' => '2026-12-01', 'reply_to_ids' => [$circular]])['id'];
        $third = $this->incoming(['organization_id' => $egypt, 'received_on' => '2026-12-03'])['id'];
        $this->post("/api/records/$third/attachments", ['file' => $this->pdf(), 'attachment_role' => 'main'], ['Accept' => 'application/json']);
        $this->postJson("/api/records/$circular/reply-links", ['reply_id' => $third])->assertCreated();

        $received = $this->getJson("/api/records/$circular")->assertOk()
            ->assertJsonPath('reply_coverage', ['replied_organizations' => 2])
            ->assertJsonCount(0, 'in_reply_to')
            ->assertJsonMissingPath('replies')
            ->json('replies_received');
        $this->assertSame([$second, $first, $third], array_column($received, 'id'));
        $this->assertSame(['id', 'record_type', 'number', 'year', 'subject', 'date', 'organization_id', 'organization',
            'organization_logo_url', 'main_attachment_id', 'main_attachment_type', 'issued_at', 'linked_at'], array_keys($received[0]));
        $this->assertSame('application/pdf', $received[2]['main_attachment_type']);
        $this->assertSame('الاتحاد الأردني للدراجات', $received[0]['organization']);
        $this->assertSame(['incoming', 2, 2026, '2026-12-01'], [$received[0]['record_type'], $received[0]['number'], $received[0]['year'], $received[0]['date']]);

        $rows = collect($this->getJson('/api/records')->json('data'))->keyBy('id');
        $this->assertSame(3, $rows[$circular]['reply_count']);
        $this->assertSame(0, $rows[$first]['reply_count']);
    }

    public function test_one_incoming_answers_two_records(): void
    {
        $letter = $this->issuedOutgoing(['subject' => 'دعوة البطولة'])['id'];
        $circular = $this->issuedCircular();

        $incoming = $this->incoming(['reply_to_ids' => [$letter, $circular]])['id'];

        $this->getJson("/api/records/$incoming")->assertOk()->assertJsonCount(0, 'replies_received')
            ->assertJsonCount(2, 'in_reply_to')
            ->assertJsonPath('in_reply_to.0.id', $letter)
            ->assertJsonPath('in_reply_to.0.record_type', 'outgoing')
            ->assertJsonPath('in_reply_to.0.number', 1)
            ->assertJsonPath('in_reply_to.0.year', 2026)
            ->assertJsonPath('in_reply_to.0.subject', 'دعوة البطولة')
            ->assertJsonPath('in_reply_to.0.date', '2026-03-15')
            ->assertJsonPath('in_reply_to.1.record_type', 'circular');
        $this->assertNotNull($this->getJson("/api/records/$incoming")->json('in_reply_to.0.issued_at'));
        $this->getJson("/api/records/$letter")->assertJsonPath('replies_received.0.id', $incoming)->assertJsonMissingPath('reply_coverage');
    }

    public function test_an_outgoing_letter_answers_two_incoming_records_on_creation(): void
    {
        $first = $this->incoming()['id'];
        $second = $this->incoming()['id'];

        $draft = $this->outgoingDraft(['reply_to_ids' => [$first, $second]]);

        $this->getJson("/api/records/$draft")->assertJsonCount(2, 'in_reply_to')
            ->assertJsonPath('in_reply_to.0.id', $first)->assertJsonPath('in_reply_to.1.id', $second);
        $this->assertSame(2, DB::table('record_events')->where('record_id', $draft)->where('event_type', 'reply_linked')->count());
        $rows = collect($this->getJson('/api/records')->json('data'))->keyBy('id');
        $this->assertSame(1, $rows[$first]['reply_count']);
        $this->assertSame(0, $rows[$draft]['reply_count']);
    }

    public function test_reply_to_ids_are_validated_on_creation(): void
    {
        $draft = $this->outgoingDraft();
        $incoming = $this->incoming()['id'];
        $records = DB::table('correspondence_records')->count();

        $this->postJson('/api/records/incoming', ['subject' => 'x', 'received_on' => '2026-02-10', 'received_via' => 'email', 'reply_to_ids' => [$draft]])
            ->assertJsonValidationErrors(['reply_to_ids.0' => 'لا يمكن الربط إلا بكتاب صادر أو تعميم تم إصداره.']);
        $this->postJson('/api/records/incoming', ['subject' => 'x', 'received_on' => '2026-02-10', 'received_via' => 'email', 'reply_to_ids' => [999999]])
            ->assertJsonValidationErrors('reply_to_ids.0');
        $this->postJson('/api/records/outgoing', [
            'subject' => 'رد', 'organization_id' => $this->organization(), 'signer_id' => $this->signer(),
            'draft_document_date' => '2026-03-15', 'reply_to_ids' => [$incoming, $draft],
        ])->assertJsonValidationErrors(['reply_to_ids.1' => 'الكتاب الصادر يكون ردًا على معاملة واردة فقط.'])
            ->assertJsonMissingValidationErrors('reply_to_ids.0');
        $this->post('/api/records/circular', ['signer_id' => $this->signer(), 'pdf' => $this->pdf(), 'reply_to_ids' => [$incoming]], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors('reply_to_ids');

        $this->assertSame($records, DB::table('correspondence_records')->count());
        $this->assertSame(0, DB::table('record_reply_links')->count());
    }

    public function test_links_are_removed_from_either_side_and_logged_on_both(): void
    {
        $letter = $this->issuedOutgoing()['id'];
        $incoming = $this->incoming(['reply_to_ids' => [$letter]])['id'];

        $this->deleteJson("/api/records/$letter/reply-links/$incoming")->assertNoContent();
        $this->deleteJson("/api/records/$incoming/reply-links/$letter")->assertNotFound();
        foreach ([$incoming, $letter] as $id) {
            $this->assertSame(['reply_record_id' => $incoming, 'target_record_id' => $letter], $this->eventValues($id, 'reply_unlinked'));
        }

        $this->postJson("/api/records/$letter/reply-links", ['reply_id' => $incoming])->assertCreated();
        $this->deleteJson("/api/records/$incoming/reply-links/$letter")->assertNoContent();
        $this->assertSame(0, DB::table('record_reply_links')->count());
        $this->assertSame(4, DB::table('record_events')->where('event_type', 'reply_unlinked')->count());
    }

    public function test_deleting_a_record_removes_its_links_and_viewers_cannot_link(): void
    {
        $letter = $this->issuedOutgoing()['id'];
        $incoming = $this->incoming(['reply_to_ids' => [$letter]])['id'];
        $answer = $this->outgoingDraft(['reply_to_ids' => [$incoming]]);
        $other = $this->incoming()['id'];
        $this->assertSame(2, DB::table('record_reply_links')->count());

        // Numbered incoming records cannot be deleted; deleting the draft reply drops only its own link.
        $this->deleteJson("/api/records/$incoming")->assertStatus(409);
        $this->deleteJson("/api/records/$answer")->assertNoContent();
        $this->assertSame(1, DB::table('record_reply_links')->count());
        $this->getJson("/api/records/$incoming")->assertJsonCount(0, 'replies_received')->assertJsonCount(1, 'in_reply_to');
        $this->getJson("/api/records/$letter")->assertJsonCount(1, 'replies_received');

        $this->signIn(['viewer']);
        $this->postJson("/api/records/$other/reply-links", ['reply_to_id' => $letter])->assertForbidden();
        $this->deleteJson("/api/records/$other/reply-links/$letter")->assertForbidden();
    }
}
