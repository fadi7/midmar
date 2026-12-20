<?php

namespace Tests\Feature;

use Tests\TestCase;

class ArabicMessagesTest extends TestCase
{
    public function test_framework_messages_are_in_arabic(): void
    {
        $this->getJson('/api/records')->assertUnauthorized()
            ->assertJson(['message' => 'انتهت الجلسة أو لم تسجل الدخول. سجل الدخول من جديد.']);

        $this->signIn();
        $this->getJson('/api/records/999999')->assertNotFound()->assertJson(['message' => 'العنصر المطلوب غير موجود.']);
    }

    public function test_validation_messages_are_in_arabic(): void
    {
        $this->signIn();

        $this->postJson('/api/records/incoming', ['received_on' => '10-02-2026', 'reply_to_ids' => 'x'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.subject.0', 'الموضوع مطلوب.')
            ->assertJsonPath('errors.received_on.0', 'صيغة تاريخ الاستلام غير صحيحة؛ المطلوب Y-m-d.')
            ->assertJsonPath('errors.reply_to_ids.0', 'يجب أن تكون قيمة الكتب المرتبطة قائمة.');
    }
}
