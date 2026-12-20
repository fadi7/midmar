<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Admins see and end other users' browser sessions; a new password signs the account out everywhere. */
class UserSessionsTest extends TestCase
{
    private function storedSession(User $user, string $id, string $agent = 'Mozilla/5.0 (Windows NT 10.0) Chrome/130.0 Safari/537.36'): void
    {
        DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'ip_address' => '10.0.0.5',
            'user_agent' => $agent, 'payload' => '', 'last_activity' => now()->getTimestamp()]);
    }

    public function test_admins_list_and_end_sessions_without_seeing_raw_ids(): void
    {
        $this->signIn();
        $clerk = User::factory()->roles(['clerk'])->create();
        $this->storedSession($clerk, str_repeat('a', 40));
        $this->storedSession($clerk, str_repeat('b', 40), 'Mozilla/5.0 (iPhone) Safari/604.1');

        $response = $this->getJson("/api/users/{$clerk->id}/sessions")->assertOk()->assertJsonCount(2);
        $this->assertStringNotContainsString(str_repeat('a', 40), $response->getContent());
        $this->assertSame(['Chrome', 'Windows', '10.0.0.5', false], [$response->json('0.browser'), $response->json('0.platform'), $response->json('0.ip_address'), $response->json('0.current')]);

        $this->deleteJson("/api/users/{$clerk->id}/sessions/".$response->json('1.id'))->assertNoContent();
        $this->assertSame(1, DB::table('sessions')->where('user_id', $clerk->id)->count());
        $this->deleteJson("/api/users/{$clerk->id}/sessions/0000000000000000")->assertNotFound();

        $this->deleteJson("/api/users/{$clerk->id}/sessions")->assertNoContent();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $clerk->id)->count());
    }

    public function test_a_new_password_ends_the_users_sessions(): void
    {
        $this->signIn();
        $clerk = User::factory()->roles(['clerk'])->create();
        $this->storedSession($clerk, str_repeat('c', 40));

        $this->patchJson("/api/users/{$clerk->id}", ['name' => 'اسم جديد'])->assertOk();
        $this->assertSame(1, DB::table('sessions')->where('user_id', $clerk->id)->count());

        $this->patchJson("/api/users/{$clerk->id}", ['password' => 'new-password-1'])->assertOk();
        $this->assertSame(0, DB::table('sessions')->where('user_id', $clerk->id)->count());
    }

    public function test_only_admins_manage_sessions(): void
    {
        $clerk = User::factory()->roles(['clerk'])->create();
        $this->signIn(['approver']);

        $this->getJson("/api/users/{$clerk->id}/sessions")->assertForbidden();
        $this->deleteJson("/api/users/{$clerk->id}/sessions")->assertForbidden();
    }
}
