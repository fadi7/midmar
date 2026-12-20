<?php

namespace Tests\Feature;

use App\Support\RichText;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** HTML from the rich-text editor is sanitized on save; search and limits use its plain text. */
class RichTextTest extends TestCase
{
    public function test_scripts_handlers_and_javascript_links_are_stripped_but_formatting_survives(): void
    {
        $this->signIn();
        $body = '<p style="text-align: center; color: red">مرحبا <strong>بكم</strong> <em>جميعًا</em></p>'
            .'<script>alert(1)</script><img src=x onerror="alert(1)">'
            .'<h2 style="text-align: right" dir="rtl">العنوان</h2><ul dir="ltr"><li>أولًا</li></ul>'
            .'<p><a href="javascript:alert(1)">خطر</a> <a href="https://acf.example/x" target="_self" onclick="x()">الموقع</a> <a href="mailto:a@b.c">بريد</a></p>'
            .'<table><tbody><tr><td colspan="2" style="color:red">خلية</td></tr></tbody></table><div>نص</div>';

        $id = $this->incoming(['body' => $body])['id'];
        $saved = DB::table('correspondence_records')->where('id', $id)->value('body');

        foreach (['<script', 'onerror', 'onclick', 'javascript:', '<img', 'color', '_self', '<div'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $saved);
        }
        $this->assertStringContainsString('<p style="text-align:center;">مرحبا <strong>بكم</strong> <em>جميعًا</em></p>', $saved);
        $this->assertStringContainsString('<h2 style="text-align:right;" dir="rtl">العنوان</h2><ul dir="ltr"><li>أولًا</li></ul>', $saved);
        $this->assertStringContainsString('<a href="https://acf.example/x" rel="noopener noreferrer" target="_blank">الموقع</a>', $saved);
        $this->assertStringContainsString('<a href="mailto:a@b.c" rel="noopener noreferrer" target="_blank">بريد</a>', $saved);
        $this->assertStringContainsString('<td colspan="2">خلية</td>', $saved);
        $this->assertStringContainsString("العنوان\nأولًا", DB::table('correspondence_records')->where('id', $id)->value('body_text'));
    }

    public function test_notes_use_the_smaller_set_and_events_keep_the_sanitized_html(): void
    {
        $this->signIn();
        $id = $this->incoming()['id'];

        $this->postJson("/api/records/$id/notes", ['body' => '<p><strong>مهم</strong> <h2>عنوان</h2><script>x</script></p><table><tr><td>x</td></tr></table>'])->assertCreated();
        $note = DB::table('notes')->where('record_id', $id)->value('body');
        $this->assertStringContainsString('<strong>مهم</strong>', $note);
        $this->assertStringNotContainsString('<h2', $note);
        $this->assertStringNotContainsString('<table', $note);
        $this->assertStringNotContainsString('script', $note);
        $this->assertSame($note, DB::table('record_events')->where('event_type', 'note_added')->value('note_text'));

        $this->postJson("/api/records/$id/notes", ['body' => '<p><a href="javascript:x()">رابط</a> <u>تم</u></p>'])->assertCreated();
        $second = DB::table('notes')->where('record_id', $id)->orderByDesc('id')->value('body');
        $this->assertStringNotContainsString('javascript', $second);
        $this->assertStringContainsString('<u>تم</u>', $second);

        $this->postJson("/api/records/$id/notes", ['body' => '<p> </p>'])->assertJsonValidationErrors('body');
    }

    public function test_plain_text_is_stored_unchanged(): void
    {
        $this->signIn();
        $id = $this->incoming(['body' => 'نص قديم: a < b'])['id'];

        $this->assertSame('نص قديم: a < b', DB::table('correspondence_records')->where('id', $id)->value('body'));
        $this->assertSame('نص قديم: a < b', DB::table('correspondence_records')->where('id', $id)->value('body_text'));
    }

    public function test_the_length_limit_counts_the_plain_text(): void
    {
        $this->signIn();
        $note = fn (string $body) => $this->postJson('/api/records/'.$this->incoming()['id'].'/notes', ['body' => $body]);

        // 10,000 characters of text wrapped in heavy markup passes; 10,001 fails.
        $note('<p><strong>'.str_repeat('ب', 5000).'</strong><em>'.str_repeat('ج', 5000).'</em></p>')->assertCreated();
        $note('<p>'.str_repeat('ب', 10001).'</p>')->assertJsonValidationErrors('body');
        $note('<p>'.str_repeat('<strong>ب</strong>', 2000).'</p>')->assertCreated();
        // The raw HTML is capped at 4x the text limit.
        $note('<p>'.str_repeat('<strong></strong>', 3000).'ب</p>')->assertJsonValidationErrors('body');
    }

    public function test_draft_updates_keep_the_searchable_text_in_step(): void
    {
        $this->signIn();
        $id = $this->outgoingDraft(['body' => '<p>القديم</p>']);
        $draft = DB::table('correspondence_records')->find($id);

        $this->putJson("/api/records/outgoing/$id", [
            'subject' => $draft->subject, 'organization_id' => $draft->organization_id, 'signer_id' => $draft->signer_id,
            'draft_document_date' => '2026-03-15', 'body' => '<p>الجديد <script>x</script></p>',
        ])->assertOk();

        $this->assertSame('<p>الجديد </p>', DB::table('correspondence_records')->where('id', $id)->value('body'));
        $this->assertSame('الجديد', DB::table('correspondence_records')->where('id', $id)->value('body_text'));
    }

    public function test_plain_text_conversion(): void
    {
        $this->assertSame("سطر\nسطر ثان\nبند", RichText::plainText('<p>سطر</p><p>سطر&nbsp;ثان</p><ul><li>بند</li></ul>'));
        $this->assertSame('a <b> c', RichText::plainText('a <b> c'));
        $this->assertNull(RichText::plainText(null));
    }
}
