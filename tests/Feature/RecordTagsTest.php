<?php

namespace Tests\Feature;

use Tests\TestCase;

/** Record tags (وسوم المعاملات), separate from organization tags. */
class RecordTagsTest extends TestCase
{
    public function test_records_are_tagged_listed_and_filtered_by_tag(): void
    {
        $this->signIn(['clerk']);
        $urgent = $this->postJson('/api/record-tags', ['name' => 'عاجل'])->assertCreated()->assertJsonPath('name', 'عاجل')->json('id');
        $finance = $this->postJson('/api/record-tags', ['name' => 'مالي'])->assertCreated()->json('id');
        $this->postJson('/api/record-tags', ['name' => 'عاجل'])->assertJsonValidationErrors('name');
        $this->postJson('/api/organization-tags', ['name' => 'عاجل'])->assertCreated();
        $tagged = $this->incoming()['id'];
        $other = $this->outgoingDraft();

        $this->putJson("/api/records/$tagged/tags", ['tag_ids' => [$urgent, $finance]])->assertOk()
            ->assertJsonPath('tags', [['id' => $urgent, 'name' => 'عاجل'], ['id' => $finance, 'name' => 'مالي']]);
        $this->putJson("/api/records/$other/tags", ['tag_ids' => [$finance]])->assertOk();
        $this->putJson("/api/records/$tagged/tags", ['tag_ids' => [999999]])->assertJsonValidationErrors('tag_ids.0');
        $this->putJson('/api/records/999999/tags', ['tag_ids' => []])->assertNotFound();

        $this->getJson('/api/record-tags')->assertOk()->assertJsonCount(2);
        $this->getJson("/api/records/$tagged")->assertJsonPath('tags.0.name', 'عاجل')->assertJsonCount(2, 'tags');
        $this->getJson('/api/records')->assertJsonPath('data.1.tags.1.name', 'مالي')->assertJsonPath('data.0.tags.0.id', $finance);
        $this->getJson("/api/records?record_tag_id=$urgent")->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tagged);
        $this->getJson("/api/records?record_tag_id=$finance")->assertJsonCount(2, 'data');

        $this->putJson("/api/records/$tagged/tags", ['tag_ids' => [$finance]])->assertOk();
        $this->putJson("/api/records/$tagged/tags", ['tag_ids' => [$finance]])->assertOk();
        $this->assertDatabaseCount('record_events', 5);
        $this->getJson("/api/records/$tagged")->assertJsonPath('events.0.event_type', 'tags_changed')
            ->assertJsonPath('events.0.new_values.tag_ids', [$finance])
            ->assertJsonPath('events.0.old_values.tag_ids', [$urgent, $finance]);
    }

    public function test_viewers_cannot_tag(): void
    {
        $this->signIn();
        $id = $this->incoming()['id'];
        $tag = $this->postJson('/api/record-tags', ['name' => 'عاجل'])->json('id');
        $this->signIn(['viewer']);

        $this->getJson('/api/record-tags')->assertOk();
        $this->putJson("/api/records/$id/tags", ['tag_ids' => [$tag]])->assertForbidden();
        $this->postJson('/api/record-tags', ['name' => 'جديد'])->assertForbidden();
    }
}
