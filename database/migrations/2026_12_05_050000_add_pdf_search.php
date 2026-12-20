<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attachments', fn (Blueprint $table) => $table->char('pdf_indexed_hash', 64)->nullable());
        Schema::create('attachment_pdf_pages', function (Blueprint $table) {
            $table->foreignId('attachment_id')->constrained('attachments')->cascadeOnDelete();
            $table->unsignedInteger('page');
            $table->mediumText('content');
            $table->primary(['attachment_id', 'page']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attachment_pdf_pages');
        Schema::table('attachments', fn (Blueprint $table) => $table->dropColumn('pdf_indexed_hash'));
    }
};
