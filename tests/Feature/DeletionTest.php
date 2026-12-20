<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Permanent deletion of anything not approved yet, with a trace in deletion_log. */
class DeletionTest extends TestCase
{
    public function test_a_draft_is_deleted_completely_with_its_files(): void
    {
        $clerk = $this->signIn(['clerk']);
        $id = $this->outgoingDraft(['subject' => 'مسودة للحذف']);
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $tag = $this->postJson('/api/record-tags', ['name' => 'عاجل'])->json('id');
        $this->putJson("/api/records/$id/tags", ['tag_ids' => [$tag]])->assertOk();
        $this->postJson("/api/records/$id/notes", ['body' => 'ملاحظة'])->assertCreated();
        $key = DB::table('attachments')->where('record_id', $id)->value('storage_key');
        Storage::disk('local')->assertExists($key);

        $this->deleteJson("/api/records/$id")->assertNoContent();

        $this->assertDatabaseMissing('correspondence_records', ['id' => $id]);
        foreach (['attachments', 'notes', 'record_events', 'record_tag'] as $table) {
            $this->assertSame(0, DB::table($table)->where('record_id', $id)->count(), $table);
        }
        Storage::disk('local')->assertMissing($key);
        $this->assertDatabaseHas('deletion_log', [
            'item_type' => 'record', 'item_id' => $id, 'record_type' => 'outgoing', 'label' => 'مسودة للحذف',
            'actor_id' => $clerk->id, 'via_agent' => false,
        ]);
        $this->getJson('/api/records')->assertJsonCount(0, 'data');
        $this->getJson("/api/records/$id")->assertNotFound();
        $this->deleteJson("/api/records/$id")->assertNotFound();
    }

    public function test_submitted_drafts_can_be_deleted_but_not_issued_or_numbered_incoming_ones(): void
    {
        $this->signIn(['approver']);
        $submitted = $this->outgoingDraft();
        $this->post("/api/records/outgoing/$submitted/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json']);
        $this->postJson("/api/records/outgoing/$submitted/submit")->assertOk();
        $incoming = $this->incoming()['id'];
        $issued = $this->issuedOutgoing()['id'];

        $this->deleteJson("/api/records/$issued")->assertStatus(409)->assertJson(['message' => 'لا يمكن حذف كتاب معتمد أو صادر.']);
        $final = DB::table('issuances')->where('record_id', $issued)->value('final_attachment_id');
        $this->deleteJson("/api/records/$issued/attachments/$final")->assertStatus(409);
        $this->deleteJson("/api/records/$submitted")->assertNoContent();
        $this->deleteJson("/api/records/$incoming")->assertStatus(409)
            ->assertJson(['message' => 'لا يمكن حذف وارد له رقم قيد، حفاظًا على تسلسل الأرقام.']);

        $this->assertDatabaseHas('correspondence_records', ['id' => $incoming]);
        $this->assertDatabaseMissing('correspondence_records', ['id' => $submitted]);
        $this->assertSame(1, DB::table('deletion_log')->count());
    }

    public function test_viewers_cannot_delete(): void
    {
        $this->signIn();
        $id = $this->incoming()['id'];
        $this->signIn(['viewer']);

        $this->deleteJson("/api/records/$id")->assertForbidden();
        $this->assertDatabaseHas('correspondence_records', ['id' => $id]);
    }

    public function test_attachments_and_notes_are_deleted_with_a_trace(): void
    {
        $this->signIn();
        $id = $this->incoming()['id'];
        $attachment = $this->post("/api/records/$id/attachments", ['file' => UploadedFile::fake()->image('scan.jpg'), 'attachment_role' => 'main'], ['Accept' => 'application/json'])->json('id');
        $key = DB::table('attachments')->where('id', $attachment)->value('storage_key');
        $note = $this->postJson("/api/records/$id/notes", ['body' => 'ملاحظة خاطئة'])->json('id');

        $this->deleteJson("/api/records/$id/attachments/$attachment")->assertNoContent();
        $this->deleteJson("/api/records/$id/notes/$note")->assertNoContent();

        Storage::disk('local')->assertMissing($key);
        $this->getJson("/api/records/$id")->assertJsonCount(0, 'attachments')->assertJsonCount(0, 'notes')
            ->assertJsonPath('events.0.event_type', 'note_deleted');
        $this->assertSame(['attachment', 'note'], DB::table('deletion_log')->orderBy('id')->pluck('item_type')->all());
        // The main slot is free again.
        $this->post("/api/records/$id/attachments", ['file' => $this->pdf(), 'attachment_role' => 'main'], ['Accept' => 'application/json'])->assertCreated();
    }

    public function test_an_agent_deletes_its_own_entries_within_ten_minutes_only(): void
    {
        $agent = User::factory()->roles(['clerk', 'approver'])->create(['is_agent' => true]);
        $token = $this->agentToken(agent: $agent);
        $this->signIn(['clerk']);
        $humans = $this->outgoingDraft();

        $this->withToken($token);
        $mine = $this->outgoingDraft();
        $late = $this->outgoingDraft();
        $incoming = $this->incoming()['id'];
        $note = $this->postJson("/api/records/$humans/notes", ['body' => 'ملاحظة الوكيل'])->assertCreated()->json('id');

        $this->deleteJson("/api/records/$mine")->assertNoContent();
        $this->assertDatabaseHas('deletion_log', ['item_id' => $mine, 'actor_id' => $agent->id, 'via_agent' => true, 'access_token_name' => 'مساعد الأرشفة']);
        $this->deleteJson("/api/records/$humans")->assertForbidden()->assertJson(['message' => 'لا يمكن للوكيل الذكي حذف عنصر لم يُدخله بنفسه.']);
        $this->deleteJson("/api/records/$incoming")->assertStatus(409);
        $this->deleteJson("/api/records/$humans/notes/$note")->assertForbidden();

        Carbon::setTestNow(now()->addMinutes(11));
        $this->withToken($token)->deleteJson("/api/records/$late")->assertForbidden()
            ->assertJson(['message' => 'لا يمكن الحذف بعد مرور 10 دقائق على الإدخال.']);
        Carbon::setTestNow();

        $issued = $this->issuedOutgoing()['id'];
        $this->deleteJson("/api/records/$issued")->assertStatus(409);
        $this->assertDatabaseHas('correspondence_records', ['id' => $late]);
    }
}
