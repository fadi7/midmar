<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\Totp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** System admins: Google Authenticator sign-in and hard deletion of anything, files included. */
class AdminTwoFactorTest extends TestCase
{
    private const SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private function twoFactorAdmin(bool $withTwoFactor = true): User
    {
        $user = User::factory()->roles(['admin'])->create(['password' => 'secret-pass-1']);
        if ($withTwoFactor) {
            $user->refresh()->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        }

        return $user->refresh();
    }

    private function currentCode(): string
    {
        return Totp::code(self::SECRET, intdiv(time(), 30));
    }

    public function test_totp_matches_the_rfc_6238_reference_values(): void
    {
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // "12345678901234567890"
        $this->assertSame('287082', Totp::code($secret, intdiv(59, 30)));
        $this->assertSame('081804', Totp::code($secret, intdiv(1111111109, 30)));
        $this->assertSame(intdiv(1111111109, 30), Totp::verify($secret, '081804', null, 1111111109));
        $this->assertNull(Totp::verify($secret, '081804', intdiv(1111111109, 30), 1111111109));
    }

    public function test_an_admin_signs_in_with_a_code_that_works_once(): void
    {
        $user = $this->twoFactorAdmin();

        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret-pass-1', 'remember' => true])
            ->assertOk()->assertJson(['two_factor' => true]);
        $this->assertGuest();
        $this->postJson('/api/login/two-factor', ['code' => '000000'])->assertJsonValidationErrors('code');
        $this->assertGuest();

        $code = $this->currentCode();
        $this->postJson('/api/login/two-factor', ['code' => $code])->assertNoContent();
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->refresh()->getRememberToken());

        auth()->guard('web')->logout();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secret-pass-1'])->assertJson(['two_factor' => true]);
        $this->postJson('/api/login/two-factor', ['code' => $code])->assertJsonValidationErrors('code');
    }

    public function test_the_code_step_needs_the_password_step_first(): void
    {
        $this->twoFactorAdmin();

        $this->postJson('/api/login/two-factor', ['code' => $this->currentCode()])->assertStatus(419);
        $this->assertGuest();
    }

    public function test_setup_confirms_the_secret_and_grants_delete_any(): void
    {
        $user = $this->twoFactorAdmin(withTwoFactor: false);
        $this->actingAs($user);
        $this->getJson('/api/me')->assertJsonPath('needs_two_factor_setup', true)->assertJsonPath('abilities.delete_any', false);

        $secret = $this->getJson('/api/two-factor/setup')->assertOk()->assertJsonStructure(['secret', 'qr_svg'])->json('secret');
        $this->postJson('/api/two-factor/confirm', ['code' => '000000'])->assertJsonValidationErrors('code');
        $this->postJson('/api/two-factor/confirm', ['code' => Totp::code($secret, intdiv(time(), 30))])->assertNoContent();

        $this->getJson('/api/me')->assertJsonPath('needs_two_factor_setup', false)->assertJsonPath('abilities.delete_any', true);
        $this->getJson('/api/two-factor/setup')->assertConflict();
    }

    public function test_only_admins_use_two_factor_and_it_can_be_reset(): void
    {
        $approver = User::factory()->roles(['approver', 'clerk'])->create();
        $this->actingAs($approver)->getJson('/api/me')->assertJsonPath('needs_two_factor_setup', false)->assertJsonPath('abilities.delete_any', false);
        $this->getJson('/api/two-factor/setup')->assertForbidden();

        $admin = $this->twoFactorAdmin();
        $this->artisan('archive:reset-two-factor', ['email' => $admin->email])->assertSuccessful();
        $this->assertFalse($admin->refresh()->hasTwoFactor());
    }

    public function test_an_admin_hard_deletes_an_issued_letter_with_its_files(): void
    {
        $this->signIn();
        $issued = $this->issuedOutgoing()['id'];
        $numbered = $this->incoming()['id'];
        $files = DB::table('attachments')->where('record_id', $issued)->pluck('storage_key')->all();
        $this->assertNotEmpty($files);

        $this->deleteJson("/api/records/$issued")->assertConflict();

        $this->actingAs($this->twoFactorAdmin());
        $this->deleteJson("/api/records/$issued")->assertNoContent();
        $this->deleteJson("/api/records/$numbered")->assertNoContent();

        foreach (['correspondence_records' => 'id', 'issuances' => 'record_id', 'issue_reservations' => 'record_id', 'attachments' => 'record_id'] as $table => $column) {
            $this->assertSame(0, DB::table($table)->where($column, $issued)->count(), $table);
        }
        foreach ($files as $key) {
            Storage::disk('local')->assertMissing($key);
        }
        $this->assertSame(2, DB::table('deletion_log')->where('item_type', 'record')->count());
    }

    public function test_two_factor_admins_delete_history_entries_and_notes(): void
    {
        $this->signIn();
        $id = $this->issuedOutgoing()['id'];
        $noteId = $this->postJson("/api/records/$id/notes", ['body' => 'ملاحظة للحذف'])->json('id');
        $event = DB::table('record_events')->where('record_id', $id)->whereNull('note_id')->value('id');
        $noteEvent = DB::table('record_events')->where('note_id', $noteId)->value('id');

        $this->deleteJson("/api/records/$id/events/$event")->assertForbidden();

        $this->actingAs($this->twoFactorAdmin());
        $this->deleteJson("/api/records/$id/events/$noteEvent")->assertConflict();
        $this->deleteJson("/api/records/$id/events/$event")->assertNoContent();
        $this->deleteJson("/api/records/$id/notes/$noteId")->assertNoContent();

        $this->assertNull(DB::table('record_events')->find($event));
        $this->assertNull(DB::table('notes')->find($noteId));
        $this->assertSame(1, DB::table('deletion_log')->where('item_type', 'event')->where('item_id', $event)->count());
    }

    public function test_delete_anything_need_two_factor_and_a_browser_session(): void
    {
        $this->signIn();
        $issued = $this->issuedOutgoing()['id'];

        $this->actingAs($this->twoFactorAdmin(withTwoFactor: false));
        $this->deleteJson("/api/records/$issued")->assertConflict();

        $token = $this->twoFactorAdmin()->createToken('script')->plainTextToken;
        auth()->forgetGuards();
        $this->withToken($token)->deleteJson("/api/records/$issued")->assertConflict();
    }
}
