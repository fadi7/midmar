<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('certificate_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('certificate_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 30);
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['certificate_event_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_activities');
        Schema::table('certificates', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
