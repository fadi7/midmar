<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Record tags (separate from organization tags) and AI agent accounts that work through API tokens. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
CREATE TABLE record_tags (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL UNIQUE,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);
        DB::statement(<<<'SQL'
CREATE TABLE record_tag (
    record_id BIGINT UNSIGNED NOT NULL,
    tag_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (record_id, tag_id),
    INDEX (tag_id, record_id),
    FOREIGN KEY (record_id) REFERENCES correspondence_records(id) ON DELETE CASCADE,
    FOREIGN KEY (tag_id) REFERENCES record_tags(id) ON DELETE CASCADE
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        // Agents sign in with personal access tokens only; their password is random and never shown.
        DB::statement('ALTER TABLE users ADD is_agent BOOLEAN NOT NULL DEFAULT FALSE');

        // Snapshot of how the action was taken, shown in the timeline ("عبر وكيل ذكي").
        DB::statement(<<<'SQL'
ALTER TABLE record_events
    ADD via_agent BOOLEAN NOT NULL DEFAULT FALSE,
    ADD access_token_name VARCHAR(255) NULL
SQL);

        // Items remember who added them, so an agent may only delete its own recent entries.
        foreach (['attachments', 'notes', 'replies'] as $table) {
            DB::statement(<<<SQL
ALTER TABLE $table
    ADD created_by BIGINT UNSIGNED NULL,
    ADD CONSTRAINT {$table}_created_by_foreign FOREIGN KEY (created_by) REFERENCES users(id)
SQL);
        }

        // Deletions are permanent; this is the only trace left of what was removed, by whom and when.
        DB::statement(<<<'SQL'
CREATE TABLE deletion_log (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    item_type ENUM('record','attachment','note','reply') NOT NULL,
    item_id BIGINT UNSIGNED NOT NULL,
    record_type VARCHAR(12) CHARACTER SET ascii NOT NULL,
    record_id BIGINT UNSIGNED NOT NULL,
    label VARCHAR(512) NOT NULL,
    number VARCHAR(40) NULL,
    actor_id BIGINT UNSIGNED NOT NULL,
    via_agent BOOLEAN NOT NULL DEFAULT FALSE,
    access_token_name VARCHAR(255) NULL,
    deleted_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    INDEX (record_id),
    INDEX (deleted_at),
    FOREIGN KEY (actor_id) REFERENCES users(id)
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS deletion_log');
        foreach (['attachments', 'notes', 'replies'] as $table) {
            DB::statement("ALTER TABLE $table DROP FOREIGN KEY {$table}_created_by_foreign");
            DB::statement("ALTER TABLE $table DROP COLUMN created_by");
        }
        DB::statement('ALTER TABLE record_events DROP COLUMN via_agent, DROP COLUMN access_token_name');
        DB::statement('ALTER TABLE users DROP COLUMN is_agent');
        DB::statement('DROP TABLE IF EXISTS record_tag');
        DB::statement('DROP TABLE IF EXISTS record_tags');
    }
};
