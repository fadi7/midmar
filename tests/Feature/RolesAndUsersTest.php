<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** Several employees, their roles and what each role may do. */
class RolesAndUsersTest extends TestCase
{
    private function draftWithPdf(): int
    {
        $id = $this->outgoingDraft();
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();

        return $id;
    }

    public function test_a_viewer_can_read_but_not_write(): void
    {
        $this->signIn(['admin']);
        $incoming = $this->incoming()['id'];
        $draft = $this->outgoingDraft();
        $organization = $this->organization('الاتحاد التونسي للدراجات');
        $this->signIn(['viewer']);

        $this->getJson('/api/records')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/records/$incoming")->assertOk();
        $this->getJson('/api/organizations')->assertOk();
        $this->getJson('/api/stats')->assertOk();
        $this->getJson('/api/alerts')->assertOk();

        $denied = 'ليست لديك صلاحية لتعديل البيانات. حسابك للاطلاع فقط.';
        $this->postJson('/api/records/incoming', ['subject' => 'x', 'received_on' => '2026-02-10', 'received_via' => 'email'])
            ->assertForbidden()->assertJson(['message' => $denied]);
        $this->postJson('/api/organizations', ['name' => 'x', 'tag_ids' => []])->assertForbidden();
        $this->patchJson("/api/organizations/$organization", ['name' => 'x', 'tag_ids' => []])->assertForbidden();
        $this->postJson("/api/records/$incoming/notes", ['body' => 'x'])->assertForbidden();
        $this->patchJson("/api/records/$incoming/status", ['status' => 'archived'])->assertForbidden();
        $this->putJson("/api/records/outgoing/$draft", [])->assertForbidden();
        $this->postJson("/api/records/outgoing/$draft/submit")->assertForbidden();
        $this->postJson("/api/records/outgoing/$draft/issue")->assertForbidden();
        $this->postJson('/api/record-tags', ['name' => 'x'])->assertForbidden();
        $this->deleteJson("/api/records/$draft")->assertForbidden();
        $this->getJson('/api/users')->assertForbidden();
        $this->assertSame(2, DB::table('correspondence_records')->count());
    }

    public function test_a_clerk_enters_data_but_cannot_approve_or_manage(): void
    {
        $this->signIn(['clerk']);
        $id = $this->draftWithPdf();
        $this->incoming();

        $this->postJson("/api/records/outgoing/$id/submit")->assertOk()->assertJsonPath('approval_status', 'submitted');
        $this->postJson("/api/records/outgoing/$id/issue")->assertForbidden()
            ->assertJson(['message' => 'الاعتماد والإصدار من صلاحية المعتمد فقط.']);
        $this->postJson("/api/records/outgoing/$id/return", ['note' => 'x'])->assertForbidden();
        $this->postJson('/api/signers', ['name' => 'x', 'title' => 'y'])->assertForbidden();
        $this->getJson('/api/users')->assertForbidden()->assertJson(['message' => 'إدارة المستخدمين من صلاحية مدير النظام فقط.']);
        $this->postJson('/api/organizations', ['name' => 'الاتحاد الليبي للدراجات', 'tag_ids' => []])->assertCreated();
    }

    public function test_an_approver_issues_but_cannot_manage_users(): void
    {
        $this->signIn(['approver']);
        $id = $this->draftWithPdf();

        $this->submitAndIssue('outgoing', $id);
        $this->postJson('/api/signers', ['name' => 'ليلى حسن', 'title' => 'رئيسة اللجنة'])->assertCreated();
        $this->getJson('/api/users')->assertForbidden();
    }

    public function test_combined_roles_add_up(): void
    {
        $user = $this->signIn(['clerk', 'approver']);
        $id = $this->draftWithPdf();
        $this->submitAndIssue('outgoing', $id);

        $this->assertSame(['approver', 'clerk'], $user->roles());
        $this->assertSame('approved', DB::table('correspondence_records')->where('id', $id)->value('approval_status'));
        $this->getJson('/api/me')->assertOk()->assertJsonPath('roles', ['approver', 'clerk'])
            ->assertJsonPath('abilities.write', true)->assertJsonPath('abilities.approve', true)
            ->assertJsonPath('abilities.manage_users', false)->assertJsonPath('auth', 'session');
    }

