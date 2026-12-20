<?php

namespace Tests\Feature;

use App\Support\RecordSearch;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Tests\TestCase;

/**
 * InnoDB applies FULLTEXT index changes at commit, so these tests commit their rows instead of
 * running inside the usual rolled-back transaction; the next test re-migrates the database.
 */
class FullTextSearchTest extends TestCase
{
    public function beginDatabaseTransaction(): void
    {
        // Rows must be committed to reach the full-text index.
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_text_queries_use_the_fulltext_index_on_subject_and_body(): void
    {
        $this->signIn();
        $hosting = $this->incoming(['subject' => 'طلب استضافة بطولة الصحراء', 'body' => 'يرغب الاتحاد في تنظيم سباق الطرق الدولي'])['id'];
        $this->incoming(['subject' => 'دعوة لحضور الاجتماع السنوي', 'body' => 'جدول الأعمال مرفق'])['id'];
        $short = $this->incoming(['subject' => 'كأس تو للدراجات'])['id'];

        $this->getJson('/api/records?q=الصحراء')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $hosting);
        $this->getJson('/api/records?q=سباق الطرق')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $hosting);
        // Prefix match: "استضاف" finds "استضافة".
        $this->getJson('/api/records?q=استضاف')->assertJsonCount(1, 'data');
        $this->getJson('/api/records?q=الأعمال')->assertJsonCount(1, 'data');
        $this->getJson('/api/records?q=كلمةغيرموجودة')->assertJsonCount(0, 'data');
        // Words shorter than innodb_ft_min_token_size fall back to LIKE on the subject.
        $this->getJson('/api/records?q=تو')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $short);
    }

    public function test_words_inside_html_bodies_are_found_but_not_the_markup(): void
    {
        $this->signIn();
        $html = $this->incoming(['subject' => 'كتاب منسق', 'body' => '<p>تنظيم <strong>ماراثون</strong> الدراجات</p><ul><li>الجائزة الكبرى</li></ul>'])['id'];
        $legacy = $this->incoming(['subject' => 'كتاب قديم', 'body' => 'نص عادي عن ماراثون الشتاء'])['id'];

        $this->getJson('/api/records?q=ماراثون')->assertJsonCount(2, 'data');
        $this->getJson('/api/records?q=الجائزة')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $html);
        $this->getJson('/api/records?q=الشتاء')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $legacy);
        $this->getJson('/api/records?q=strong')->assertJsonCount(0, 'data');
    }

    public function test_only_plain_words_of_the_minimum_length_go_to_the_fulltext_index(): void
    {
        $this->assertSame('+بطولة* +الصحراء*', RecordSearch::booleanQuery('بطولة  الصحراء'));
        $this->assertNull(RecordSearch::booleanQuery('تو'));
        $this->assertNull(RecordSearch::booleanQuery('JO-55'));
        $this->assertNull(RecordSearch::booleanQuery('50%'));
        $this->assertNull(RecordSearch::booleanQuery('+بطولة'));
        $this->assertNull(RecordSearch::booleanQuery('the cycling'));
    }
}
