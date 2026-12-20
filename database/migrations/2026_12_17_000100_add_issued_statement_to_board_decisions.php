<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('board_decisions', function (Blueprint $table) {
            $table->text('issued_statement')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('board_decisions', function (Blueprint $table) {
            $table->dropColumn('issued_statement');
        });
    }
};
