<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** Tags attached to records (record_tags / record_tag), separate from organization tags. */
class RecordTags
{
    /**
     * @param  list<int|string>  $recordIds
     * @return array<int, list<array{id: int, name: string}>>
     */
    public static function forRecords(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }

        return DB::table('record_tag')->join('record_tags', 'record_tags.id', '=', 'record_tag.tag_id')
            ->whereIn('record_tag.record_id', $recordIds)->orderBy('record_tags.name')
            ->get(['record_tag.record_id', 'record_tags.id', 'record_tags.name'])
            ->groupBy('record_id')
            ->map(fn ($tags) => $tags->map(fn ($tag) => ['id' => (int) $tag->id, 'name' => $tag->name])->values()->all())
            ->all();
    }
}
