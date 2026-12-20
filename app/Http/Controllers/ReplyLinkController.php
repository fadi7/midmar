<?php

namespace App\Http\Controllers;

use App\Support\ReplyLinks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Links two records as reply and replied-to, from either side. */
class ReplyLinkController extends Controller
{
    /** {reply_to_id}: record {id} replies to it; {reply_id}: it replies to record {id}. Idempotent. */
    public function store(Request $request, string $id)
    {
        $data = $request->validate([
            'reply_to_id' => 'required_without:reply_id|prohibits:reply_id|integer',
            'reply_id' => 'required_without:reply_to_id|integer',
        ]);
        abort_unless(DB::table('correspondence_records')->where('id', $id)->exists(), 404);
        [$reply, $target, $field] = isset($data['reply_to_id'])
            ? [(int) $id, (int) $data['reply_to_id'], 'reply_to_id']
            : [(int) $data['reply_id'], (int) $id, 'reply_id'];

        $result = DB::transaction(function () use ($request, $reply, $target, $field) {
            DB::table('correspondence_records')->whereIn('id', [$reply, $target])->orderBy('id')->lockForUpdate()->get();
            ReplyLinks::assertPair($reply, $target, $field);

            return ReplyLinks::link($reply, $target, $request->user()->id);
        });

        return response()->json($result['link'], $result['created'] ? 201 : 200);
    }

    public function destroy(Request $request, string $id, string $otherId)
    {
        abort_unless(DB::table('correspondence_records')->where('id', $id)->exists(), 404);
        $deleted = DB::transaction(fn () => ReplyLinks::unlink((int) $id, (int) $otherId, $request->user()->id));
        abort_unless($deleted, 404);

        return response()->noContent();
    }
}
