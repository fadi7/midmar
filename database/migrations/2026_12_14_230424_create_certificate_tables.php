<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_events', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('location');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('issuer', 20);
            $table->json('certificate_types');
            $table->string('issue_location')->default('الشارقة - الإمارات');
            $table->date('issue_date')->nullable();
            $table->timestamps();
        });

        Schema::create('certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_event_id')->constrained()->restrictOnDelete();
            $table->string('recipient');
            $table->char('country', 2);
            $table->string('type', 20);
            $table->string('discipline')->nullable();
            $table->string('placement', 80)->nullable();
            $table->char('verification_code', 32)->unique();
            $table->uuid('batch_id')->index();
            $table->string('issue_location');
            $table->date('issue_date');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->index(['certificate_event_id', 'country', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificates');
        Schema::dropIfExists('certificate_events');
    }
};
