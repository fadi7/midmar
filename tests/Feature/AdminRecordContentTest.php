<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminRecordContentTest extends TestCase
{
    public function test_only_admins_correct_saved_and_issued_content_without_reissuing_pdf(): void
    {
        $clerk = $this->signIn(['clerk']);
        $id = $this->outgoingDraft();
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson("/api/records/outgoing/$id/submit")->assertOk();
        $admin = $this->signIn(['admin'], [
            'two_factor_secret' => 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP',
            'two_factor_confirmed_at' => now(),
        ]);
        $issued = $this->postJson("/api/records/outgoing/$id/issue")->assertOk()->json();
        $incomingId = $this->incoming()['id'];
        $attachment = DB::table('attachments')->where('record_id', $id)->first();
        $verification = $this->getJson($issued['verification_url'])->assertOk()->json();
        $organizationId = $this->organization('الجهة المصححة');
        $data = ['subject' => 'عنوان مصحح', 'body' => '<p><strong>تفاصيل جديدة</strong></p>', 'organization_id' => $organizationId];

        foreach (['clerk', 'approver', 'viewer'] as $role) {
            $this->signIn([$role]);
            $this->patchJson("/api/records/$id/content", $data)->assertForbidden();
        }

        $this->actingAs($admin);
        $this->getJson('/api/me')->assertJsonPath('abilities.edit_record_content', true)->assertJsonPath('abilities.delete_any', true);
        $this->patchJson("/api/records/$id/content", ['subject' => ''])->assertUnprocessable();
        $this->patchJson("/api/records/$id/content", $data)->assertNoContent();
        $this->patchJson("/api/records/$id/content", ['organization_id' => null])->assertUnprocessable();
        $this->patchJson("/api/records/$incomingId/content", ['body' => null, 'organization_id' => $organizationId])->assertNoContent();
        $this->getJson("/api/records/$incomingId")->assertJsonPath('record.organization_id', $organizationId);
        $this->getJson("/api/records/$id")->assertJsonPath('record.subject', $data['subject'])
            ->assertJsonPath('record.body_text', 'تفاصيل جديدة')
            ->assertJsonPath('record.organization_id', $organizationId)
            ->assertJsonPath('events.0.event_type', 'record_content_updated')
            ->assertJsonPath('record.registration_number', $issued['registration_number']);
        Storage::disk('local')->assertExists($attachment->storage_key);
        $this->assertSame($attachment->sha256, DB::table('attachments')->where('id', $attachment->id)->value('sha256'));
        $this->getJson($issued['verification_url'])->assertJsonPath('sha256', $verification['sha256']);
        $this->assertDatabaseHas('correspondence_records', ['id' => $id, 'created_by' => $clerk->id]);
        $this->deleteJson("/api/records/$id")->assertNoContent();
        $this->assertDatabaseMissing('correspondence_records', ['id' => $id]);
    }

    public function test_history_remains_visible_but_only_admins_can_delete_notes(): void
    {
        $admin = $this->signIn();
        $id = $this->incoming()['id'];
        $note = $this->postJson("/api/records/$id/notes", ['body' => 'متابعةخطاب'])
            ->assertCreated()->json('id');
        $this->getJson('/api/records?'.http_build_query(['q' => 'متابعةخطاب']))->assertJsonCount(1, 'data');

        foreach (['clerk', 'approver', 'viewer'] as $role) {
            $this->signIn([$role]);
            $this->getJson("/api/records/$id")->assertOk()->assertJsonPath('events.0.event_type', 'note_added')->assertJsonPath('notes.0.id', $note);
            $this->getJson('/api/records/activity')->assertOk()->assertJsonPath('0.event_type', 'note_added');
            $this->getJson('/api/records?'.http_build_query(['q' => 'متابعةخطاب']))->assertJsonCount(1, 'data');
            $this->deleteJson("/api/records/$id/notes/$note")->assertForbidden();
        }

        $this->signIn(['clerk']);
        $this->postJson("/api/records/$id/notes", ['body' => 'ملاحظة من الموظف'])->assertCreated();
        $this->actingAs($admin);
        $this->deleteJson("/api/records/$id/notes/$note")->assertNoContent();
    }
}
