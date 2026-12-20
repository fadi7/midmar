<?php

namespace Tests\Feature;

use App\Support\PdfText;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ArchiveSearchExpansionTest extends TestCase
{
    public function test_a_main_pdf_fills_blank_details_after_the_response_when_pdftotext_is_available(): void
    {
        $this->signIn();
        $sample = $this->pdf();
        if (! str_contains(PdfText::details($sample->getRealPath()), 'Test page 1')) {
            $this->markTestSkipped('Configure Poppler to run PDF extraction integration tests.');
        }
        $common = ['subject' => 'اختبار تفاصيل من الملف'];
        $incoming = ['received_on' => '2026-02-10', 'received_via' => 'email'];
        $outgoing = ['organization_id' => $this->organization(), 'draft_document_date' => '2026-02-10'];
        $signer = ['signer_id' => $this->signer()];
        foreach (['incoming' => $incoming, 'outgoing' => $outgoing + $signer, 'circular' => $signer] as $type => $specific) {
            $id = $this->post("/api/records/$type", $common + $specific + ['pdf' => $this->pdf()], ['Accept' => 'application/json'])
                ->assertCreated()->json('id');
            $this->assertStringContainsString('Test page 1', DB::table('correspondence_records')->where('id', $id)->value('body_text'));
            $id = $this->post("/api/records/$type", $common + $specific + ['pdf' => $this->pdf(), 'body' => 'نص كتبه الموظف'],
                ['Accept' => 'application/json'])->assertCreated()->json('id');
            $this->assertSame('نص كتبه الموظف', DB::table('correspondence_records')->where('id', $id)->value('body_text'));
        }
    }

    public function test_exact_number_arabic_aliases_and_notes_are_searchable(): void
    {
        $this->signIn();
        $id = $this->post('/api/records/incoming', [
            'subject' => 'كتاب أحمد',
            'received_on' => '2026-02-10',
            'received_via' => 'email',
            'body' => 'تفاصيل الموظف',
            'pdf' => $this->pdf(),
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->incoming(['subject' => 'موضوع مختلف']);
        $this->postJson("/api/records/$id/notes", ['body' => 'تأكيد الإقامة'])->assertCreated();
        foreach (['١/٢٠٢٦', 'احمد', 'تاكيد الاقامة', 'note_added'] as $term) {
            $this->getJson('/api/records?'.http_build_query(['q' => $term]))
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        }
        $this->getJson('/api/records/activity')->assertOk()->assertJsonPath('0.record_id', $id);
        $this->getJson('/api/records?type=circular')->assertOk();
        $this->getJson('/api/records?follow_up=needs_action')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_arabic_indic_and_latin_digits_find_each_other(): void
    {
        $this->signIn();
        $arabicDigits = $this->incoming(['subject' => 'بطولة ٢٠٢٧ للناشئين', 'source_document_number' => 'م/٤٥'])['id'];
        $latinDigits = $this->incoming(['subject' => 'Tour 2028 schedule'])['id'];
        $this->incoming(['subject' => 'موضوع آخر']);

        $ids = fn (string $term) => collect($this->getJson('/api/records?'.http_build_query(['q' => $term]))->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$arabicDigits], $ids('2027'));
        $this->assertSame([$arabicDigits], $ids('٢٠٢٧'));
        $this->assertSame([$arabicDigits], $ids('45'));
        $this->assertSame([$latinDigits], $ids('٢٠٢٨'));
        $this->assertSame([$latinDigits], $ids('۲۰۲۸'));
    }
}
