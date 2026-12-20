<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Outgoing letters and circulars: draft → submitted → approved and issued, or returned to draft. */
class ApprovalWorkflowTest extends TestCase
{
    private User $clerk;

    private User $approver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->approver = User::factory()->roles(['approver'])->create(['name' => 'المعتمد']);
        $this->clerk = $this->signIn(['clerk'], ['name' => 'مدخل البيانات']);
    }

    private function update(int $id, string $subject)
    {
        $draft = DB::table('correspondence_records')->find($id);

        return $this->putJson("/api/records/outgoing/$id", [
            'subject' => $subject, 'organization_id' => $draft->organization_id,
            'signer_id' => $draft->signer_id, 'draft_document_date' => '2026-03-15',
        ]);
    }

    public function test_a_draft_goes_through_submission_return_and_approval(): void
    {
        $id = $this->outgoingDraft();
        $this->assertSame('draft', DB::table('correspondence_records')->where('id', $id)->value('approval_status'));
        $this->postJson("/api/records/outgoing/$id/submit")->assertStatus(422)->assertJson(['message' => 'ارفع ملف PDF قبل الإرسال للاعتماد.']);
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();

        $this->postJson("/api/records/outgoing/$id/submit")->assertOk()->assertJsonPath('approval_status', 'submitted');
        $this->update($id, 'تعديل أثناء الاعتماد')->assertForbidden();
        $admin = $this->signIn();
        $this->update($id, 'تعديل المسودة أثناء الاعتماد')->assertStatus(409);
        $this->assertDatabaseHas('record_events', ['record_id' => $id, 'event_type' => 'submitted_for_approval', 'actor_id' => $this->clerk->id]);

        $this->actingAs($this->approver);
        $this->postJson("/api/records/outgoing/$id/return", [])->assertJsonValidationErrors('note');
        $this->postJson("/api/records/outgoing/$id/return", ['note' => 'صحح اسم الجهة'])->assertOk()
            ->assertJsonPath('approval_status', 'draft')->assertJsonPath('approval_return_note', 'صحح اسم الجهة');
        $this->postJson("/api/records/outgoing/$id/return", ['note' => 'مرة أخرى'])->assertStatus(409);
        $this->postJson("/api/records/outgoing/$id/issue")->assertStatus(409)->assertJson(['message' => 'أرسل المسودة للاعتماد قبل الإصدار.']);
        $this->assertDatabaseHas('record_events', ['record_id' => $id, 'event_type' => 'approval_returned', 'note_text' => 'صحح اسم الجهة']);

        $this->actingAs($this->clerk);
        $this->update($id, 'دعوة مصححة')->assertForbidden();
        $this->actingAs($admin);
        $this->update($id, 'دعوة مصححة')->assertOk();
        $this->actingAs($this->clerk);
        $this->postJson("/api/records/outgoing/$id/submit")->assertOk();
        $this->getJson("/api/records/$id")->assertJsonPath('record.approval_status', 'submitted')
            ->assertJsonPath('record.approval_submitted_by_name', 'مدخل البيانات');

        $this->actingAs($this->approver);
        $this->postJson("/api/records/outgoing/$id/issue")->assertOk()->assertJsonPath('registration_number', 1);
        $this->getJson("/api/records/$id")->assertJsonPath('record.approval_status', 'approved')
            ->assertJsonPath('record.approval_decided_by_name', 'المعتمد')
            ->assertJsonPath('record.approval_return_note', null);
        $this->update($id, 'بعد الإصدار')->assertForbidden();
        $this->postJson("/api/records/outgoing/$id/submit")->assertStatus(409);
        $this->actingAs($admin);
        $this->patchJson("/api/records/$id/content", ['subject' => 'بعد الإصدار'])->assertNoContent();
    }

    public function test_circulars_follow_the_same_workflow(): void
    {
        $id = $this->post('/api/records/circular', ['signer_id' => $this->signer(), 'pdf' => $this->pdf()], ['Accept' => 'application/json'])->json('id');
        $this->postJson("/api/records/circular/$id/submit")->assertOk();

        $this->actingAs($this->approver);
        $this->postJson("/api/records/circular/$id/issue")->assertOk()->assertJsonPath('status', 'issued');
    }

    public function test_the_list_shows_the_approval_state_and_what_awaits_my_approval(): void
    {
        $submitted = $this->outgoingDraft(['subject' => 'بانتظار الاعتماد']);
        $this->post("/api/records/outgoing/$submitted/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json']);
        $this->postJson("/api/records/outgoing/$submitted/submit")->assertOk();
        $this->outgoingDraft(['subject' => 'مسودة']);
        $this->incoming();

        $this->getJson('/api/records?sort=newest')->assertJsonPath('data.1.approval_status', 'draft')
            ->assertJsonPath('data.2.approval_status', 'submitted')->assertJsonPath('data.0.approval_status', null);
        $this->getJson('/api/records?awaiting_approval=1')->assertJsonCount(0, 'data');
        $this->getJson('/api/records?approval_status=draft')->assertJsonCount(1, 'data');

        $this->actingAs($this->approver);
        $this->getJson('/api/records?awaiting_approval=1')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $submitted);
    }
}
