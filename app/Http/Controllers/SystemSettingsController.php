<?php

namespace App\Http\Controllers;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SystemSettingsController extends Controller
{
    private const TYPES = ['incoming', 'outgoing', 'circular', 'board_decision'];

    public function show(Request $request): array
    {
        $year = (int) ($request->validate(['year' => 'sometimes|integer|between:1900,9999'])['year'] ?? now('Asia/Dubai')->year);

        $current = now('Asia/Dubai')->year;
        $years = DB::table('number_sequences')->pluck('archive_year')
            ->merge(DB::table('incoming_sequences')->pluck('archive_year'))
            ->merge(DB::table('board_decision_sequences')->pluck('archive_year'))
            ->merge(DB::table('board_decisions')->whereNotNull('decision_year')->distinct()->pluck('decision_year'))
            ->merge(DB::table('issue_reservations')->distinct()->pluck('archive_year'))
            ->merge(DB::table('correspondence_records')->whereNotNull('incoming_year')->distinct()->pluck('incoming_year'))
            ->merge([$year, $current - 1, $current, $current + 1])
            ->map(fn ($value) => (int) $value)->unique()->sortDesc()->values();

        return [
            'year' => $year,
            'years' => $years,
            'counters' => array_map(function (string $type) use ($year) {
                $used = $this->highestUsed($type, $year);

                return ['type' => $type, 'minimum' => $used + 1,
                    'next_number' => max($used, (int) $this->counter($type, $year)->value('last_number')) + 1];
            }, self::TYPES),
        ];
    }

    public function update(Request $request): Response
    {
        $data = $request->validate([
            'year' => 'required|integer|between:1900,9999',
            'type' => ['required', Rule::in(self::TYPES)],
            'next_number' => 'required|integer|between:1,4294967295',
        ]);
        $year = (int) $data['year'];
        $type = $data['type'];
        $next = (int) $data['next_number'];
        if ($type === 'board_decision' && $next > 9999) {
            throw ValidationException::withMessages(['next_number' => 'الحد الأقصى لترقيم قرارات المكتب التنفيذي هو 9999.']);
        }

        DB::transaction(function () use ($type, $year, $next) {
            $key = $this->key($type, $year);
            DB::table($this->table($type))->insertOrIgnore($key + ['last_number' => 0]);
            $counter = $this->counter($type, $year);
            $counter->lockForUpdate()->first();
            $minimum = $this->highestUsed($type, $year) + 1;
            if ($next < $minimum) {
                throw ValidationException::withMessages(['next_number' => "يجب أن يكون الرقم التالي $minimum أو أكبر في هذه السنة."]);
            }
            $counter->update(['last_number' => $next - 1]);
        }, 3);

        return response()->noContent();
    }

    private function highestUsed(string $type, int $year): int
    {
        if ($type === 'board_decision') {
            return (int) DB::table('board_decisions')->where('decision_year', $year)->max('decision_number');
        }

        return $type === 'incoming'
            ? (int) DB::table('correspondence_records')->where('incoming_year', $year)->max('incoming_number')
            : (int) DB::table('issue_reservations')->where($this->key($type, $year))->max('registration_number');
    }

    private function table(string $type): string
    {
        return match ($type) {
            'incoming' => 'incoming_sequences',
            'board_decision' => 'board_decision_sequences',
            default => 'number_sequences',
        };
    }

    private function key(string $type, int $year): array
    {
        return in_array($type, ['incoming', 'board_decision'], true) ? ['archive_year' => $year] : ['record_type' => $type, 'archive_year' => $year];
    }

    private function counter(string $type, int $year): Builder
    {
        return DB::table($this->table($type))->where($this->key($type, $year));
    }
}
