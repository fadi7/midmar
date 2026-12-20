<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
CREATE TABLE organizations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(255) NOT NULL,
    INDEX (name)
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE organization_tags (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(150) NOT NULL UNIQUE
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE organization_tag_assignments (
    organization_id BIGINT UNSIGNED NOT NULL,
    tag_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (organization_id, tag_id),
    INDEX (tag_id, organization_id),
    FOREIGN KEY (organization_id) REFERENCES organizations(id) ON DELETE CASCADE,
    FOREIGN KEY (tag_id) REFERENCES organization_tags(id) ON DELETE CASCADE
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE signers (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(180) NOT NULL,
    title VARCHAR(180) NOT NULL,
    signature_storage_key VARCHAR(255),
    active BOOLEAN NOT NULL DEFAULT TRUE
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE correspondence_records (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    record_type VARCHAR(12) CHARACTER SET ascii NOT NULL,
    subject VARCHAR(512) NOT NULL,
    body MEDIUMTEXT,
    organization_id BIGINT UNSIGNED,
    addressee_name VARCHAR(180),
    addressee_title VARCHAR(180),
    signer_id BIGINT UNSIGNED,
    approved_by_name VARCHAR(180),
    original_due_on DATE,
    deadline_description VARCHAR(500),
    source_document_number VARCHAR(120),
    source_document_date DATE,
    received_on DATE,
    received_via VARCHAR(80),
    incoming_year SMALLINT UNSIGNED,
    incoming_number INT UNSIGNED,
    created_by TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (organization_id) REFERENCES organizations(id),
    FOREIGN KEY (signer_id) REFERENCES signers(id),
    CHECK (record_type IN ('incoming','outgoing','circular')),
    CHECK (incoming_year IS NULL OR incoming_year = YEAR(received_on)),
    CHECK ((record_type = 'incoming' AND received_on IS NOT NULL AND received_via IS NOT NULL
        AND incoming_year IS NOT NULL AND incoming_number IS NOT NULL AND incoming_number > 0
        AND original_due_on IS NULL)
        OR (record_type <> 'incoming' AND incoming_year IS NULL AND incoming_number IS NULL
        AND received_on IS NULL AND received_via IS NULL)),
    UNIQUE (incoming_year, incoming_number),
    UNIQUE (id, record_type),
    INDEX (record_type, received_on),
    INDEX (original_due_on),
    INDEX (source_document_number),
    FULLTEXT (subject, body)
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE attachments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    record_id BIGINT UNSIGNED NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    storage_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
    media_type VARCHAR(127) NOT NULL,
    byte_size BIGINT UNSIGNED NOT NULL,
    sha256 BINARY(32) NOT NULL,
    attachment_role ENUM('main','supplementary') NOT NULL DEFAULT 'supplementary',
    -- NULL allows multiple supplementary attachments on the same record.
    main_record_id BIGINT UNSIGNED GENERATED ALWAYS AS
        (CASE WHEN attachment_role = 'main' THEN record_id ELSE NULL END) STORED,
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    FOREIGN KEY (record_id) REFERENCES correspondence_records(id),
    UNIQUE (main_record_id),
    UNIQUE (id, record_id)
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE number_sequences (
    record_type VARCHAR(12) CHARACTER SET ascii NOT NULL,
    archive_year SMALLINT UNSIGNED NOT NULL,
    last_number INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (record_type, archive_year),
    CHECK (record_type IN ('outgoing','circular'))
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE issue_reservations (
    record_id BIGINT UNSIGNED PRIMARY KEY,
    record_type VARCHAR(12) CHARACTER SET ascii NOT NULL,
    archive_year SMALLINT UNSIGNED NOT NULL,
    registration_number INT UNSIGNED NOT NULL,
    document_date DATE NOT NULL,
    verification_token BINARY(32) NOT NULL UNIQUE,
    FOREIGN KEY (record_id, record_type) REFERENCES correspondence_records(id, record_type),
    FOREIGN KEY (record_type, archive_year) REFERENCES number_sequences(record_type, archive_year),
    UNIQUE (record_type, archive_year, registration_number),
    CHECK (registration_number > 0 AND archive_year = YEAR(document_date))
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE issuances (
    record_id BIGINT UNSIGNED PRIMARY KEY,
    final_attachment_id BIGINT UNSIGNED NOT NULL,
    signer_id BIGINT UNSIGNED NOT NULL,
    signer_name VARCHAR(180) NOT NULL,
    signer_title VARCHAR(180) NOT NULL,
    signature_method ENUM('stored_image','uploaded_signed_file') NOT NULL,
    issued_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    supersedes_record_id BIGINT UNSIGNED UNIQUE,
    FOREIGN KEY (record_id) REFERENCES issue_reservations(record_id),
    FOREIGN KEY (signer_id) REFERENCES signers(id),
    FOREIGN KEY (final_attachment_id, record_id) REFERENCES attachments(id, record_id),
    FOREIGN KEY (supersedes_record_id) REFERENCES issuances(record_id),
    CHECK (supersedes_record_id <> record_id)
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE notes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    record_id BIGINT UNSIGNED NOT NULL,
    body TEXT NOT NULL,
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    FOREIGN KEY (record_id) REFERENCES correspondence_records(id),
    UNIQUE (id, record_id)
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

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
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    FOREIGN KEY (record_id, record_type) REFERENCES correspondence_records(id, record_type),
    FOREIGN KEY (respondent_organization_id) REFERENCES organizations(id),
    FOREIGN KEY (outgoing_record_id, outgoing_type) REFERENCES correspondence_records(id, record_type),
    FOREIGN KEY (outgoing_record_id) REFERENCES issuances(record_id),
    FOREIGN KEY (attachment_id, record_id) REFERENCES attachments(id, record_id),
    CHECK (record_type IN ('incoming','circular') AND outgoing_type = 'outgoing'),
    CHECK (record_type <> 'circular' OR respondent_name IS NOT NULL OR respondent_organization_id IS NOT NULL),
    CHECK ((channel = 'outgoing') = (outgoing_record_id IS NOT NULL)),
    INDEX (record_id, replied_on)
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE deadline_extensions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    record_id BIGINT UNSIGNED NOT NULL,
    record_type VARCHAR(12) CHARACTER SET ascii NOT NULL,
    previous_due_on DATE NOT NULL,
    new_due_on DATE NOT NULL,
    reason TEXT NOT NULL,
    reference_text VARCHAR(255),
    created_by TINYINT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (record_id, record_type) REFERENCES correspondence_records(id, record_type),
    CHECK (record_type IN ('outgoing','circular') AND new_due_on > previous_due_on),
    UNIQUE (record_id, previous_due_on)
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);

        DB::statement(<<<'SQL'
CREATE VIEW current_deadlines AS
SELECT r.id AS record_id, r.original_due_on,
       COALESCE((SELECT MAX(e.new_due_on) FROM deadline_extensions e
                 WHERE e.record_id = r.id), r.original_due_on) AS due_on
FROM correspondence_records r WHERE r.original_due_on IS NOT NULL
SQL);

        DB::statement(<<<'SQL'
CREATE TABLE record_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    record_id BIGINT UNSIGNED NOT NULL,
    actor_id TINYINT UNSIGNED NOT NULL DEFAULT 1,
    event_type VARCHAR(80) NOT NULL,
    note_id BIGINT UNSIGNED,
    -- Snapshot displayed in the timeline, even after the note is edited.
    note_text TEXT,
    occurred_at DATETIME(6),
    recorded_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    old_values JSON,
    new_values JSON,
    FOREIGN KEY (record_id) REFERENCES correspondence_records(id),
    FOREIGN KEY (actor_id) REFERENCES users(id),
    FOREIGN KEY (note_id, record_id) REFERENCES notes(id, record_id),
    CHECK (event_type <> 'note_added' OR
        (note_id IS NOT NULL AND note_text IS NOT NULL AND CHAR_LENGTH(TRIM(note_text)) > 0)),
    INDEX (record_id, recorded_at, id)
) DEFAULT CHARSET=utf8mb4 ENGINE=InnoDB
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE IF EXISTS record_events');
        DB::statement('DROP VIEW IF EXISTS current_deadlines');
        DB::statement('DROP TABLE IF EXISTS deadline_extensions');
        DB::statement('DROP TABLE IF EXISTS replies');
        DB::statement('DROP TABLE IF EXISTS notes');
        DB::statement('DROP TABLE IF EXISTS issuances');
        DB::statement('DROP TABLE IF EXISTS issue_reservations');
        DB::statement('DROP TABLE IF EXISTS number_sequences');
        DB::statement('DROP TABLE IF EXISTS attachments');
        DB::statement('DROP TABLE IF EXISTS correspondence_records');
        DB::statement('DROP TABLE IF EXISTS signers');
        DB::statement('DROP TABLE IF EXISTS organization_tag_assignments');
        DB::statement('DROP TABLE IF EXISTS organization_tags');
        DB::statement('DROP TABLE IF EXISTS organizations');
    }
};
