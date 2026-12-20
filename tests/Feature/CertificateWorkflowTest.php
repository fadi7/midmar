<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;
use ZipArchive;

class CertificateWorkflowTest extends TestCase
{
    public function test_enabled_types_issuance_and_public_verification_follow_the_event(): void
    {
        $this->signIn();
        $event = $this->createEvent();
        $this->getJson('/api/certificate-events')->assertOk()->assertJsonPath('0.total', 0);
        $this->postJson("$event/certificates", [
            'type' => 'follow_up', 'country' => 'SY', 'recipients' => ['خالد علي'],
        ])->assertUnprocessable();
        $this->patchJson($event, ['issue_location' => 'دمشق', 'issue_date' => '2026-12-16'])->assertOk();
        $this->postJson("$event/certificates", [
            'type' => 'participation', 'country' => 'SY', 'recipients' => ['خالد علي - حكم'], 'participation_role' => 'متسابق',
        ])->assertCreated()->assertJsonPath('count', 1);
        $this->postJson("$event/certificates", [
            'type' => 'merit', 'country' => 'AE', 'recipients' => ['ليلى أحمد'],
            'discipline' => 'سباق الطريق', 'placement' => 'الأول',
            'issue_location' => 'دبي', 'issue_date' => '2026-12-20',
        ])->assertCreated();
        $list = $this->getJson('/api/certificate-events')->assertOk()->json('0');
        $this->assertSame(2, (int) $list['total']);
        $this->assertSame(1, (int) $list['participation']);
        $this->assertSame(1, (int) $list['merit']);

        $certificate = DB::table('certificates')->where('country', 'SY')->first();
        $this->patchJson($event, ['certificate_types' => []])->assertUnprocessable();
        $this->patchJson($event, ['certificate_types' => ['follow_up']])->assertOk()
            ->assertJsonPath('certificate_types', ['follow_up'])->assertJsonPath('issue_location', 'دمشق');
        $this->postJson("$event/certificates", [
            'type' => 'participation', 'country' => 'SY', 'recipients' => ['سارة'],
        ])->assertUnprocessable();
        $this->postJson("$event/certificates", [
            'type' => 'follow_up', 'country' => 'AE', 'recipients' => ['سارة'],
        ])->assertCreated();
        $verification = '/c/'.$certificate->verification_code;
        $this->get($verification)->assertOk()->assertSee('شهادة صالحة')->assertSee('خالد علي')->assertSee('حكم')->assertSee('2026-12-16')->assertSee('دمشق');
        $pdf = $this->get("$event/certificates/$certificate->id/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
        $code = 'SY-'.str_pad((string) $certificate->id, 5, '0', STR_PAD_LEFT);
        $this->assertSame('attachment; filename='.$code.'.pdf', $pdf->headers->get('Content-Disposition'));
        $this->getJson('/api/certificates/lookup?code='.strtolower($code))->assertOk()
            ->assertJson(['id' => $certificate->id, 'event_id' => $certificate->certificate_event_id]);
        $this->getJson('/api/certificates/lookup?code=AE-'.$certificate->id)->assertNotFound();

        $archive = $this->get("$event/download?country=SY")->assertOk()->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        try {
            $this->assertTrue($zip->open($archive));
            $this->assertSame(1, $zip->numFiles);
            $this->assertStringStartsWith('%PDF', $zip->getFromName($code.'.pdf'));
        } finally {
            $zip->close();
            unlink($archive);
        }

        $admin = auth()->id();
        $this->assertSame($admin, (int) $certificate->created_by);
        $this->assertDatabaseHas('certificate_activities', ['action' => 'batch_issued', 'actor_id' => $admin]);
        $this->deleteJson("$event/certificates/$certificate->id")->assertNoContent();
        $this->assertDatabaseHas('certificate_activities', ['action' => 'revoked', 'certificate_id' => $certificate->id, 'actor_id' => $admin]);
        $this->deleteJson("$event/certificates/$certificate->id")->assertNotFound();
        $this->assertSame(1, DB::table('certificate_activities')->where('action', 'revoked')->count());
        $this->get($verification)->assertOk()->assertSee('شهادة ملغاة')->assertDontSee('خالد علي');
        $this->get("$event/download?country=SY")->assertNotFound();
        $restore = "$event/certificates/$certificate->id/reactivate";
        $this->signIn(['approver']);
        $this->postJson($restore)->assertForbidden();
        $remove = "$event/certificates/$certificate->id/remove";
        $this->deleteJson($remove)->assertForbidden();
        $this->get($verification)->assertSee('شهادة ملغاة');
        $this->signIn();
        $this->postJson($restore)->assertNoContent();
        $this->get($verification)->assertSee('شهادة صالحة')->assertSee('خالد علي');
        $this->get("$event/certificates/$certificate->id/pdf")->assertOk();
        $this->deleteJson($remove)->assertNoContent();
        $this->get($verification)->assertNotFound();
        $this->get("$event/certificates/$certificate->id/pdf")->assertNotFound();
        $this->getJson($event)->assertJsonCount(2, 'certificates');
        $this->getJson('/api/certificate-events')->assertJsonPath('0.total', 2);
        $this->get('/c/'.str_repeat('0', 32))->assertNotFound();
    }

    public function test_merit_podium_gives_each_filled_place_its_own_country(): void
    {
        $this->signIn();
        $event = $this->createEvent();
        $this->postJson("$event/certificates", ['type' => 'merit', 'discipline' => 'ضد الساعة', 'winners' => [
            ['placement' => 'الأول', 'recipient' => 'سارة', 'country' => 'SY'],
            ['placement' => 'الثالث', 'recipient' => 'أحمد', 'country' => ''],
        ]])->assertJsonValidationErrors('winners.1.country');
        $this->assertDatabaseCount('certificates', 0);

        $this->postJson("$event/certificates", ['type' => 'merit', 'discipline' => 'ضد الساعة', 'winners' => [
            ['placement' => 'الأول', 'recipient' => 'سارة', 'country' => 'SY'],
            ['placement' => 'الثالث', 'recipient' => 'أحمد', 'country' => 'AE'],
        ]])->assertCreated()->assertJsonPath('count', 2);
        $this->assertDatabaseHas('certificates', ['recipient' => 'سارة', 'country' => 'SY', 'placement' => 'الأول', 'discipline' => 'ضد الساعة']);
        $this->assertDatabaseHas('certificates', ['recipient' => 'أحمد', 'country' => 'AE', 'placement' => 'الثالث', 'discipline' => 'ضد الساعة']);
    }

    public function test_excel_template_and_import_issue_only_a_valid_complete_batch(): void
    {
        $this->signIn();
        $event = $this->createEvent();
        $template = $this->get("$event/templates/merit")->assertOk()->streamedContent();
        $this->assertStringStartsWith('PK', $template);

        $this->import($event, [['سارة', 'SY', 'الطريق', 1], ['أحمد', 'AE', 'المضمار', '']])
            ->assertUnprocessable();
        $this->assertDatabaseCount('certificates', 0);

        $result = $this->import($event, [['سارة', 'SY', 'الطريق', 1], ['أحمد', 'AE', 'المضمار', 3]])
            ->assertCreated()->assertJsonPath('count', 2)->json();
        $this->assertDatabaseHas('certificates', ['recipient' => 'سارة', 'country' => 'SY', 'placement' => '1', 'batch_id' => $result['batch_id']]);
        $this->assertDatabaseHas('certificates', ['recipient' => 'أحمد', 'country' => 'AE', 'placement' => '3', 'batch_id' => $result['batch_id']]);
    }

    private function createEvent(): string
    {
        $id = $this->postJson('/api/certificate-events', [
            'name' => 'بطولة الدراجات', 'location' => 'أبوظبي', 'issuer' => 'federation',
            'starts_on' => '2026-12-15', 'ends_on' => '2026-12-17',
            'certificate_types' => ['participation', 'merit'],
        ])->assertCreated()->json('id');

        return '/api/certificate-events/'.$id;
    }

    private function import(string $event, array $rows): TestResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'cert-test-');
        try {
            $writer = new Writer;
            $writer->openToFile($path);
            $writer->addRow(Row::fromValues(['الاسم', 'رمز البلد', 'السباق', 'المركز']));
            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row));
            }
            $writer->close();

            return $this->post("$event/import", [
                'type' => 'merit',
                'workbook' => new UploadedFile($path, 'batch.xlsx', test: true),
            ], ['Accept' => 'application/json']);
        } finally {
            unlink($path);
        }
    }
}
