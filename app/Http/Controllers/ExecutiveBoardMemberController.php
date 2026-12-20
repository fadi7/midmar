<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/** The executive board as it stands now. Decisions keep their own copy of the members who voted. */
class ExecutiveBoardMemberController extends Controller
{
    public const HONORIFICS = ['الدكتور', 'الدكتورة', 'السيد', 'السيدة', 'الأستاذ', 'الأستاذة', 'المهندس', 'المهندسة', 'اللواء', 'العميد'];

    public function index(): JsonResponse
    {
        return response()->json(DB::table('executive_board_members')
            ->orderByDesc('is_active')->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'honorific', 'name', 'position', 'sort_order', 'is_active']));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $data['sort_order'] ??= (int) DB::table('executive_board_members')->max('sort_order') + 1;
        $id = DB::table('executive_board_members')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);

        return response()->json(['id' => $id], 201);
    }

    public function update(Request $request, int $member): Response
    {
        abort_unless(DB::table('executive_board_members')->where('id', $member)->exists(), 404);
        $data = $request->validate(array_map(fn (string $rule): string => 'sometimes|'.$rule, $this->rules()) + [
            'is_active' => 'sometimes|boolean',
        ]);
        // An empty order keeps the member where they are.
        $data = array_filter($data, fn ($value, string $key): bool => $key !== 'sort_order' || $value !== null, ARRAY_FILTER_USE_BOTH);
        DB::table('executive_board_members')->where('id', $member)->update($data + ['updated_at' => now()]);

        return response()->noContent();
    }

    /** @return array<string, string> */
    private function rules(): array
    {
        return [
            'honorific' => 'required|string|in:'.implode(',', self::HONORIFICS),
            'name' => 'required|string|max:160',
            'position' => 'required|string|max:80',
            'sort_order' => 'nullable|integer|min:0|max:999',
        ];
    }
}
