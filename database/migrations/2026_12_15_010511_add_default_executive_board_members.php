<?php

use Illuminate\Database\Migrations\Migration;

/**
 * Intentionally a no-op in the open-source snapshot.
 *
 * The original deployment seeded its real executive board members here.
 * Board members are deployment data, not application schema, so fresh
 * installs add them through the admin UI instead. The migration file is
 * kept (with its original timestamp/name) so migration ordering and the
 * recorded migration history of existing databases stay consistent.
 *
 * Do NOT use this clean snapshot to upgrade an existing production
 * database without reviewing every migration difference first.
 */
return new class extends Migration
{
    public function up(): void
    {
        // No default board members in the public snapshot.
    }

    public function down(): void
    {
        // Nothing to roll back.
    }
};
