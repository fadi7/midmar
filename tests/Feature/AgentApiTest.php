<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateCsrfToken;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

/** AI agents working through the API with Sanctum personal access tokens. */
class AgentApiTest extends TestCase
{
    public function test_an_admin_creates_an_agent_and_issues_it_a_token_once(): void
    {
        $this->signIn();

        $agent = $this->postJson('/api/users', ['name' => 'مساعد الأرشفة', 'email' => 'agent@example.com', 'is_agent' => true, 'roles' => ['clerk', 'approver']])
            ->assertCreated()->assertJsonPath('is_agent', true)->json('id');
        $this->postJson('/api/users', ['name' => 'x', 'email' => 'x@example.com', 'is_agent' => true, 'password' => 'long-enough', 'roles' => ['clerk']])
            ->assertJsonValidationErrors('password');

        $created = $this->postJson("/api/users/$agent/tokens", ['name' => 'Claude'])->assertCreated()
            ->assertJsonPath('abilities', ['records:read', 'records:write'])->json();
        $this->assertMatchesRegularExpression('/^\d+\|\w{40,}$/', $created['token']);
        $this->postJson("/api/users/$agent/tokens", ['name' => 'x', 'abilities' => ['records:delete']])->assertJsonValidationErrors('abilities.0');
        $this->postJson("/api/users/$agent/tokens", ['name' => 'x', 'expires_at' => '2020-01-01'])->assertJsonValidationErrors('expires_at');

        $this->getJson("/api/users/$agent/tokens")->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Claude')->assertJsonMissingPath('0.token');

        $this->postJson('/api/login', ['email' => 'agent@example.com', 'password' => ''])->assertJsonValidationErrors('password');
        $this->withToken($created['token'])->getJson('/api/me')->assertOk()
            ->assertJsonPath('is_agent', true)->assertJsonPath('auth', 'token')
            ->assertJsonPath('token.abilities', ['records:read', 'records:write'])
            ->assertJsonPath('abilities.approve', false)->assertJsonPath('abilities.manage_users', false)
            ->assertJsonPath('agent_delete_window_minutes', 10);
    }

    public function test_a_token_lists_and_registers_incoming_and_the_history_shows_the_agent(): void
    {
        $this->withToken($this->agentToken());

        $id = $this->postJson('/api/records/incoming', ['subject' => 'كتاب عبر الوكيل', 'received_on' => '2026-02-10', 'received_via' => 'email'])
            ->assertCreated()->json('id');
        $this->getJson('/api/records')->assertOk()->assertJsonPath('data.0.id', $id);
        $this->getJson("/api/records/$id")->assertJsonPath('events.0.via_agent', true)
            ->assertJsonPath('events.0.channel_label', 'عبر وكيل ذكي')
            ->assertJsonPath('events.0.access_token_name', 'مساعد الأرشفة');
        $this->assertNotNull(PersonalAccessToken::query()->first()->last_used_at);
    }

    public function test_an_agent_token_can_draft_submit_approve_and_issue(): void
    {
        $this->withToken($this->agentToken());
        $id = $this->outgoingDraft();
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();

        $this->assertSame(1, $this->submitAndIssue('outgoing', $id)['registration_number']);
        $this->assertTrue((bool) DB::table('record_events')->where('record_id', $id)->where('event_type', 'document_issued')->value('via_agent'));
    }

