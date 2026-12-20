<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The record_reply_links migration turns old manual replies into links and notes.
 * Creating the old table is DDL (an implicit commit in MySQL), so this test does not run in a
 * rolled-back transaction; the next test re-migrates the database.
 */
class ReplyMigrationTest extends TestCase
{
    public function beginDatabaseTransaction(): void
    {
        // DDL below commits implicitly.
    }

    protected function tearDown(): void
    {
        RefreshDatabaseState::$migrated = false;
        parent::tearDown();
    }

    public function test_old_replies_become_links_or_notes_and_the_table_is_dropped(): void
    {
        $this->signIn();
        $letter = $this->issuedOutgoing()['id'];
        $incoming = $this->incoming()['id'];
        $circular = $this->post('/api/records/circular', ['signer_id' => $this->signer(), 'pdf' => $this->pdf()], ['Accept' => 'application/json'])->json('id');
        $this->submitAndIssue('circular', $circular);
        $user = auth()->id();

        // The old table, as created by the earlier migrations (constraints left out).
        DB::statement(<<<'SQL'
CREATE TABLE replies (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    record_id BIGINT UNSIGNED NOT NULL,
    record_type VARCHAR(12) CHARACTER SET ascii NOT NULL,
    respondent_name VARCHAR(255),
    respondent_organization_id BIGINT UNSIGNED,
    replied_on DATE NOT NULL,
    channel ENUM('email','outgoing','other') NOT NULL,
    summary TEXT NOT NULL,
    email_reference VARCHAR(255),
    outgoing_record_id BIGINT UNSIGNED,
    outgoing_type VARCHAR(12) CHARACTER SET ascii NOT NULL DEFAULT 'outgoing',
    attachment_id BIGINT UNSIGNED,
    created_by BIGINT UNSIGNED,
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6)
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);
        $row = ['respondent_name' => null, 'respondent_organization_id' => null, 'email_reference' => null, 'outgoing_record_id' => null, 'created_by' => $user];
        DB::table('replies')->insert([
            ['record_id' => $incoming, 'record_type' => 'incoming', 'replied_on' => '2026-03-20', 'channel' => 'outgoing', 'summary' => 'رد رسمي', 'outgoing_record_id' => $letter] + $row,
            ['record_id' => $incoming, 'record_type' => 'incoming', 'replied_on' => '2026-02-12', 'channel' => 'email', 'summary' => 'تمت الموافقة', 'email_reference' => 'RE: hosting'] + $row,
            ['record_id' => $circular, 'record_type' => 'circular', 'replied_on' => '2026-03-21', 'channel' => 'other', 'summary' => 'تم الاطلاع', 'respondent_name' => 'الاتحاد الأردني'] + $row,
        ]);

        $migration = require database_path('migrations/2026_12_04_040000_create_record_reply_links_table.php');
        $migration->convertReplies();

        $this->assertFalse(Schema::hasTable('replies'));
        $this->assertSame([[$letter, $incoming]], DB::table('record_reply_links')->get()
            ->map(fn ($link) => [(int) $link->reply_record_id, (int) $link->target_record_id])->all());
        $email = DB::table('notes')->where('record_id', $incoming)->value('body');
        $this->assertSame('رد مسجل سابقًا: بريد إلكتروني · 2026-02-12 · RE: hosting — تمت الموافقة', $email);
        $this->assertStringContainsString('الاتحاد الأردني', DB::table('notes')->where('record_id', $circular)->value('body'));
        $this->assertSame(2, DB::table('record_events')->where('event_type', 'note_added')->count());
        $this->getJson("/api/records/$incoming")->assertJsonPath('in_reply_to', [])->assertJsonPath('replies_received.0.id', $letter);
    }
}
