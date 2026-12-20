<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Download names built from the record number, and inline viewing of PDFs and images. */
class AttachmentNamesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn();
    }

    private function disposition($response): string
    {
        return rawurldecode((string) $response->assertOk()->headers->get('Content-Disposition'));
    }

    public function test_files_are_named_after_the_record_number(): void
    {
        $this->incoming();
        $id = $this->incoming()['id'];
        $annex = $this->post("/api/records/$id/attachments", ['file' => UploadedFile::fake()->image('photo.jpg'), 'attachment_role' => 'supplementary'], ['Accept' => 'application/json'])->json('id');
        $main = $this->post("/api/records/$id/attachments", ['file' => $this->pdf('scan.pdf'), 'attachment_role' => 'main'], ['Accept' => 'application/json'])->json('id');

        $this->getJson("/api/records/$id")
            ->assertJsonPath('attachments.0.download_name', 'وارد 2-2026 (2).jpg')
            ->assertJsonPath('attachments.1.download_name', 'وارد 2-2026.pdf');
        $this->assertStringContainsString('وارد 2-2026.pdf', $this->disposition($this->get("/api/records/$id/attachments/$main")));
        $this->assertStringContainsString('وارد 2-2026 (2).jpg', $this->disposition($this->get("/api/records/$id/attachments/$annex")));

        $issued = $this->issuedOutgoing()['id'];
        $this->assertStringContainsString('صادر 1-2026.pdf', $this->disposition($this->get("/api/records/outgoing/$issued/pdf")));
    }

    public function test_drafts_without_a_number_keep_the_original_name(): void
    {
        $id = $this->outgoingDraft();
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf('مسودة الدعوة.pdf')], ['Accept' => 'application/json']);

        $this->getJson("/api/records/$id")->assertJsonPath('attachments.0.download_name', 'مسودة الدعوة.pdf');
    }

    public function test_inline_viewing_is_for_pdfs_and_images_only(): void
    {
        $id = $this->incoming()['id'];
        $pdf = $this->post("/api/records/$id/attachments", ['file' => $this->pdf(), 'attachment_role' => 'main'], ['Accept' => 'application/json'])->json('id');
        Storage::disk('local')->put('incoming/data.bin', 'binary');
        $other = DB::table('attachments')->insertGetId([
            'record_id' => $id, 'original_name' => 'data.bin', 'storage_key' => 'incoming/data.bin',
            'media_type' => 'application/octet-stream', 'byte_size' => 6, 'sha256' => hash('sha256', 'binary', true),
        ]);

        $this->assertStringStartsWith('inline;', $this->disposition($this->get("/api/records/$id/attachments/$pdf?inline=1")));
        $this->assertStringStartsWith('attachment;', $this->disposition($this->get("/api/records/$id/attachments/$pdf")));
        $this->assertStringStartsWith('attachment;', $this->disposition($this->get("/api/records/$id/attachments/$other?inline=1")));
    }
}
