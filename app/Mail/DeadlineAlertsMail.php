<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Daily summary of overdue and upcoming reply deadlines (built inline; no Blade view). */
class DeadlineAlertsMail extends Mailable
{
    use Queueable, SerializesModels;

    private const TYPES = ['outgoing' => 'صادر', 'circular' => 'تعميم', 'incoming' => 'وارد'];

    /** @param  array{days: int, today: string, counts: array, items: list<array>}  $summary */
    public function __construct(public array $summary) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: sprintf(
            'تنبيهات المهل: %d متأخرة و%d قريبة الاستحقاق',
            $this->summary['counts']['overdue'],
            $this->summary['counts']['due_soon'],
        ));
    }

    public function content(): Content
    {
        $rows = '';
        foreach ($this->summary['items'] as $item) {
            $status = $item['overdue']
                ? 'متأخرة '.abs($item['days_left']).' يوم'
                : ($item['days_left'] === 0 ? 'تستحق اليوم' : 'متبقٍ '.$item['days_left'].' يوم');
            $rows .= sprintf(
                '<tr><td>%s</td><td>%s/%s</td><td><a href="%s">%s</a></td><td>%s</td><td>%s</td><td>%s</td></tr>',
                e(self::TYPES[$item['record_type']] ?? $item['record_type']),
                e((string) $item['registration_number']),
                e((string) $item['archive_year']),
                e(url('/records/'.$item['id'])),
                e($item['subject']),
                e($item['organization'] ?? '—'),
                e($item['due_on']),
                e($status),
            );
        }

        $html = '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif">'
            .'<p>ملخص مهل الردود حتى '.e($this->summary['today']).' (نافذة '.(int) $this->summary['days'].' أيام):</p>'
            .'<table border="1" cellpadding="6" cellspacing="0" style="border-collapse:collapse">'
            .'<thead><tr><th>النوع</th><th>الرقم</th><th>الموضوع</th><th>الجهة</th><th>المهلة</th><th>الحالة</th></tr></thead>'
            .'<tbody>'.$rows.'</tbody></table></div>';

        return new Content(htmlString: $html);
    }
}
