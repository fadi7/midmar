<?php

namespace Tests\Feature;

use Tests\TestCase;

class CircularRecipientsTest extends TestCase
{
    public function test_a_sent_circular_tracks_the_original_organizations_until_each_replies(): void
    {
        $this->signIn();
        $first = $this->postJson('/api/organizations', ['name' => 'الاتحاد الأول', 'tag_ids' => [], 'is_arab_federation' => true])
            ->assertCreated()->json('id');
        $second = $this->organization('الاتحاد الثاني');
        $other = $this->organization('جهة أخرى');
        $this->patchJson("/api/organizations/$second", ['name' => 'الاتحاد الثاني', 'tag_ids' => [], 'is_arab_federation' => true])->assertOk();
        $this->patchJson("/api/organizations/$second", ['name' => 'الاتحاد الثاني', 'tag_ids' => []])->assertOk();
        $this->getJson('/api/organizations')->assertJsonFragment(['id' => $second, 'is_arab_federation' => true]);

        $today = now('Asia/Dubai')->toDateString();
        $id = $this->post('/api/records/circular', [
            'signer_id' => $this->signer(), 'pdf' => $this->pdf(), 'original_due_on' => $today,
        ], ['Accept' => 'application/json'])->assertCreated()->json('id');
        $this->submitAndIssue('circular', $id);
        $this->getJson("/api/records/$id")->assertJsonCount(0, 'circular_recipients');
        $this->patchJson("/api/records/$id/status", ['status' => 'sent'])->assertNoContent();

        $this->patchJson("/api/organizations/$other", ['name' => 'جهة أخرى', 'tag_ids' => [], 'is_arab_federation' => true])->assertOk();
        $this->patchJson("/api/organizations/$first", ['name' => 'اسم جديد', 'tag_ids' => [], 'is_arab_federation' => false])->assertOk();
        $this->patchJson("/api/records/$id/status", ['status' => 'sent'])->assertNoContent();

        $this->getJson("/api/records/$id")->assertJsonCount(2, 'circular_recipients')
            ->assertJsonFragment(['organization_id' => $first, 'organization_name' => 'الاتحاد الأول', 'replied' => false]);
        $this->getJson('/api/alerts')->assertJsonPath('items.0.pending_recipients', 2);
        $this->postJson("/api/records/$id/deadline/close")->assertJsonValidationErrors('note');

        $incoming = $this->incoming(['organization_id' => $first, 'received_on' => $today, 'reply_to_ids' => [$id]])['id'];
        $this->getJson("/api/records/$id")->assertJsonFragment(['linked_reply_id' => $incoming, 'linked_reply_method' => 'email']);
        $this->getJson('/api/alerts')->assertJsonPath('items.0.pending_recipients', 1);
        $this->getJson('/api/deadlines')->assertJsonPath('0.reply_completed_on', null);
        $this->patchJson("/api/records/$id/circular-recipients/$other", ['replied' => true])->assertNotFound();

        $this->patchJson("/api/records/$id/circular-recipients/$second", ['replied' => true])->assertNoContent();
        $this->getJson('/api/alerts')->assertJsonCount(0, 'items');
        $this->getJson('/api/deadlines')->assertJsonPath('0.reply_completed_on', $today);
        $this->getJson('/api/stats')->assertJsonPath('reply_within_deadline.on_time', 1);
        $this->assertDatabaseHas('record_events', ['record_id' => $id, 'event_type' => 'circular_recipient_reply_changed']);

        $this->deleteJson("/api/records/$id/reply-links/$incoming")->assertNoContent();
        $this->getJson('/api/alerts')->assertJsonPath('items.0.pending_recipients', 1);
        $this->patchJson("/api/records/$id/circular-recipients/$second", ['replied' => false])->assertNoContent();
        $this->getJson('/api/alerts')->assertJsonPath('items.0.pending_recipients', 2);
        $this->postJson("/api/records/$id/deadline/close", ['note' => 'تمت المتابعة مع الاتحادات'])->assertNoContent();
        $this->getJson('/api/alerts')->assertJsonCount(0, 'items');
        $this->getJson('/api/deadlines')->assertJsonPath('0.status', 'closed');
        $extension = ['new_due_on' => now('Asia/Dubai')->addDays(2)->toDateString()];
        $this->postJson("/api/records/$id/deadline-extensions", $extension + ['reason' => 'طلب تمديد'])->assertConflict();
        $this->patchJson("/api/records/$id/circular-recipients/$first", $extension + ['extension_reason' => 'طلب تمديد'])->assertConflict();
    }

    public function test_information_only_circulars_skip_reply_tracking_and_deadlines(): void
    {
        $this->signIn();
        $organization = $this->postJson('/api/organizations', [
            'name' => 'اتحاد عربي', 'tag_ids' => [], 'is_arab_federation' => true,
        ])->assertCreated()->json('id');
        $id = $this->createCircular(now('Asia/Dubai')->toDateString());
        $this->putJson("/api/records/circular/$id", ['signer_id' => $this->signer(), 'requires_reply' => false])->assertOk();
        $this->getJson("/api/records/$id")->assertJsonPath('record.requires_reply', false);
        $this->submitAndIssue('circular', $id);
        $this->patchJson("/api/records/$id/status", ['status' => 'sent'])->assertNoContent();
        $this->getJson("/api/records/$id")->assertJsonCount(0, 'circular_recipients');
        $this->patchJson("/api/records/$id/circular-recipients/$organization", ['replied' => true])->assertNotFound();
        $this->getJson('/api/alerts')->assertJsonCount(0, 'items');
        $this->getJson('/api/deadlines')->assertJsonCount(0);
    }

