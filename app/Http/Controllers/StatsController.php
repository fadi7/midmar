<?php

namespace App\Http\Controllers;

use App\Support\CircularRecipients;
use App\Support\DeadlineAlerts;
use App\Support\OrganizationLogo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Figures for the home dashboard. Deleted records are left out. */
class StatsController extends Controller
{
    public function __invoke()
    {
        $today = DeadlineAlerts::today();
        $first = now(config('archive.timezone'))->startOfMonth()->subMonths(11)->toDateString();

        return [
            'generated_on' => $today,
            'monthly' => $this->monthly($today),
            'reply_within_deadline' => $this->replyWithinDeadline($today),
            'top_organizations' => $this->topOrganizations(),
            'federation_responses' => CircularRecipients::federationStats($first, $today),
            'pending' => [
                'incoming_awaiting_archive' => DB::table('correspondence_records')
                    ->where('record_type', 'incoming')->where('incoming_status', 'pending_archive')->count(),
                'drafts' => DB::table('correspondence_records')->where('approval_status', 'draft')->count(),
                'drafts_awaiting_approval' => DB::table('correspondence_records')->where('approval_status', 'submitted')->count(),
                'overdue_deadlines' => DeadlineAlerts::openDeadlines()->whereRaw(DeadlineAlerts::dueOnSql().' < ?', [$today])->count(),
            ],
        ];
    }

    /**
     * Counts per month over the last 12 months (current month included): incoming by date of receipt,
     * outgoing letters and circulars by their issued document date.
     */
    private function monthly(string $today): array
    {
        $months = [];
        $first = now(config('archive.timezone'))->startOfMonth()->subMonths(11);
        for ($i = 0; $i < 12; $i++) {
            $months[$first->copy()->addMonths($i)->format('Y-m')] = ['incoming' => 0, 'outgoing' => 0, 'circular' => 0];
        }

        $rows = DB::table('correspondence_records as records')
            ->leftJoin('issuances', 'issuances.record_id', '=', 'records.id')
            ->leftJoin('issue_reservations as reservations', 'reservations.record_id', '=', 'issuances.record_id')
            ->whereRaw('COALESCE(records.received_on, reservations.document_date) BETWEEN ? AND ?', [$first->toDateString(), $today])
            ->groupByRaw("DATE_FORMAT(COALESCE(records.received_on, reservations.document_date), '%Y-%m'), records.record_type")
            ->selectRaw("DATE_FORMAT(COALESCE(records.received_on, reservations.document_date), '%Y-%m') AS month, records.record_type, COUNT(*) AS total")
            ->get();
        foreach ($rows as $row) {
            if (isset($months[$row->month])) {
                $months[$row->month][$row->record_type] = (int) $row->total;
            }
        }

        return array_map(fn ($month, $counts) => ['month' => $month] + $counts, array_keys($months), $months);
    }

    /**
     * Among issued letters and circulars with a deadline that was answered (first reply), closed, or has passed:
     * the share answered or closed on or before the deadline.
     */
    private function replyWithinDeadline(string $today): array
    {
        $lateReply = CircularRecipients::lateReply();
        $rows = DeadlineAlerts::calendarQuery($today)->addSelect('records.tracks_circular_replies')
            ->selectRaw('EXISTS ('.$lateReply->toSql().') AS has_late_reply', $lateReply->getBindings())->get();

        $considered = 0;
        $onTime = 0;
        foreach ($rows as $row) {
            $closedOn = $row->deadline_closed_at === null ? null : Carbon::parse($row->deadline_closed_at, config('app.timezone'))
                ->setTimezone(config('archive.timezone'))->toDateString();
            $answeredOn = collect([$row->reply_completed_on, $closedOn])->filter()->min();
            if ($answeredOn === null && $row->due_on >= $today) {
                continue;
            }
            $considered++;
            $finishedByReplies = $row->tracks_circular_replies && $row->reply_completed_on !== null
                && $row->reply_completed_on === $answeredOn;
            if ($finishedByReplies ? ! $row->has_late_reply : ($answeredOn !== null && $answeredOn <= $row->due_on)) {
                $onTime++;
            }
        }

        return [
            'considered' => $considered,
            'on_time' => $onTime,
            'rate' => $considered === 0 ? null : round($onTime / $considered, 3),
        ];
    }

    private function topOrganizations(): array
    {
        return DB::table('correspondence_records as records')
            ->join('organizations', 'organizations.id', '=', 'records.organization_id')
            ->groupBy('organizations.id', 'organizations.name', 'organizations.logo_path', 'organizations.logo_storage_key')
            ->orderByDesc('total')->orderBy('organizations.name')->limit(5)
            ->select('organizations.id', 'organizations.name', 'organizations.logo_path', 'organizations.logo_storage_key')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(records.record_type = 'incoming') AS incoming")
            ->selectRaw("SUM(records.record_type = 'outgoing') AS outgoing")
            ->selectRaw("SUM(records.record_type = 'circular') AS circular")
            ->get()
            ->map(fn ($organization) => [
                'id' => (int) $organization->id,
                'name' => $organization->name,
                'logo_url' => OrganizationLogo::url($organization->id, $organization->logo_path, $organization->logo_storage_key),
                'total' => (int) $organization->total,
                'incoming' => (int) $organization->incoming,
                'outgoing' => (int) $organization->outgoing,
                'circular' => (int) $organization->circular,
            ])->all();
    }
}
