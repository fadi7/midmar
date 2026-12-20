<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class IncomingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn();
    }

    public function test_incoming_numbers_run_per_year_of_receipt(): void
    {
        $this->assertSame(1, $this->incoming()['incoming_number']);
        $this->assertSame(2, $this->incoming()['incoming_number']);
        $this->assertSame(1, $this->incoming(['received_on' => '2027-01-02'])['incoming_number']);
        $this->assertSame(3, $this->incoming()['incoming_number']);

        $record = DB::table('correspondence_records')->where('id', $this->incoming()['id'])->first();
        $this->assertSame('incoming', $record->record_type);
        $this->assertSame('pending_archive', $record->incoming_status);
        $this->assertSame(2026, (int) $record->incoming_year);
        $this->assertDatabaseHas('record_events', ['record_id' => $record->id, 'event_type' => 'incoming_registered']);
    }

    public function test_incoming_requires_the_receipt_details(): void
    {
        $this->postJson('/api/records/incoming', ['subject' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['received_on', 'received_via']);
    }

    public function test_incoming_can_be_registered_with_its_pdf(): void
    {
        $id = $this->post('/api/records/incoming', [
            'subject' => 'كتاب مع ملف',
            'received_on' => '2026-02-10',
            'received_via' => 'mail',
            'pdf' => $this->pdf('source.pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');

        $attachment = DB::table('attachments')->where('record_id', $id)->first();
        $this->assertSame('main', $attachment->attachment_role);
        $this->assertSame('source.pdf', $attachment->original_name);
        Storage::disk('local')->assertExists($attachment->storage_key);
    }

    public function test_attachments_allow_one_main_file_and_many_supplementary_files(): void
    {
        $id = $this->incoming()['id'];
        $upload = fn ($role, $file) => $this->post("/api/records/$id/attachments", ['file' => $file, 'attachment_role' => $role], ['Accept' => 'application/json']);

        $upload('main', $this->pdf())->assertCreated();
        $upload('supplementary', UploadedFile::fake()->image('photo.jpg'))->assertCreated();
        $upload('supplementary', $this->pdf('annex.pdf'))->assertCreated();
        $upload('main', $this->pdf())->assertUnprocessable()->assertJsonValidationErrors('attachment_role');
        $upload('supplementary', UploadedFile::fake()->create('notes.docx', 10))->assertUnprocessable();

        $this->assertSame(3, DB::table('attachments')->where('record_id', $id)->count());
        $this->assertCount(3, Storage::disk('local')->allFiles('incoming'));
    }

    public function test_a_main_file_is_only_for_incoming_records(): void
    {
        $id = $this->outgoingDraft();

        $this->post("/api/records/$id/attachments", ['file' => $this->pdf(), 'attachment_role' => 'main'], ['Accept' => 'application/json'])
            ->assertForbidden();
        $this->post('/api/records/999999/attachments', ['file' => $this->pdf(), 'attachment_role' => 'main'], ['Accept' => 'application/json'])
            ->assertNotFound();
    }

    public function test_an_attachment_can_be_downloaded_from_its_record_only(): void
    {
        $id = $this->incoming()['id'];
        $other = $this->incoming()['id'];
        $attachmentId = $this->post("/api/records/$id/attachments", ['file' => $this->pdf('scan.pdf'), 'attachment_role' => 'main'], ['Accept' => 'application/json'])->json('id');

        $this->assertStringContainsString(rawurlencode('وارد 1-2026.pdf'),
            $this->get("/api/records/$id/attachments/$attachmentId")->assertOk()->headers->get('Content-Disposition'));
        $this->get("/api/records/$other/attachments/$attachmentId")->assertNotFound();
    }

    public function test_incoming_is_archived_once(): void
    {
        $id = $this->incoming()['id'];

        $this->patchJson("/api/records/$id/status", ['status' => 'sent'])->assertStatus(409);
        $this->patchJson("/api/records/$id/status", ['status' => 'archived'])->assertNoContent();
        $this->patchJson("/api/records/$id/status", ['status' => 'archived'])->assertNoContent();

        $this->assertSame('archived', DB::table('correspondence_records')->where('id', $id)->value('incoming_status'));
        $this->assertSame(1, DB::table('record_events')->where('record_id', $id)->where('event_type', 'status_changed')->count());
    }

    public function test_record_details_include_its_history(): void
    {
        $id = $this->incoming(['organization_id' => $this->organization('الاتحاد الأردني للدراجات')])['id'];
        $this->postJson("/api/records/$id/notes", ['body' => 'تمت الإحالة إلى اللجنة الفنية'])->assertCreated();

        $this->getJson("/api/records/$id")->assertOk()
            ->assertJsonPath('record.subject', 'طلب استضافة بطولة')
            ->assertJsonPath('record.organization', 'الاتحاد الأردني للدراجات')
            ->assertJsonPath('record.registration_number', 1)
            ->assertJsonPath('record.verification_url', null)
            ->assertJsonPath('events.0.event_type', 'note_added')
            ->assertJsonPath('events.0.note_text', 'تمت الإحالة إلى اللجنة الفنية')
            ->assertJsonPath('events.1.event_type', 'incoming_registered');

        $this->getJson('/api/records/999999')->assertNotFound();
    }
}
