<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** System admins may now delete history entries; the deletion log records them as "event". */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE deletion_log MODIFY item_type ENUM('record','attachment','note','reply','event') NOT NULL");
    }

    public function down(): void
    {
        DB::table('deletion_log')->where('item_type', 'event')->delete();
        DB::statement("ALTER TABLE deletion_log MODIFY item_type ENUM('record','attachment','note','reply') NOT NULL");
    }
};
