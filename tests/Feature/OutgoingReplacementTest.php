<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class OutgoingReplacementTest extends TestCase
{
    public function test_admin_replaces_an_issued_pdf_and_other_users_add_only_supplementary_files(): void
    {
        $admin = $this->signIn();
        $issued = $this->issuedOutgoing();
        $id = $issued['id'];
        $file = DB::table('attachments')->where('record_id', $id)->where('attachment_role', 'main')->first();
        $replace = fn () => $this->post("/api/records/outgoing/$id/replace-pdf", [
            'pdf' => $this->pdf('replacement.pdf', 2), 'reason' => 'تصحيح نسخة الكتاب',
        ], ['Accept' => 'application/json']);

        $this->signIn(['viewer']);
        $replace()->assertForbidden();
        $this->post("/api/records/$id/attachments", [
            'file' => $this->pdf(), 'attachment_role' => 'main',
        ], ['Accept' => 'application/json'])->assertForbidden();
        $this->post("/api/records/$id/attachments", [
            'file' => $this->pdf(), 'attachment_role' => 'supplementary',
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->actingAs($admin);
        $replace()->assertOk()->assertJsonPath('registration_number', $issued['registration_number'])
            ->assertJsonPath('verification_url', $issued['verification_url']);
        $this->assertDatabaseHas('issued_document_versions', ['record_id' => $id, 'storage_key' => $file->storage_key]);
        Storage::disk('local')->assertExists($file->storage_key);
        $this->assertNotSame($file->sha256, DB::table('attachments')->where('id', $file->id)->value('sha256'));
    }
}
