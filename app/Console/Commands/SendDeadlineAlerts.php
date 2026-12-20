<?php

namespace App\Console\Commands;

use App\Mail\DeadlineAlertsMail;
use App\Models\User;
use App\Support\DeadlineAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

/** Emails active admins and approvers a summary of overdue and upcoming reply deadlines. Scheduled daily. */
class SendDeadlineAlerts extends Command
{
    protected $signature = 'archive:deadline-alerts {--days= : Alert window in days (default: config archive.deadline_alert_days)}';

    protected $description = 'Email active admins and approvers a summary of overdue and upcoming reply deadlines';

    public function handle(): int
    {
        $days = $this->option('days');
        $summary = DeadlineAlerts::summary($days === null ? null : max(0, (int) $days));
        if ($summary['counts']['total'] === 0) {
            $this->info('No open deadlines to report.');

            return self::SUCCESS;
        }

        $recipients = User::query()->where('active', true)->where('is_agent', false)
            ->whereIn('id', fn ($roles) => $roles->select('user_id')->from('user_roles')->whereIn('role', ['admin', 'approver']))
            ->orderBy('id')->get();
        foreach ($recipients as $recipient) {
            Mail::to($recipient)->send(new DeadlineAlertsMail($summary));
        }
        $this->info(sprintf('Sent %d deadline alerts to %d recipients.', $summary['counts']['total'], $recipients->count()));

        return self::SUCCESS;
    }
}
