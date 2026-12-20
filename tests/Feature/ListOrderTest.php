<?php

namespace Tests\Feature;

use Tests\TestCase;

class ListOrderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn();
    }

    public function test_drafts_come_first_then_unhandled_then_by_number(): void
    {
        $sent = $this->issuedOutgoing()['id'];
        $this->patchJson("/api/records/$sent/status", ['status' => 'sent'])->assertNoContent();
        $issued = $this->issuedOutgoing()['id'];
        $later = $this->issuedOutgoing()['id'];
        $draft = $this->outgoingDraft();

        $ids = collect($this->getJson('/api/records?type=outgoing')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$draft, $later, $issued, $sent], $ids);

        $newest = collect($this->getJson('/api/records?type=outgoing&sort=newest')->json('data'))->pluck('id')->all();
        $this->assertSame([$draft, $later, $issued, $sent], $newest);
    }

    public function test_incoming_not_archived_comes_before_archived_then_by_number(): void
    {
        $first = $this->incoming()['id'];
        $second = $this->incoming()['id'];
        $third = $this->incoming()['id'];
        $this->patchJson("/api/records/$third/status", ['status' => 'archived'])->assertNoContent();

        $ids = collect($this->getJson('/api/records?type=incoming')->assertOk()->json('data'))->pluck('id')->all();
        $this->assertSame([$second, $first, $third], $ids);
    }
}
