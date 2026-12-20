<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issued_document_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('record_id')->constrained('correspondence_records')->cascadeOnDelete();
            $table->unsignedInteger('registration_number');
            $table->unsignedSmallInteger('archive_year');
            $table->string('storage_key')->unique();
            $table->char('sha256', 64);
            $table->timestamp('issued_at');
            $table->timestamp('superseded_at');
            $table->string('reason', 1000);
            $table->index(['record_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issued_document_versions');
    }
};