    public function test_inactive_users_cannot_sign_in_and_lose_their_session(): void
    {
        User::factory()->roles(['clerk'])->create(['email' => 'off@example.com', 'password' => 'secret-pass', 'active' => false]);

        $this->postJson('/api/login', ['email' => 'off@example.com', 'password' => 'secret-pass'])
            ->assertForbidden()->assertJson(['message' => 'هذا الحساب موقوف. يُرجى التواصل مع مدير النظام.']);
        $this->assertGuest();

        $user = $this->signIn(['admin']);
        $user->forceFill(['active' => false])->save();
        $this->getJson('/api/records')->assertUnauthorized();
    }

    public function test_admins_manage_accounts_and_roles(): void
    {
        $admin = $this->signIn(['admin']);

        $created = $this->postJson('/api/users', [
            'name' => 'مريم علي', 'email' => 'mariam@example.com', 'password' => 'long-enough', 'roles' => ['clerk', 'approver'],
        ])->assertCreated()->assertJsonPath('roles', ['approver', 'clerk'])->assertJsonPath('active', true)->json();
        $this->postJson('/api/users', ['name' => 'x', 'email' => 'mariam@example.com', 'password' => 'short', 'roles' => []])
            ->assertJsonValidationErrors(['email', 'password', 'roles']);
        $this->postJson('/api/users', ['name' => 'x', 'email' => 'y@example.com', 'password' => 'long-enough', 'roles' => ['boss']])
            ->assertJsonValidationErrors('roles.0');

        $this->patchJson("/api/users/{$created['id']}", ['roles' => ['viewer'], 'active' => false, 'name' => 'مريم'])
            ->assertOk()->assertJsonPath('roles', ['viewer'])->assertJsonPath('active', false)->assertJsonPath('name', 'مريم');
        $this->patchJson("/api/users/{$created['id']}", ['password' => 'new-password-1'])->assertOk();
        $this->postJson('/api/login', ['email' => 'mariam@example.com', 'password' => 'new-password-1'])->assertForbidden();

        $this->patchJson("/api/users/{$admin->id}", ['roles' => ['clerk']])->assertJsonValidationErrors('roles');
        $this->patchJson("/api/users/{$admin->id}", ['active' => false])->assertJsonValidationErrors('active');
        $this->getJson('/api/users')->assertOk()->assertJsonCount(2);
        $this->assertSame(['admin'], $admin->fresh()->roles());
    }

    public function test_the_console_creates_the_first_admin_then_employees_with_roles(): void
    {
        $this->artisan('archive:create-employee')
            ->expectsQuestion('Name', 'المدير')->expectsQuestion('Email', 'admin@example.com')->expectsQuestion('Password', 'password-1')
            ->assertExitCode(0);
        $this->assertSame(['admin'], User::query()->where('email', 'admin@example.com')->first()->roles());

        $this->artisan('archive:create-employee')->assertExitCode(1);
        $this->artisan('archive:create-employee', ['--role' => ['clerk', 'approver']])
            ->expectsQuestion('Name', 'موظف')->expectsQuestion('Email', 'clerk@example.com')->expectsQuestion('Password', 'password-2')
            ->assertExitCode(0);
        $this->assertSame(['approver', 'clerk'], User::query()->where('email', 'clerk@example.com')->first()->roles());
        $this->assertSame(2, User::query()->count());
    }

    public function test_the_console_requires_eight_character_passwords(): void
    {
        $this->expectException(ValidationException::class);

        $this->artisan('archive:create-employee')
            ->expectsQuestion('Name', 'المدير')->expectsQuestion('Email', 'admin@example.com')->expectsQuestion('Password', 'short')
            ->run();
    }
}
