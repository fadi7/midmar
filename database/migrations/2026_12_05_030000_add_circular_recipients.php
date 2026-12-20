<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', fn (Blueprint $table) => $table->boolean('is_arab_federation')->default(false));
        Schema::table('correspondence_records', fn (Blueprint $table) => $table->boolean('tracks_circular_replies')->default(false));
        Schema::create('circular_recipients', function (Blueprint $table) {
            $table->foreignId('record_id')->constrained('correspondence_records')->cascadeOnDelete();
            $table->foreignId('organization_id')->constrained('organizations');
            $table->string('organization_name');
            $table->date('manual_reply_on')->nullable();
            $table->primary(['record_id', 'organization_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('circular_recipients');
        Schema::table('correspondence_records', fn (Blueprint $table) => $table->dropColumn('tracks_circular_replies'));
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('is_arab_federation'));
    }
};