    public function test_recipient_details_exemption_and_extensions_update_follow_up(): void
    {
        $this->signIn();
        $first = $this->postJson('/api/organizations', ['name' => 'أ', 'tag_ids' => [], 'is_arab_federation' => true])
            ->assertCreated()->json('id');
        $second = $this->postJson('/api/organizations', ['name' => 'ب', 'tag_ids' => [], 'is_arab_federation' => true])
            ->assertCreated()->json('id');
        $today = now('Asia/Dubai')->toDateString();
        $late = now('Asia/Dubai')->addDays(10)->toDateString();
        $id = $this->createCircular($today);
        $this->submitAndIssue('circular', $id);
        $this->patchJson("/api/records/$id/status", ['status' => 'sent'])->assertNoContent();
        $firstUrl = "/api/records/$id/circular-recipients/$first";
        $secondUrl = "/api/records/$id/circular-recipients/$second";

        $this->patchJson($firstUrl, ['new_due_on' => $today, 'extension_reason' => 'سبب'])->assertJsonValidationErrors('new_due_on');
        $this->patchJson($firstUrl, ['new_due_on' => $late, 'extension_reason' => 'طلب الاتحاد'])->assertNoContent();
        $this->getJson('/api/alerts')->assertJsonPath('items.0.due_on', $today);
        $this->patchJson($secondUrl, ['exempt' => true])->assertJsonValidationErrors('exemption_reason');
        $this->patchJson($secondUrl, ['exempt' => true, 'exemption_reason' => 'لا مشاركة'])->assertNoContent();
        $this->getJson('/api/alerts')->assertJsonCount(0, 'items');
        $this->getJson('/api/alerts?days=15')->assertJsonPath('items.0.due_on', $late)
            ->assertJsonPath('items.0.pending_recipients', 1);
        config(['archive.deadline_alert_days' => 3]);
        $this->getJson('/api/deadlines')->assertJsonPath('0.due_on', $late)->assertJsonPath('0.today', $today)
            ->assertJsonPath('0.alert_days', 3)->assertJsonPath('0.days_left', 10)->assertJsonPath('0.status', 'later');
        $this->getJson("/api/records/$id")->assertJsonPath('circular_recipients.0.deadline_extensions.0.previous_due_on', $today)
            ->assertJsonPath('circular_recipients.0.deadline_extensions.0.new_due_on', $late)
            ->assertJsonPath('circular_recipients.1.exempt', true);

        $this->patchJson($firstUrl, [
            'replied' => true, 'manual_reply_on' => $today, 'reply_method' => 'البريد الإلكتروني',
            'reply_reference' => 'مرجع 32', 'reply_note' => 'تم تأكيد المشاركة',
        ])->assertNoContent();
        $this->getJson("/api/records/$id")->assertJsonPath('circular_recipients.0.manual_reply_on', $today)
            ->assertJsonPath('circular_recipients.0.reply_method', 'البريد الإلكتروني')
            ->assertJsonPath('circular_recipients.0.reply_reference', 'مرجع 32')
            ->assertJsonPath('circular_recipients.0.reply_note', 'تم تأكيد المشاركة');
        $this->getJson('/api/deadlines')->assertJsonPath('0.reply_completed_on', $today)->assertJsonPath('0.status', 'complete');
        $this->getJson('/api/stats')->assertOk()
            ->assertJsonPath('federation_responses.0.organization_id', $first)
            ->assertJsonPath('federation_responses.0.replied', 1)
            ->assertJsonPath('federation_responses.0.rate', 1)
            ->assertJsonPath('federation_responses.1.exempt', 1)
            ->assertJsonPath('federation_responses.1.rate', null);
        $this->assertDatabaseHas('record_events', ['record_id' => $id, 'event_type' => 'circular_recipient_deadline_extended']);
        $this->assertDatabaseHas('record_events', ['record_id' => $id, 'event_type' => 'circular_recipient_exemption_changed']);

        $this->patchJson($secondUrl, ['exempt' => false])->assertNoContent();
        $this->getJson('/api/alerts')->assertJsonPath('items.0.pending_recipients', 1);
        $this->getJson('/api/deadlines')->assertJsonPath('0.reply_completed_on', null);
        $this->patchJson($firstUrl, ['replied' => false])->assertNoContent();
        $this->getJson("/api/records/$id")->assertJsonPath('circular_recipients.0.reply_note', null);
    }

    public function test_an_individual_deadline_can_be_set_without_a_global_deadline(): void
    {
        $this->signIn();
        $organization = $this->postJson('/api/organizations', ['name' => 'الاتحاد', 'tag_ids' => [], 'is_arab_federation' => true])
            ->assertCreated()->json('id');
        $today = now('Asia/Dubai')->toDateString();
        $id = $this->createCircular();
        $this->submitAndIssue('circular', $id);
        $this->patchJson("/api/records/$id/status", ['status' => 'sent'])->assertNoContent();
        $this->getJson('/api/alerts')->assertJsonCount(0, 'items');
        $this->patchJson("/api/records/$id/circular-recipients/$organization", [
            'new_due_on' => $today, 'extension_reason' => 'مهلة خاصة',
        ])->assertNoContent();
        $this->getJson('/api/alerts')->assertJsonPath('items.0.due_on', $today);
        $this->getJson('/api/deadlines')->assertJsonPath('0.due_on', $today);
        $this->postJson("/api/records/$id/deadline/close", ['note' => 'تمت المتابعة'])->assertNoContent();
        $this->getJson('/api/alerts')->assertJsonCount(0, 'items');
    }

    private function createCircular(?string $dueOn = null): int
    {
        return $this->post('/api/records/circular', array_filter([
            'signer_id' => $this->signer(), 'pdf' => $this->pdf(), 'original_due_on' => $dueOn,
        ]), ['Accept' => 'application/json'])->assertCreated()->json('id');
    }
}
