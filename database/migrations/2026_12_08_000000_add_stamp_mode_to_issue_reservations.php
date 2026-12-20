<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issue_reservations', fn (Blueprint $table) => $table->string('stamp_mode', 4)->default('ar'));
    }

    public function down(): void
    {
        Schema::table('issue_reservations', fn (Blueprint $table) => $table->dropColumn('stamp_mode'));
    }
};
