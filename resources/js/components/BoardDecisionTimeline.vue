<script setup>
import { computed } from 'vue';
import { CheckCircle2, Clock3, FilePlus2, Gavel, Paperclip, PenLine, Stamp, StickyNote, Tag, Vote } from '@lucide/vue';
import { renderRich } from '@/rich-text';

const props = defineProps({
    events: { type: Array, default: () => [] },
    decisionId: { type: String, required: true },
});
const titles = {
    created: ['أُنشئت المسودة', FilePlus2],
    updated: ['عُدّل القرار', PenLine],
    approved: ['اعتُمد القرار وطُرح للتصويت', Stamp],
    vote_recorded: ['سُجّل تصويت عضو', Vote],
    voting_closed: ['اكتمل التصويت', CheckCircle2],
    voting_reopened: ['أُعيد فتح التصويت', Clock3],
    issued: ['صدر القرار', Gavel],
    attachment_added: ['أُضيف مرفق', Paperclip],
    note_added: ['أُضيفت ملاحظة', StickyNote],
    tags_changed: ['عُدّلت الوسوم', Tag],
};
const votes = { agree: 'وافق', disagree: 'لم يوافق', abstain: 'امتنع', pending: 'أُلغي تسجيل صوته' };
const voteLabels = { agree: 'موافق', disagree: 'غير موافق', abstain: 'ممتنع', pending: 'بانتظار التصويت' };
const dateFormat = new Intl.DateTimeFormat('ar-AE', { timeZone: 'Asia/Dubai', dateStyle: 'long' });
const timeFormat = new Intl.DateTimeFormat('ar-AE', { timeZone: 'Asia/Dubai', timeStyle: 'short' });
const dateTime = value => new Date(value.replace(' ', 'T') + 'Z');
const groups = computed(() => {
    const days = new Map();
    for (const event of props.events) {
        const label = dateFormat.format(dateTime(event.recorded_at));
        if (!days.has(label)) days.set(label, []);
        days.get(label).push(event);
    }
    return [...days];
});

function title(event) {
    if (event.event_type === 'vote_recorded' && event.details?.member) {
        return event.details.member + ' · ' + (votes[event.details.vote] ?? 'سُجّل تصويته');
    }
    return titles[event.event_type]?.[0] ?? 'حدث مسجّل';
}
</script>

<template>
    <section class="space-y-5 rounded-xl border bg-card p-5 sm:p-6">
        <h3 class="no-rule flex items-center gap-2 font-bold"><Clock3 class="size-5 text-royal" /> سجل مراحل القرار</h3>
        <p v-if="!groups.length" class="text-sm text-muted-foreground">لا توجد أحداث مسجلة.</p>
        <div v-for="[day, items] in groups" :key="day">
            <p class="mb-3 text-xs font-semibold text-muted-foreground">{{ day }}</p>
            <ol class="relative space-y-4 border-s-2 ps-6">
                <li v-for="event in items" :key="event.id" class="relative">
                    <span class="absolute -start-[2.3rem] top-0 grid size-7 place-items-center rounded-full bg-blue-50 text-royal ring-4 ring-white">
                        <component :is="titles[event.event_type]?.[1] ?? Clock3" class="size-3.5" />
                    </span>
                    <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                        <p class="font-semibold">{{ title(event) }}</p>
                        <time v-if="!event.date_only" class="text-xs text-muted-foreground" :datetime="dateTime(event.recorded_at).toISOString()">{{ timeFormat.format(dateTime(event.recorded_at)) }}</time>
                        <span v-else class="text-xs text-muted-foreground">الوقت غير مسجّل</span>
                    </div>
                    <p v-if="event.actor_name" class="mt-1 text-sm text-muted-foreground">{{ event.event_type === 'vote_recorded' ? 'سجّل التصويت' : 'بواسطة' }} {{ event.actor_name }}</p>
                    <p v-if="event.event_type === 'vote_recorded' && event.details?.previous_vote && event.details.previous_vote !== 'pending'" class="text-sm text-muted-foreground">الصوت السابق {{ voteLabels[event.details.previous_vote] }}</p>
                    <p v-if="event.event_type === 'approved' && event.details?.number" class="text-sm text-muted-foreground">القرار رقم <bdi>{{ event.details.number }}/{{ event.details.year }}</bdi></p>
                    <a v-if="event.event_type === 'attachment_added' && event.details?.id" class="mt-1 inline-block text-sm text-royal underline" :href="'/api/board-decisions/' + decisionId + '/attachments/' + event.details.id">{{ event.details.name }}</a>
                    <div v-if="event.event_type === 'note_added' && event.details?.body" class="rich-text mt-2 rounded-lg bg-yellow-50 p-3 text-sm" v-html="renderRich(event.details.body)" />
                    <template v-if="event.event_type === 'tags_changed'">
                        <p v-if="event.details?.added?.length" class="text-sm text-muted-foreground">أُضيف {{ event.details.added.join('، ') }}</p>
                        <p v-if="event.details?.removed?.length" class="text-sm text-muted-foreground">أُزيل {{ event.details.removed.join('، ') }}</p>
                    </template>
                </li>
            </ol>
        </div>
    </section>
</template>
