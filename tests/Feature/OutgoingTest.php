<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\Tcpdf\Fpdi;
use Tests\TestCase;

class OutgoingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn();
    }

    public function test_an_outgoing_draft_needs_its_core_fields(): void
    {
        $this->postJson('/api/records/outgoing', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['subject', 'organization_id', 'signer_id', 'draft_document_date']);

        $inactive = $this->signer(['active' => false]);
        $this->postJson('/api/records/outgoing', ['signer_id' => $inactive])->assertJsonValidationErrors('signer_id');
    }

    public function test_a_draft_can_be_edited_and_the_change_is_logged(): void
    {
        $id = $this->outgoingDraft();
        $draft = DB::table('correspondence_records')->find($id);

        $this->putJson("/api/records/outgoing/$id", [
            'subject' => 'دعوة معدلة',
            'organization_id' => $draft->organization_id,
            'signer_id' => $draft->signer_id,
            'draft_document_date' => '2026-03-15',
        ])->assertOk();

        $this->assertSame('دعوة معدلة', DB::table('correspondence_records')->where('id', $id)->value('subject'));
        $event = DB::table('record_events')->where('record_id', $id)->where('event_type', 'draft_updated')->first();
        $this->assertSame(['subject' => 'دعوة معدلة'], json_decode($event->new_values, true));
        $this->assertSame(['subject' => 'دعوة لحضور البطولة العربية'], json_decode($event->old_values, true));
    }

    public function test_issuing_needs_an_uploaded_pdf(): void
    {
        $id = $this->outgoingDraft();

        $this->postJson("/api/records/outgoing/$id/issue")->assertStatus(409)->assertJson(['message' => 'أرسل المسودة للاعتماد قبل الإصدار.']);
        $this->assertDatabaseMissing('issue_reservations', ['record_id' => $id]);
    }

    public function test_issuing_numbers_stamps_and_stores_the_pdf(): void
    {
        $result = $this->issuedOutgoing();
        $id = $result['id'];

        $this->assertSame('issued', $result['status']);
        $this->assertSame(1, $result['registration_number']);
        $this->assertSame('2026-03-15', $result['document_date']);
        $this->assertMatchesRegularExpression('#^https://archive\.test/v/[A-Za-z0-9_-]{12}$#', $result['verification_url']);

        $issuance = DB::table('issuances')->where('record_id', $id)->first();
        $this->assertSame('سعيد أحمد', $issuance->signer_name);
        $attachment = DB::table('attachments')->find($issuance->final_attachment_id);
        $stamped = Storage::disk('local')->get($attachment->storage_key);
        $this->assertSame(hash('sha256', $stamped, true), $attachment->sha256);
        $this->assertSame(1, (new Fpdi)->setSourceFile(StreamReader::createByString($stamped)));
        $this->assertCount(1, Storage::disk('local')->allFiles(), 'The unstamped source PDF is removed after issuance.');
        $this->assertLessThan(strlen($this->pdf()->get()) + 60000, strlen($stamped), 'Stamping (QR, number, date) adds little: page content is compressed.');

        $this->assertStringContainsString(rawurlencode('صادر 1-2026.pdf'), $this->get("/api/records/outgoing/$id/pdf")->assertOk()->headers->get('Content-Disposition'));
        foreach (['draft_created', 'attachment_added', 'issue_number_reserved', 'document_issued'] as $event) {
            $this->assertDatabaseHas('record_events', ['record_id' => $id, 'event_type' => $event]);
        }
    }

    public function test_issuing_twice_returns_the_same_result(): void
    {
        $first = $this->issuedOutgoing();

        $this->postJson("/api/records/outgoing/{$first['id']}/issue")->assertOk()->assertExactJson($first);
        $this->assertSame(1, DB::table('issuances')->count());
    }

    public function test_numbers_run_per_type_and_year_of_the_document_date(): void
    {
        $this->assertSame(1, $this->issuedOutgoing()['registration_number']);
        $this->assertSame(2, $this->issuedOutgoing()['registration_number']);
        $this->assertSame(1, $this->issuedOutgoing(['draft_document_date' => '2027-01-05'])['registration_number']);

        $circular = $this->post('/api/records/circular', ['signer_id' => $this->signer(), 'pdf' => $this->pdf()], ['Accept' => 'application/json'])->json('id');
        $this->assertSame(1, $this->submitAndIssue('circular', $circular)['registration_number']);
    }

    public function test_an_issued_letter_is_locked(): void
    {
        $issued = $this->issuedOutgoing();
        $draft = DB::table('correspondence_records')->find($issued['id']);

        $this->putJson("/api/records/outgoing/{$issued['id']}", [
            'subject' => 'تعديل متأخر', 'organization_id' => $draft->organization_id,
            'signer_id' => $draft->signer_id, 'draft_document_date' => '2026-03-15',
        ])->assertStatus(409);
        $this->post("/api/records/outgoing/{$issued['id']}/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertStatus(409);
    }

    public function test_a_record_is_only_reachable_through_its_own_type(): void
    {
        $id = $this->outgoingDraft();

        $this->postJson("/api/records/circular/$id/issue")->assertNotFound();
        $this->getJson("/api/records/circular/$id/pdf")->assertNotFound();
    }

    public function test_a_circular_needs_a_pdf_and_takes_its_subject_from_the_file_name(): void
    {
        $signer = $this->signer();
        $this->postJson('/api/records/circular', ['signer_id' => $signer])->assertJsonValidationErrors('pdf');

        $id = $this->post('/api/records/circular', ['signer_id' => $signer, 'pdf' => $this->pdf('تعميم البطولات.pdf')], ['Accept' => 'application/json'])
            ->assertCreated()->json('id');

        $this->assertSame('تعميم البطولات', DB::table('correspondence_records')->where('id', $id)->value('subject'));
    }

    public function test_active_signers_are_listed_and_new_ones_can_be_added(): void
    {
        $this->signer(['name' => 'موقع موقوف', 'active' => false]);
        $this->postJson('/api/outgoing/signers', ['name' => 'ليلى حسن', 'title' => 'رئيسة اللجنة'])->assertCreated();

        $this->getJson('/api/outgoing/signers')->assertOk()->assertJsonCount(1)->assertJsonPath('0.name', 'ليلى حسن');
    }

    public function test_the_verification_page_confirms_an_issued_document(): void
    {
        $issued = $this->issuedOutgoing();
        $path = parse_url($issued['verification_url'], PHP_URL_PATH);
        $sha = bin2hex(DB::table('attachments')->where('record_id', $issued['id'])->value('sha256'));

        $this->get($path)->assertOk()->assertSee('data-verification-path="'.ltrim($path, '/').'"', false)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($path)->assertOk()->assertExactJson([
            'record_type' => 'outgoing',
            'registration_number' => 1,
            'document_date' => '2026-03-15',
            'subject' => 'دعوة لحضور البطولة العربية',
            'signer_name' => 'سعيد أحمد',
            'signer_title' => 'الأمين العام',
            'sha256' => $sha,
            'superseded' => 0,
        ]);

        $this->assertSame(15, strlen($path), 'New links are short: /v/ and 12 characters.');
        $this->getJson('/v/'.str_repeat('A', 12))->assertNotFound();

        // Documents issued before links were shortened keep their 43-character and hex links.
        $legacy = random_bytes(32);
        DB::table('issue_reservations')->where('record_id', $issued['id'])->update(['verification_token' => $legacy]);
        $this->getJson('/v/'.rtrim(strtr(base64_encode($legacy), '+/', '-_'), '='))->assertOk()->assertJsonPath('registration_number', 1);
        $this->getJson('/verify/document/'.bin2hex($legacy))->assertOk()->assertJsonPath('registration_number', 1);
        $this->getJson('/v/'.str_repeat('A', 43))->assertNotFound();
    }

    public function test_the_record_details_link_to_the_verification_page(): void
    {
        $issued = $this->issuedOutgoing();

        $this->getJson("/api/records/{$issued['id']}")->assertOk()
            ->assertJsonPath('record.verification_url', $issued['verification_url'])
            ->assertJsonPath('record.registration_number', 1)
            ->assertJsonMissingPath('record.verification_token');
    }
}
