<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\TestCase;

class AuthTest extends TestCase
{
    public function test_the_employee_can_sign_in_and_out(): void
    {
        User::factory()->create(['email' => 'staff@example.com', 'password' => 'secret-pass']);

        $this->postJson('/api/login', ['email' => 'staff@example.com', 'password' => 'secret-pass'])->assertNoContent();
        $this->assertAuthenticated();

        $this->postJson('/api/logout')->assertNoContent();
        $this->assertGuest();
    }

    public function test_wrong_credentials_are_rejected(): void
    {
        User::factory()->create(['email' => 'staff@example.com', 'password' => 'secret-pass']);

        $this->postJson('/api/login', ['email' => 'staff@example.com', 'password' => 'wrong'])
            ->assertStatus(422)->assertJson(['message' => 'بيانات الدخول غير صحيحة.']);
        $this->assertGuest();
    }

    public function test_the_api_requires_authentication(): void
    {
        $this->getJson('/api/records')->assertUnauthorized();
        $this->postJson('/api/records/incoming', [])->assertUnauthorized();
        $this->getJson('/api/organizations')->assertUnauthorized();
    }

    public function test_the_app_shell_renders_for_its_screens(): void
    {
        foreach (['/', '/organizations', '/signers', '/deadlines', '/records/incoming', '/records/outgoing/new', '/records/12'] as $path) {
            $this->get($path)->assertOk()->assertSee('id="archive"', false);
        }
    }
}
