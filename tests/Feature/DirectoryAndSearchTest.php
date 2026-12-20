<?php

namespace Tests\Feature;

use Database\Seeders\ExampleDirectorySeeder;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DirectoryAndSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->signIn();
    }

    public function test_organizations_are_saved_with_their_tags(): void
    {
        $member = $this->postJson('/api/organization-tags', ['name' => 'اتحاد عضو'])->assertCreated()->json('id');
        $partner = $this->postJson('/api/organization-tags', ['name' => 'شريك'])->json('id');
        $this->postJson('/api/organization-tags', ['name' => 'شريك'])->assertJsonValidationErrors('name');

        $id = $this->postJson('/api/organizations', ['name' => 'الاتحاد القطري للدراجات', 'tag_ids' => [$member]])->assertCreated()->json('id');
        $this->patchJson("/api/organizations/$id", ['name' => 'الاتحاد القطري للدراجات', 'tag_ids' => [$partner]])->assertOk();

        $this->getJson('/api/organizations')->assertOk()->assertExactJson([[
            'id' => $id, 'name' => 'الاتحاد القطري للدراجات', 'is_arab_federation' => false, 'logo_url' => null, 'tags' => [['id' => $partner, 'name' => 'شريك']],
        ]]);
        $this->patchJson('/api/organizations/999999', ['name' => 'x', 'tag_ids' => []])->assertNotFound();
    }

    public function test_the_directory_seeder_adds_example_organizations_once(): void
    {
        $this->seed(ExampleDirectorySeeder::class);
        $this->seed(ExampleDirectorySeeder::class);

        $this->assertSame(4, DB::table('organizations')->count());
        $this->assertSame(4, DB::table('organization_tag_assignments')->count());
        // Example organizations ship without logos; deployments upload their own.
        $this->assertSame(0, DB::table('organizations')->whereNotNull('logo_path')->count());
    }

    public function test_records_are_listed_newest_first_and_filtered(): void
    {
        $jordan = $this->organization('الاتحاد الأردني للدراجات');
        $this->incoming(['subject' => 'طلب رعاية', 'organization_id' => $jordan, 'source_document_number' => 'JO-55']);
        $this->incoming(['subject' => 'دعوة اجتماع']);
        $issued = $this->issuedOutgoing(['subject' => 'رد على 50% من الطلبات']);

        $this->getJson('/api/records?sort=newest')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.id', $issued['id']);
        $this->getJson('/api/records?type=incoming')->assertJsonCount(2, 'data');
        $this->getJson('/api/records?issued=1')->assertJsonCount(1, 'data');
        $this->getJson('/api/records?q=الأردني')->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject', 'طلب رعاية');
        $this->getJson('/api/records?q=JO-55')->assertJsonCount(1, 'data');
        $this->getJson('/api/records?q=50%')->assertJsonCount(1, 'data');
        $this->getJson('/api/records?q=%')->assertJsonCount(1, 'data');
        $this->getJson('/api/records?type=memo')->assertJsonValidationErrors('type');
    }

    public function test_records_can_be_filtered_by_organization_tag(): void
    {
        $tag = $this->postJson('/api/organization-tags', ['name' => 'اتحاد عضو'])->json('id');
        $member = $this->postJson('/api/organizations', ['name' => 'الاتحاد الليبي للدراجات', 'tag_ids' => [$tag]])->json('id');
        $this->incoming(['organization_id' => $member]);
        $this->incoming();

        $this->getJson("/api/records?tag_id=$tag")->assertJsonCount(1, 'data');
    }

    public function test_the_list_is_paginated_by_fifteen(): void
    {
        foreach (range(1, 16) as $n) {
            $this->incoming(['subject' => "كتاب $n"]);
        }

        $this->getJson('/api/records')->assertJsonCount(15, 'data')->assertJsonPath('last_page', 2);
        $this->getJson('/api/records?page=2')->assertJsonCount(1, 'data')->assertJsonPath('data.0.subject', 'كتاب 1');
    }
}
