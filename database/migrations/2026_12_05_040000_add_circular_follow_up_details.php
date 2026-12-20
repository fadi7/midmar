<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('correspondence_records', fn (Blueprint $table) => $table->boolean('requires_reply')->default(true));
        Schema::table('circular_recipients', function (Blueprint $table) {
            $table->string('reply_method', 80)->nullable();
            $table->string('reply_reference', 255)->nullable();
            $table->text('reply_note')->nullable();
            $table->date('exempt_on')->nullable();
            $table->string('exemption_reason', 1000)->nullable();
            $table->date('individual_due_on')->nullable();
        });
        Schema::create('circular_recipient_extensions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('record_id');
            $table->unsignedBigInteger('organization_id');
            $table->foreign(['record_id', 'organization_id'], 'recipient_extensions_recipient_fk')
                ->references(['record_id', 'organization_id'])->on('circular_recipients')->cascadeOnDelete();
            $table->date('previous_due_on')->nullable();
            $table->date('new_due_on');
            $table->string('reason', 1000);
            $table->foreignId('created_by')->constrained('users');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('circular_recipient_extensions');
        Schema::table('circular_recipients', fn (Blueprint $table) => $table->dropColumn(
            ['reply_method', 'reply_reference', 'reply_note', 'exempt_on', 'exemption_reason', 'individual_due_on']
        ));
        Schema::table('correspondence_records', fn (Blueprint $table) => $table->dropColumn('requires_reply'));
    }
};
