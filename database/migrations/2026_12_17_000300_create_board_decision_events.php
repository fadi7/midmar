<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('board_decision_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('board_decision_id')->constrained()->cascadeOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event_type', 32);
            $table->json('details')->nullable();
            $table->dateTime('recorded_at');
            $table->boolean('date_only')->default(false);
            $table->index(['board_decision_id', 'recorded_at', 'id']);
        });

        foreach ([
            ['created', 'created_at', 'created_by'],
            ['approved', 'approved_at', 'approved_by'],
            ['issued', 'issued_at', null],
            ['voting_closed', 'closed_at', null],
        ] as [$event, $date, $actor]) {
            $source = DB::table('board_decisions')->whereNotNull($date)->select('id');
            $actor ? $source->addSelect($actor) : $source->selectRaw('NULL');
            DB::table('board_decision_events')->insertUsing(
                ['board_decision_id', 'actor_id', 'event_type', 'recorded_at'],
                $source->selectRaw('?, '.$date, [$event])
            );
        }

        DB::table('board_decision_events')->insertUsing(
            ['board_decision_id', 'event_type', 'details', 'recorded_at', 'date_only'],
            DB::table('board_decision_votes')->whereNotNull('voted_on')->select('board_decision_id')
                ->selectRaw(
                    "?, JSON_OBJECT('member', TRIM(CONCAT(honorific, ' ', name)), 'vote', vote), voted_on, ?",
                    ['vote_recorded', true]
                )
        );

        foreach ([
            ['board_decision_attachments', 'attachment_added', "JSON_OBJECT('id', id, 'name', original_name)"],
            ['board_decision_notes', 'note_added', "JSON_OBJECT('body', body)"],
        ] as [$table, $event, $details]) {
            DB::table('board_decision_events')->insertUsing(
                ['board_decision_id', 'actor_id', 'event_type', 'details', 'recorded_at'],
                DB::table($table)->select('board_decision_id', 'created_by')
                    ->selectRaw('?, '.$details.', created_at', [$event])
            );
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('board_decision_events');
    }
};
