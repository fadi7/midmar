<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class RenumberTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn();
    }

    public function test_an_admin_can_choose_the_number_when_issuing(): void
    {
        $id = $this->outgoingDraft();
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson("/api/records/outgoing/$id/submit")->assertOk();

        $result = $this->postJson("/api/records/outgoing/$id/issue", ['registration_number' => 40])->assertOk()->json();

        $this->assertSame(40, $result['registration_number']);
        $this->assertSame(40, DB::table('number_sequences')->where(['record_type' => 'outgoing', 'archive_year' => 2026])->value('last_number'));
        $this->assertSame(41, $this->issuedOutgoing()['registration_number'], 'The sequence continues after the chosen number.');
    }

    public function test_a_chosen_number_cannot_be_one_already_used(): void
    {
        $this->issuedOutgoing();
        $id = $this->outgoingDraft();
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson("/api/records/outgoing/$id/submit")->assertOk();

        $this->postJson("/api/records/outgoing/$id/issue", ['registration_number' => 1])
            ->assertUnprocessable()->assertJson(['message' => 'الرقم 1 مستخدم لكتاب آخر في عام 2026.']);
        $this->assertDatabaseMissing('issue_reservations', ['record_id' => $id]);
    }

    public function test_an_admin_can_renumber_an_issued_letter_with_a_clean_pdf(): void
    {
        $issued = $this->issuedOutgoing();
        $id = $issued['id'];
        $before = DB::table('issuances')->join('attachments', 'attachments.id', '=', 'issuances.final_attachment_id')
            ->where('issuances.record_id', $id)->value('attachments.storage_key');

        $result = $this->post("/api/records/outgoing/$id/renumber", [
            'registration_number' => 7,
            'reason' => 'خطأ في الترقيم',
            'pdf' => $this->pdf(),
        ], ['Accept' => 'application/json'])->assertOk()->json();

        $this->assertSame(7, $result['registration_number']);
        $this->assertSame($issued['verification_url'], $result['verification_url'], 'The verification link stays the same.');
        $after = DB::table('issuances')->join('attachments', 'attachments.id', '=', 'issuances.final_attachment_id')
            ->where('issuances.record_id', $id)->value('attachments.storage_key');
        $this->assertNotSame($before, $after);
        Storage::disk('local')->assertExists([$before, $after]);
        $version = DB::table('issued_document_versions')->where('record_id', $id)->first();
        $this->assertSame($before, $version->storage_key);
        $this->assertSame(hash('sha256', Storage::disk('local')->get($before)), $version->sha256);
        $this->assertSame('خطأ في الترقيم', $version->reason);
        $this->get("/api/records/$id/versions/$version->id")->assertOk();
        $this->getJson($result['verification_url'])
            ->assertJsonPath('previous_versions.0.sha256', $version->sha256);
        $this->assertSame(7, DB::table('number_sequences')->where(['record_type' => 'outgoing', 'archive_year' => 2026])->value('last_number'));

        $event = DB::table('record_events')->where('record_id', $id)->where('event_type', 'number_changed')->first();
        $this->assertSame(['registration_number' => 7], json_decode($event->new_values, true));
        $this->assertSame(['registration_number' => 1], json_decode($event->old_values, true));
        $this->assertSame('خطأ في الترقيم', $event->note_text);
        $this->assertStringContainsString(rawurlencode('صادر 7-2026.pdf'), $this->get("/api/records/outgoing/$id/pdf")->headers->get('Content-Disposition'));
    }

    public function test_renumbering_checks_its_input_and_the_number(): void
    {
        $first = $this->issuedOutgoing();
        $second = $this->issuedOutgoing();
        $url = "/api/records/outgoing/{$second['id']}/renumber";

        $this->postJson($url, [])->assertUnprocessable()
            ->assertJsonValidationErrors(['registration_number', 'reason', 'pdf'])
            ->assertJsonPath('errors.pdf.0', 'ارفع نسخة PDF الأصلية غير المختومة ليُختم عليها الرقم الجديد.');
        $this->post($url, ['registration_number' => $first['registration_number'], 'reason' => 'x', 'pdf' => $this->pdf()],
            ['Accept' => 'application/json'])->assertUnprocessable()->assertJson(['message' => 'الرقم 1 مستخدم لكتاب آخر في عام 2026.']);
        $this->post($url, ['registration_number' => 2, 'reason' => 'x', 'pdf' => $this->pdf()],
            ['Accept' => 'application/json'])->assertUnprocessable()->assertJson(['message' => 'الرقم الجديد مطابق للرقم الحالي.']);

        $draft = $this->outgoingDraft();
        $this->post("/api/records/outgoing/$draft/renumber", ['registration_number' => 9, 'reason' => 'x', 'pdf' => $this->pdf()],
            ['Accept' => 'application/json'])->assertStatus(409);
    }

    public function test_only_admins_can_choose_or_change_a_number(): void
    {
        $issued = $this->issuedOutgoing();
        $id = $this->outgoingDraft();
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson("/api/records/outgoing/$id/submit")->assertOk();

        $this->signIn(['approver']);
        $this->postJson("/api/records/outgoing/$id/issue", ['registration_number' => 30])
            ->assertForbidden()->assertJson(['message' => 'تغيير رقم الصادر من صلاحية مدير النظام فقط.']);
        $this->post("/api/records/outgoing/{$issued['id']}/renumber", ['registration_number' => 9, 'reason' => 'x', 'pdf' => $this->pdf()],
            ['Accept' => 'application/json'])->assertForbidden();
        $this->assertSame(2, $this->postJson("/api/records/outgoing/$id/issue")->assertOk()->json('registration_number'));
    }
}
