<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Signer management with signature images, and organization logos. */
class SignersAndLogosTest extends TestCase
{
    public function test_signers_are_edited_activated_and_listed_with_inactive_ones(): void
    {
        $this->signIn(['approver']);
        $id = $this->signer();

        $this->patchJson("/api/signers/$id", ['name' => 'سعيد محمد', 'title' => 'الأمين العام المساعد', 'active' => false])
            ->assertOk()->assertJson(['id' => $id, 'name' => 'سعيد محمد', 'active' => false, 'has_signature' => false, 'signature_url' => null]);
        $this->patchJson("/api/signers/$id", ['name' => ''])->assertJsonValidationErrors('name');
        $this->patchJson('/api/signers/999999', ['active' => true])->assertNotFound();

        $this->getJson('/api/signers')->assertOk()->assertJsonCount(1)->assertJsonPath('0.active', false);
        $this->getJson('/api/outgoing/signers')->assertOk()->assertJsonCount(0);

        $this->patchJson("/api/signers/$id", ['active' => true])->assertOk();
        $this->getJson('/api/outgoing/signers')->assertJsonCount(1);
    }

    public function test_a_signature_image_is_uploaded_replaced_served_and_removed(): void
    {
        $this->signIn(['approver']);
        $id = $this->signer();

        $first = $this->post("/api/signers/$id/signature", ['signature' => UploadedFile::fake()->image('sig.png', 300, 100)], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('has_signature', true)->json();
        $key = DB::table('signers')->where('id', $id)->value('signature_storage_key');
        Storage::disk('local')->assertExists($key);
        $this->assertStringStartsWith("https://archive.test/api/signers/$id/signature?v=", $first['signature_url']);
        $this->get("/api/signers/$id/signature")->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->post("/api/signers/$id/signature", ['signature' => UploadedFile::fake()->image('sig.jpg')], ['Accept' => 'application/json'])->assertCreated();
        Storage::disk('local')->assertMissing($key);

        $this->post("/api/signers/$id/signature", ['signature' => UploadedFile::fake()->image('sig.gif')], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors('signature');
        $this->post("/api/signers/$id/signature", ['signature' => UploadedFile::fake()->image('big.png')->size(2049)], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors('signature');

        $this->deleteJson("/api/signers/$id/signature")->assertNoContent();
        $this->assertFalse((bool) DB::table('signers')->where('id', $id)->value('has_signature'));
        $this->assertCount(0, Storage::disk('local')->allFiles('signatures'));
        $this->get("/api/signers/$id/signature")->assertNotFound();
    }

    public function test_clerks_cannot_manage_signers(): void
    {
        $this->signIn(['clerk']);
        $id = $this->signer();

        $this->getJson('/api/signers')->assertOk();
        $this->patchJson("/api/signers/$id", ['active' => false])->assertForbidden();
        $this->post("/api/signers/$id/signature", ['signature' => UploadedFile::fake()->image('sig.png')], ['Accept' => 'application/json'])->assertForbidden();
        $this->get("/api/signers/$id/signature")->assertForbidden();
    }

    public function test_an_organization_logo_is_uploaded_replaced_and_removed(): void
    {
        $this->signIn(['clerk']);
        $id = $this->organization();

        $url = $this->post("/api/organizations/$id/logo", ['logo' => UploadedFile::fake()->image('logo.png', 120, 120)], ['Accept' => 'application/json'])
            ->assertCreated()->json('logo_url');
        $this->assertStringStartsWith("https://archive.test/api/organizations/$id/logo?v=", $url);
        $key = DB::table('organizations')->where('id', $id)->value('logo_storage_key');
        Storage::disk('local')->assertExists($key);
        $this->get("/api/organizations/$id/logo")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->getJson('/api/organizations')->assertJsonPath('0.logo_url', $url);

        $this->post("/api/organizations/$id/logo", ['logo' => UploadedFile::fake()->image('logo.jpg')], ['Accept' => 'application/json'])->assertCreated();
        Storage::disk('local')->assertMissing($key);

        $svg = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $this->post("/api/organizations/$id/logo", ['logo' => $svg], ['Accept' => 'application/json'])->assertJsonValidationErrors('logo');
        $this->post("/api/organizations/$id/logo", ['logo' => UploadedFile::fake()->image('big.png')->size(1025)], ['Accept' => 'application/json'])
            ->assertJsonValidationErrors('logo');
        $this->post('/api/organizations/999999/logo', ['logo' => UploadedFile::fake()->image('logo.png')], ['Accept' => 'application/json'])->assertNotFound();

        $this->deleteJson("/api/organizations/$id/logo")->assertNoContent();
        $this->assertCount(0, Storage::disk('local')->allFiles('organization-logos'));
        $this->getJson('/api/organizations')->assertJsonPath('0.logo_url', null);
        $this->get("/api/organizations/$id/logo")->assertNotFound();
    }

    public function test_records_carry_the_organization_logo_url(): void
    {
        $this->signIn();
        $bundled = DB::table('organizations')->insertGetId(['name' => 'اتحاد الإمارات للدراجات', 'logo_path' => 'images/organizations/uae.png']);
        $uploaded = $this->organization('الاتحاد السعودي للدراجات');
        $logo = $this->post("/api/organizations/$uploaded/logo", ['logo' => UploadedFile::fake()->image('logo.png')], ['Accept' => 'application/json'])->json('logo_url');
        $first = $this->incoming(['organization_id' => $bundled])['id'];
        $this->incoming(['organization_id' => $uploaded]);
        $this->incoming();

        $this->getJson('/api/records')->assertJsonPath('data.0.organization_logo_url', null)
            ->assertJsonPath('data.1.organization_logo_url', $logo)
            ->assertJsonPath('data.2.organization_logo_url', 'https://archive.test/images/organizations/uae.png')
            ->assertJsonMissingPath('data.0.logo_storage_key');
        $this->getJson("/api/records/$first")->assertJsonPath('record.organization_logo_url', 'https://archive.test/images/organizations/uae.png');
    }
}
