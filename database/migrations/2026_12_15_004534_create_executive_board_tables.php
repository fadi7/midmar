<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('executive_board_members', function (Blueprint $table) {
            $table->id();
            $table->string('honorific', 20);
            $table->string('name', 160);
            $table->string('position', 80);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('board_decisions', function (Blueprint $table) {
            $table->id();
            // A draft has no number or date yet; both are given when it is approved and put to the vote.
            $table->unsignedSmallInteger('decision_year')->nullable();
            $table->unsignedInteger('decision_number')->nullable();
            $table->date('decided_on')->nullable();
            $table->string('subject', 300);
            $table->text('statement');
            // What the voting memo puts to the board, and the decision's final wording, written by the time it is issued.
            $table->text('proposal');
            $table->text('decision')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            // Set once every member has voted.
            $table->timestamp('closed_at')->nullable();
            // Set when the decision is issued after the vote; its PDF exists from then on.
            $table->timestamp('issued_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['decision_year', 'decision_number']);
        });

        // The members who voted on a decision, copied so later changes to the board do not alter it.
        Schema::create('board_decision_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_decision_id')->constrained()->cascadeOnDelete();
            $table->foreignId('member_id')->nullable()->constrained('executive_board_members')->nullOnDelete();
            $table->string('honorific', 20);
            $table->string('name', 160);
            $table->string('position', 80);
            $table->string('vote', 10)->default('pending');
            $table->date('voted_on')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('board_decision_votes');
        Schema::dropIfExists('board_decisions');
        Schema::dropIfExists('executive_board_members');
    }
};
