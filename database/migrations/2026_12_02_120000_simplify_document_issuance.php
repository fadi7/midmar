<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('correspondence_records', fn (Blueprint $table) => $table->date('draft_document_date')->nullable());
        Schema::table('signers', fn (Blueprint $table) => $table->boolean('has_signature')->default(false));
        DB::table('signers')->whereNotNull('signature_storage_key')->update(['has_signature' => true]);
        DB::statement("ALTER TABLE issuances MODIFY signature_method ENUM('stored_image','uploaded_signed_file') NULL");
    }

    public function down(): void
    {
        if (DB::table('issuances')->whereNull('signature_method')->exists()) {
            throw new LogicException('New issuances have no signature method. Restore a backup before reversing this migration.');
        }

        DB::statement("ALTER TABLE issuances MODIFY signature_method ENUM('stored_image','uploaded_signed_file') NOT NULL");
        Schema::table('signers', fn (Blueprint $table) => $table->dropColumn('has_signature'));
        Schema::table('correspondence_records', fn (Blueprint $table) => $table->dropColumn('draft_document_date'));
    }
};