    public function test_narrower_tokens_and_roles_are_refused(): void
    {
        $readOnly = $this->agentToken(abilities: ['records:read']);
        $this->withToken($readOnly)->getJson('/api/records')->assertOk();
        $this->withToken($readOnly)->postJson('/api/records/incoming', ['subject' => 'x', 'received_on' => '2026-02-10', 'received_via' => 'email'])
            ->assertForbidden();

        $noApproval = $this->agentToken(abilities: ['records:read', 'records:write']);
        $this->withToken($noApproval);
        $id = $this->outgoingDraft();
        $this->post("/api/records/outgoing/$id/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson("/api/records/outgoing/$id/submit")->assertOk();
        $this->postJson("/api/records/outgoing/$id/issue")->assertForbidden();

        $writeOnly = $this->agentToken(abilities: ['records:write']);
        $this->withToken($writeOnly)->getJson('/api/records')->assertForbidden();

        // The role still applies: a viewer agent cannot write even with a full token.
        $viewer = $this->agentToken(['viewer']);
        $this->withToken($viewer)->postJson('/api/records/incoming', [])->assertForbidden();
        // Agents cannot mint tokens with their own token.
        $agent = User::query()->where('is_agent', true)->first();
        $this->withToken($this->agentToken(['admin']))->postJson("/api/users/{$agent->id}/tokens", ['name' => 'x'])->assertForbidden();
    }

    public function test_revoked_expired_and_unknown_tokens_get_401(): void
    {
        $admin = User::factory()->roles(['admin'])->create();
        $agent = User::factory()->roles(['clerk'])->create(['is_agent' => true]);
        $token = $this->agentToken(agent: $agent);
        $tokenId = (int) explode('|', $token)[0];

        $this->withToken($token)->getJson('/api/records')->assertOk();

        $this->actingAs($admin)->deleteJson("/api/users/{$agent->id}/tokens/$tokenId")->assertNoContent();
        $this->withToken($token)->getJson('/api/records')->assertUnauthorized();

        $expiring = $agent->createToken('مؤقت', ['records:read'], now()->addHour());
        $this->withToken($expiring->plainTextToken)->getJson('/api/records')->assertOk();
        $this->travel(2)->hours();
        $this->withToken($expiring->plainTextToken)->getJson('/api/records')->assertUnauthorized();

        $this->withToken('1|not-a-real-token')->getJson('/api/records')->assertUnauthorized();
    }

    public function test_logout_with_a_token_revokes_it(): void
    {
        $token = $this->agentToken();

        $this->withToken($token)->postJson('/api/logout')->assertNoContent();
        $this->assertSame(0, PersonalAccessToken::query()->count());
    }

    public function test_tokens_are_rate_limited_per_token(): void
    {
        config(['archive.token_rate_limit' => 2]);
        $token = $this->agentToken();

        $this->withToken($token)->getJson('/api/me')->assertOk();
        $this->withToken($token)->getJson('/api/me')->assertOk();
        $this->withToken($token)->getJson('/api/me')->assertTooManyRequests();
        $this->withToken($this->agentToken())->getJson('/api/me')->assertOk();
    }

    public function test_approvers_manage_tokens_of_agents_only(): void
    {
        $admin = User::factory()->roles(['admin'])->create();
        $agent = User::factory()->roles(['clerk'])->create(['is_agent' => true]);
        $this->signIn(['approver']);

        $this->postJson("/api/users/{$agent->id}/tokens", ['name' => 'Claude', 'abilities' => ['records:read']])->assertCreated();
        $this->postJson("/api/users/{$agent->id}/tokens", ['name' => 'Claude', 'abilities' => ['users:manage']])->assertJsonValidationErrors('abilities.0');
        $this->postJson("/api/users/{$admin->id}/tokens", ['name' => 'x'])->assertForbidden();

        $this->signIn(['clerk']);
        $this->getJson("/api/users/{$agent->id}/tokens")->assertForbidden();
    }

    public function test_bearer_requests_skip_csrf_but_browser_requests_do_not(): void
    {
        $middleware = app(ValidateCsrfToken::class);
        $exempt = fn (Request $request) => (fn () => $this->inExceptArray($request))->call($middleware);

        $bearer = Request::create('/api/records/incoming', 'POST');
        $bearer->headers->set('Authorization', 'Bearer 1|abc');
        $this->assertTrue($exempt($bearer));
        $this->assertFalse($exempt(Request::create('/api/records/incoming', 'POST')));
    }
}
