<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('correspondence_records', function (Blueprint $table) {
            $table->enum('incoming_status', ['draft', 'pending_archive', 'archived'])->nullable();
            $table->timestamp('sent_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('correspondence_records', fn (Blueprint $table) => $table->dropColumn(['incoming_status', 'sent_at']));
    }
};
