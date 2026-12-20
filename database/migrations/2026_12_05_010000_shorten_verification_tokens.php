<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * New verification tokens are 9 random bytes (a 12-character link) instead of 32 (43 characters),
 * so the QR code is simpler. Existing 32-byte tokens are kept and their links still work.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE issue_reservations MODIFY verification_token VARBINARY(32) NOT NULL');
    }

    public function down(): void
    {
        // BINARY(32) would right-pad the short tokens with zero bytes and break their links.
    }
};
