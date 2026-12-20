<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Several employees with roles, the approval workflow for outgoing letters and circulars,
 * a dedicated incoming numbering sequence, uploaded organization logos and deadline closure.
 */
return new class extends Migration
{
    /** Columns that reference users(id): table => column. */
    private const USER_REFERENCES = [
        'correspondence_records' => 'created_by',
        'deadline_extensions' => 'created_by',
        'record_events' => 'actor_id',
    ];

    public function up(): void
    {
        $this->dropUserForeignKeys();
        foreach ($this->checkConstraints('users') as $check) {
            DB::statement("ALTER TABLE users DROP CHECK `$check`");
        }
        DB::statement('ALTER TABLE users MODIFY id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT');
        DB::statement('ALTER TABLE users ADD active BOOLEAN NOT NULL DEFAULT TRUE');
        foreach (self::USER_REFERENCES as $table => $column) {
            DB::statement("ALTER TABLE $table MODIFY $column BIGINT UNSIGNED NOT NULL");
            DB::statement("ALTER TABLE $table ADD CONSTRAINT {$table}_{$column}_foreign FOREIGN KEY ($column) REFERENCES users(id)");
        }

        DB::statement(<<<'SQL'
CREATE TABLE user_roles (
    user_id BIGINT UNSIGNED NOT NULL,
    role ENUM('admin','approver','clerk','viewer') NOT NULL,
    PRIMARY KEY (user_id, role),
    INDEX (role),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);
        // The existing employee keeps full access.
        DB::statement("INSERT INTO user_roles (user_id, role) SELECT id, 'admin' FROM users");

        DB::statement(<<<'SQL'
CREATE TABLE incoming_sequences (
    archive_year SMALLINT UNSIGNED PRIMARY KEY,
    last_number INT UNSIGNED NOT NULL DEFAULT 0
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);
        DB::statement(<<<'SQL'
INSERT INTO incoming_sequences (archive_year, last_number)
SELECT incoming_year, MAX(incoming_number) FROM correspondence_records
WHERE incoming_year IS NOT NULL GROUP BY incoming_year
SQL);

        DB::statement(<<<'SQL'
ALTER TABLE correspondence_records
    ADD approval_status ENUM('draft','submitted','approved') NULL,
    ADD approval_submitted_by BIGINT UNSIGNED NULL,
    ADD approval_submitted_at TIMESTAMP NULL,
    ADD approval_decided_by BIGINT UNSIGNED NULL,
    ADD approval_decided_at TIMESTAMP NULL,
    ADD approval_return_note TEXT NULL,
    ADD deadline_closed_at TIMESTAMP NULL,
    ADD INDEX correspondence_records_approval_status_index (approval_status),
    ADD CONSTRAINT correspondence_records_approval_submitted_by_foreign FOREIGN KEY (approval_submitted_by) REFERENCES users(id),
    ADD CONSTRAINT correspondence_records_approval_decided_by_foreign FOREIGN KEY (approval_decided_by) REFERENCES users(id)
SQL);
        DB::statement(<<<'SQL'
UPDATE correspondence_records r
SET r.approval_status = CASE WHEN EXISTS (SELECT 1 FROM issuances i WHERE i.record_id = r.id) THEN 'approved' ELSE 'draft' END
WHERE r.record_type <> 'incoming'
SQL);
        DB::statement(<<<'SQL'
ALTER TABLE correspondence_records ADD CONSTRAINT correspondence_records_approval_status_check
    CHECK ((record_type = 'incoming') = (approval_status IS NULL))
SQL);

        // Uploaded logos live on the private disk; logo_path keeps pointing to bundled public logos.
        DB::statement('ALTER TABLE organizations ADD logo_storage_key VARCHAR(255) NULL');
    }

    public function down(): void
    {
        if (DB::table('users')->where('id', '<>', 1)->exists()) {
            throw new LogicException('Several user accounts exist. Restore a backup before reversing this migration.');
        }

        DB::statement('ALTER TABLE organizations DROP COLUMN logo_storage_key');
        DB::statement('ALTER TABLE correspondence_records DROP CHECK correspondence_records_approval_status_check');
        DB::statement('ALTER TABLE correspondence_records DROP FOREIGN KEY correspondence_records_approval_submitted_by_foreign');
        DB::statement('ALTER TABLE correspondence_records DROP FOREIGN KEY correspondence_records_approval_decided_by_foreign');
        DB::statement(<<<'SQL'
ALTER TABLE correspondence_records
    DROP INDEX correspondence_records_approval_status_index,
    DROP COLUMN approval_status, DROP COLUMN approval_submitted_by, DROP COLUMN approval_submitted_at,
    DROP COLUMN approval_decided_by, DROP COLUMN approval_decided_at, DROP COLUMN approval_return_note,
    DROP COLUMN deadline_closed_at
SQL);
        DB::statement('DROP TABLE IF EXISTS incoming_sequences');
        DB::statement('DROP TABLE IF EXISTS user_roles');

        $this->dropUserForeignKeys();
        DB::statement('ALTER TABLE users DROP COLUMN active');
        DB::statement('ALTER TABLE users MODIFY id TINYINT UNSIGNED NOT NULL DEFAULT 1');
        DB::statement('ALTER TABLE users ADD CHECK (id = 1)');
        foreach (self::USER_REFERENCES as $table => $column) {
            DB::statement("ALTER TABLE $table MODIFY $column TINYINT UNSIGNED NOT NULL DEFAULT 1");
            DB::statement("ALTER TABLE $table ADD FOREIGN KEY ($column) REFERENCES users(id)");
        }
    }

    private function dropUserForeignKeys(): void
    {
        foreach (self::USER_REFERENCES as $table => $column) {
            $names = DB::table('information_schema.KEY_COLUMN_USAGE')
                ->whereRaw('TABLE_SCHEMA = DATABASE()')
                ->where('TABLE_NAME', $table)->where('COLUMN_NAME', $column)
                ->where('REFERENCED_TABLE_NAME', 'users')
                ->pluck('CONSTRAINT_NAME');
            foreach ($names as $name) {
                DB::statement("ALTER TABLE $table DROP FOREIGN KEY `$name`");
            }
        }
    }

    /** @return list<string> */
    private function checkConstraints(string $table): array
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)->where('CONSTRAINT_TYPE', 'CHECK')
            ->pluck('CONSTRAINT_NAME')->all();
    }
};
