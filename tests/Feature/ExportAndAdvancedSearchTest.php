<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;
use ZipArchive;

/** Excel export and the advanced filters of the record list. */
class ExportAndAdvancedSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn();
    }

    /** @return list<list<mixed>> */
    private function rows(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();

        return $rows;
    }

    public function test_the_filtered_list_exports_as_a_right_to_left_xlsx(): void
    {
        $this->incoming(['subject' => 'طلب رعاية', 'organization_id' => $this->organization('الاتحاد الأردني للدراجات'), 'source_document_number' => 'JO-55']);
        $this->incoming(['subject' => 'دعوة اجتماع']);
        $this->issuedOutgoing();

        $response = $this->get('/api/records/export?type=incoming')->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('.xlsx', $response->headers->get('Content-Disposition'));
        $path = $response->baseResponse->getFile()->getPathname();
        $this->assertSame('PK', substr(file_get_contents($path), 0, 2));

        $rows = $this->rows($path);
        $this->assertSame(['رقم القيد', 'النوع', 'الموضوع', 'الجهة', 'التاريخ', 'رقم المصدر', 'الحالة', 'الوسوم'], $rows[0]);
        $this->assertCount(3, $rows);
        $this->assertSame([2, 'وارد', 'دعوة اجتماع'], array_slice($rows[1], 0, 3));
        $this->assertSame([1, 'وارد', 'طلب رعاية', 'الاتحاد الأردني للدراجات', '2026-02-10', 'JO-55', 'بانتظار الأرشفة'], array_slice($rows[2], 0, 7));

        $zip = new ZipArchive;
        $zip->open($path);
        $this->assertStringContainsString('rightToLeft="true"', $zip->getFromName('xl/worksheets/sheet1.xml'));
        $zip->close();

        $this->assertCount(2, $this->rows($this->get('/api/records/export?q=JO-55')->baseResponse->getFile()->getPathname()));
        $this->getJson('/api/records/export?type=memo')->assertJsonValidationErrors('type');
    }

    public function test_viewers_can_export(): void
    {
        $this->incoming();
        $this->signIn(['viewer']);

        $this->get('/api/records/export')->assertOk();
    }

    public function test_every_advanced_filter_narrows_the_list(): void
    {
        $jordan = $this->organization('الاتحاد الأردني للدراجات');
        $byMail = $this->incoming(['received_via' => 'mail', 'received_on' => '2026-01-05', 'organization_id' => $jordan])['id'];
        $byEmail = $this->incoming(['received_via' => 'email', 'received_on' => '2026-02-10'])['id'];
        $nextYear = $this->incoming(['received_on' => '2027-01-03'])['id'];
        $this->patchJson("/api/records/$byEmail/status", ['status' => 'archived'])->assertNoContent();
        $issued = $this->issuedOutgoing(['draft_document_date' => '2026-03-15'])['id'];
        $sent = $this->issuedOutgoing(['draft_document_date' => '2026-03-20'])['id'];
        $this->patchJson("/api/records/$sent/status", ['status' => 'sent'])->assertNoContent();
        $draft = $this->outgoingDraft(['draft_document_date' => '2026-04-01', 'subject' => 'ألف']);
        $this->post("/api/records/$byMail/attachments", ['file' => $this->pdf(), 'attachment_role' => 'main'], ['Accept' => 'application/json'])->assertCreated();

        $ids = fn (string $query) => collect($this->getJson('/api/records?'.$query)->assertOk()->json('data'))->pluck('id')->all();

        $this->assertSame([$draft, $sent, $issued, $byEmail], $ids('date_from=2026-02-01&date_to=2026-12-31&sort=newest'));
        $this->assertSame([$byMail], $ids('date_to=2026-01-31'));
        $this->assertSame([$byMail], $ids("organization_id=$jordan"));
        $this->assertSame([$nextYear, $byMail], $ids('status=pending_archive'));
        $this->assertSame([$byEmail], $ids('status=archived'));
        $this->assertSame([$draft], $ids('status=draft'));
        $this->assertSame([$issued], $ids('status=issued'));
        $this->assertSame([$sent], $ids('status=sent'));
        $this->assertSame([$byMail], $ids('received_via=mail'));
        $this->assertSame([$nextYear], $ids('year=2027'));
        $this->assertSame([$sent, $byEmail], $ids('number=2&year=2026'));
        $this->assertSame([$sent, $issued, $byMail], $ids('has_attachments=1&sort=newest'));
        $this->assertSame([$draft, $nextYear, $byEmail], $ids('has_attachments=0&sort=newest'));
        $this->assertSame([$byMail, $byEmail, $nextYear, $issued, $sent, $draft], $ids('sort=oldest'));
        $this->assertSame($draft, $ids('sort=subject')[0]);

        $this->getJson('/api/records?status=lost&sort=random&year=1990&date_from=2026-02-01&date_to=2026-01-01')
            ->assertJsonValidationErrors(['status', 'sort', 'year', 'date_to']);
    }

    public function test_rows_describe_their_main_file_and_issuance(): void
    {
        $incoming = $this->incoming()['id'];
        $main = $this->post("/api/records/$incoming/attachments", ['file' => UploadedFile::fake()->image('scan.jpg'), 'attachment_role' => 'main'], ['Accept' => 'application/json'])->json('id');
        $this->post("/api/records/$incoming/attachments", ['file' => $this->pdf(), 'attachment_role' => 'supplementary'], ['Accept' => 'application/json'])->assertCreated();
        $issued = $this->issuedOutgoing()['id'];
        $this->incoming();

        $rows = collect($this->getJson('/api/records')->json('data'))->keyBy('id');
        $this->assertEquals(['main_attachment_id' => $main, 'main_attachment_type' => 'image/jpeg', 'attachments_count' => 2, 'issued_at' => null],
            array_intersect_key($rows[$incoming], array_flip(['main_attachment_id', 'main_attachment_type', 'attachments_count', 'issued_at'])));
        $this->assertSame(DB::table('issuances')->where('record_id', $issued)->value('final_attachment_id'), $rows[$issued]['main_attachment_id']);
        $this->assertSame('application/pdf', $rows[$issued]['main_attachment_type']);
        $this->assertNotNull($rows[$issued]['issued_at']);
        $this->assertSame(0, $rows->first()['attachments_count']);
        $this->assertNull($rows->first()['main_attachment_id']);
    }
}
