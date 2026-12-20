<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('board_decision_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_decision_id')->constrained()->cascadeOnDelete();
            $table->string('original_name');
            $table->string('storage_key')->unique();
            $table->string('media_type', 150);
            $table->unsignedInteger('byte_size');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('board_decision_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_decision_id')->constrained()->cascadeOnDelete();
            $table->mediumText('body');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('board_decision_tag', function (Blueprint $table) {
            $table->foreignId('board_decision_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tag_id')->constrained('record_tags')->cascadeOnDelete();
            $table->primary(['board_decision_id', 'tag_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('board_decision_tag');
        Schema::dropIfExists('board_decision_notes');
        Schema::dropIfExists('board_decision_attachments');
    }
};
