<?php

use App\Support\RichText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bodies may now be HTML from the rich-text editor. body_text keeps their plain text for search,
 * and the FULLTEXT index moves from (subject, body) to (subject, body_text).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE correspondence_records ADD body_text MEDIUMTEXT NULL AFTER body');
        // Older rows are plain text (copied as is); any HTML body is converted.
        DB::table('correspondence_records')->whereNotNull('body')->orderBy('id')->select('id', 'body')
            ->chunkById(500, function ($records) {
                foreach ($records as $record) {
                    DB::table('correspondence_records')->where('id', $record->id)
                        ->update(['body_text' => RichText::plainText($record->body)]);
                }
            });

        foreach ($this->fulltextIndexes() as $index) {
            DB::statement("ALTER TABLE correspondence_records DROP INDEX `$index`");
        }
        DB::statement('ALTER TABLE correspondence_records ADD FULLTEXT INDEX correspondence_records_search_fulltext (subject, body_text)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE correspondence_records DROP INDEX correspondence_records_search_fulltext');
        DB::statement('ALTER TABLE correspondence_records ADD FULLTEXT INDEX subject (subject, body)');
        DB::statement('ALTER TABLE correspondence_records DROP COLUMN body_text');
    }

    /** @return list<string> */
    private function fulltextIndexes(): array
    {
        return DB::table('information_schema.STATISTICS')->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'correspondence_records')->where('INDEX_TYPE', 'FULLTEXT')
            ->distinct()->pluck('INDEX_NAME')->all();
    }
};
