<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class AdminPagesTest extends TestCase
{
    public function test_token_accounts_list_what_the_user_may_manage(): void
    {
        $agent = User::factory()->roles(['clerk'])->create(['is_agent' => true, 'name' => 'وكيل الأرشفة']);
        $agent->createToken('يومي');
        $agent->createToken('منتهٍ', ['records:read'], now()->subDay());
        User::factory()->roles(['admin'])->create(['is_agent' => true, 'name' => 'وكيل مدير']);
        User::factory()->roles(['clerk'])->create(['name' => 'موظف']);

        $this->signIn(['admin'], ['name' => 'المدير']);
        $all = collect($this->getJson('/api/token-accounts')->assertOk()->json());
        $this->assertCount(4, $all);
        $this->assertSame(1, $all->firstWhere('id', $agent->id)['active_tokens']);

        $this->signIn(['approver']);
        $this->assertSame([$agent->id], collect($this->getJson('/api/token-accounts')->assertOk()->json())->pluck('id')->all(),
            'Approvers see non-admin agent accounts only.');

        $this->signIn(['clerk']);
        $this->getJson('/api/token-accounts')->assertForbidden();
    }

    public function test_me_reports_the_renumber_ability(): void
    {
        $this->signIn(['admin']);
        $this->assertTrue($this->getJson('/api/me')->json('abilities.renumber'));

        $this->signIn(['approver']);
        $this->assertFalse($this->getJson('/api/me')->json('abilities.renumber'));
    }

    public function test_the_list_filters_drafts_awaiting_approval(): void
    {
        $this->signIn();
        $draft = $this->outgoingDraft();
        $submitted = $this->outgoingDraft(['subject' => 'بانتظار الاعتماد']);
        $this->post("/api/records/outgoing/$submitted/original-pdf", ['pdf' => $this->pdf()], ['Accept' => 'application/json'])->assertCreated();
        $this->postJson("/api/records/outgoing/$submitted/submit")->assertOk();

        $this->assertSame([$submitted], collect($this->getJson('/api/records?type=outgoing&status=submitted')->json('data'))->pluck('id')->all());
        $this->assertSame([$draft], collect($this->getJson('/api/records?type=outgoing&status=draft')->json('data'))->pluck('id')->all());
    }

    public function test_the_admin_pages_load_in_the_browser_shell(): void
    {
        $this->signIn();
        foreach (['users', 'tokens', 'alerts', 'stats'] as $section) {
            $this->get('/'.$section)->assertOk();
        }
    }
}
