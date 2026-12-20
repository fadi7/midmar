<?php

namespace Tests\Feature;

use App\Mail\DeadlineAlertsMail;
use App\Models\User;
use App\Support\DeadlineAlerts;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Deadline alerts (API and daily email) and the dashboard statistics. */
class AlertsAndStatsTest extends TestCase
{
    private function day(int $offset): string
    {
        return now('Asia/Dubai')->addDays($offset)->toDateString();
    }

    private function issuedWithDeadline(int $dueIn, string $subject = 'كتاب بمهلة'): int
    {
        return $this->issuedOutgoing(['subject' => $subject, 'draft_document_date' => $this->day(0), 'original_due_on' => $this->day($dueIn)])['id'];
    }

    private function issuedCircular(int $dueIn): int
    {
        $id = $this->post('/api/records/circular', ['signer_id' => $this->signer(), 'pdf' => $this->pdf(), 'original_due_on' => $this->day($dueIn)],
            ['Accept' => 'application/json'])->json('id');
        $this->submitAndIssue('circular', $id);

        return $id;
    }

    public function test_alerts_list_open_deadlines_that_are_overdue_or_due_soon(): void
    {
        $this->signIn();
        $overdue = $this->issuedWithDeadline(-3, 'متأخر');
        $soon = $this->issuedWithDeadline(2, 'قريب');
        $this->issuedWithDeadline(30, 'بعيد');
        $closed = $this->issuedWithDeadline(-1, 'مغلق');
        $this->postJson("/api/records/$closed/deadline/close", ['note' => 'تم الرد هاتفيًا'])->assertNoContent();
        $answered = $this->issuedCircular(1);
        $this->incoming(['received_on' => $this->day(0), 'reply_to_ids' => [$answered]]);
        $this->outgoingDraft(['original_due_on' => $this->day(-5)]);

        $this->getJson('/api/alerts')->assertOk()
            ->assertJsonPath('days', 7)
            ->assertJsonPath('counts', ['overdue' => 1, 'due_soon' => 1, 'total' => 2])
            ->assertJsonPath('items.0.id', $overdue)->assertJsonPath('items.0.overdue', true)->assertJsonPath('items.0.days_left', -3)
            ->assertJsonPath('items.1.id', $soon)->assertJsonPath('items.1.days_left', 2);
        $this->getJson('/api/alerts?days=40')->assertJsonPath('counts.total', 3);
        $this->getJson('/api/alerts?days=-1')->assertJsonValidationErrors('days');
        $this->assertDatabaseHas('record_events', ['record_id' => $closed, 'event_type' => 'deadline_closed', 'note_text' => 'تم الرد هاتفيًا']);
    }

    public function test_the_daily_command_emails_active_admins_and_approvers(): void
    {
        Mail::fake();
        $admin = $this->signIn();
        $approver = User::factory()->roles(['approver'])->create();
        User::factory()->roles(['clerk'])->create();
        User::factory()->roles(['approver'])->create(['active' => false]);
        User::factory()->roles(['approver'])->create(['is_agent' => true]);

        $this->artisan('archive:deadline-alerts')->assertExitCode(0);
        Mail::assertNothingSent();

        $this->issuedWithDeadline(-2);
        $this->artisan('archive:deadline-alerts')->assertExitCode(0);
        Mail::assertSent(DeadlineAlertsMail::class, 2);
        Mail::assertSent(DeadlineAlertsMail::class, fn ($mail) => $mail->hasTo($admin->email) && $mail->summary['counts']['overdue'] === 1);
        Mail::assertSent(DeadlineAlertsMail::class, fn ($mail) => $mail->hasTo($approver->email));
        $this->assertStringContainsString('كتاب بمهلة', (new DeadlineAlertsMail(DeadlineAlerts::summary()))->render());
    }

    public function test_the_alert_command_is_scheduled_daily(): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'archive:deadline-alerts'));

        $this->assertNotNull($event);
        $this->assertSame('0 7 * * *', $event->expression);
    }

    public function test_statistics_have_the_dashboard_shape(): void
    {
        $this->signIn();
        $organization = $this->organization('الاتحاد الأردني للدراجات');
        $this->incoming(['organization_id' => $organization, 'received_on' => $this->day(0)]);
        $this->incoming(['organization_id' => $organization, 'received_on' => $this->day(0)]);
        $this->issuedWithDeadline(-2);
        $answered = $this->issuedCircular(3);
        $this->incoming(['received_on' => $this->day(0), 'reply_to_ids' => [$answered]]);
        $this->outgoingDraft();

        $stats = $this->getJson('/api/stats')->assertOk()->assertJsonStructure([
            'generated_on',
            'monthly' => [['month', 'incoming', 'outgoing', 'circular']],
            'reply_within_deadline' => ['considered', 'on_time', 'rate'],
            'top_organizations' => [['id', 'name', 'logo_url', 'total', 'incoming', 'outgoing', 'circular']],
            'pending' => ['incoming_awaiting_archive', 'drafts', 'drafts_awaiting_approval', 'overdue_deadlines'],
        ])->json();

        $this->assertCount(12, $stats['monthly']);
        $this->assertSame(['month' => now('Asia/Dubai')->format('Y-m'), 'incoming' => 3, 'outgoing' => 1, 'circular' => 1], $stats['monthly'][11]);
        $this->assertSame(['considered' => 2, 'on_time' => 1, 'rate' => 0.5], $stats['reply_within_deadline']);
        $this->assertSame('الاتحاد الأردني للدراجات', $stats['top_organizations'][0]['name']);
        $this->assertSame(2, $stats['top_organizations'][0]['total']);
        $this->assertSame(['incoming_awaiting_archive' => 3, 'drafts' => 1, 'drafts_awaiting_approval' => 0, 'overdue_deadlines' => 1], $stats['pending']);
    }
}
