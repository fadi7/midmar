<script setup>
import { computed, onMounted, ref } from 'vue';
import { AlarmClock, BellRing, CheckCircle2, Megaphone, Send } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { request } from '@/api';

const props = defineProps({
    busy: Boolean,
    run: { type: Function, required: true },
});
const emit = defineEmits(['open', 'loaded']);

const defaultDays = ref(null);
const days = ref(null);
const summary = ref(null);
const ranges = computed(() => [...new Set([3, 7, 14, 30, defaultDays.value].filter(value => value !== null))].sort((a, b) => a - b));
const show = ref('all'); // all | overdue | soon

const load = () => props.run(async () => {
    summary.value = await request(days.value === null ? 'alerts' : 'alerts?days=' + days.value);
    defaultDays.value ??= summary.value.days;
    days.value = summary.value.days;
    emit('loaded', summary.value.counts);
});
onMounted(load);

function pick(value) {
    days.value = value;
    load();
}

const items = computed(() => (summary.value?.items ?? []).filter(item =>
    show.value === 'all' || (show.value === 'overdue' ? item.overdue : !item.overdue)));

function when(item) {
    if (item.days_left < 0) return 'متأخر ' + Math.abs(item.days_left) + ' يوم';
    if (item.days_left === 0) return 'اليوم';
    if (item.days_left === 1) return 'غدًا';
    return 'بعد ' + item.days_left + ' أيام';
}
const typeWords = { outgoing: 'صادر', circular: 'تعميم', incoming: 'وارد' };
</script>

<template>
    <div class="space-y-5">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="no-rule text-2xl font-bold">التنبيهات</h2>
                <p class="mt-1 text-sm text-muted-foreground">مواعيد الرد المفتوحة المتأخرة أو القريبة<template v-if="summary"> · حتى {{ summary.days }} أيام من اليوم</template></p>
            </div>
            <div class="flex items-center gap-1 rounded-lg border bg-white p-1" role="group" aria-label="المدة">
                <button v-for="value in ranges" :key="value" type="button" :disabled="busy"
                    class="rounded-md px-3 py-1.5 text-sm transition" :class="days === value ? 'bg-royal text-white' : 'text-muted-foreground hover:bg-muted'"
                    @click="pick(value)">{{ value === 0 ? 'اليوم' : value + ' أيام' }}</button>
            </div>
        </div>

        <div v-if="summary" class="grid gap-3 sm:grid-cols-3">
            <button type="button" class="panel flex items-center gap-3 p-4 text-start transition" :class="show === 'all' && 'ring-2 ring-royal'" @click="show = 'all'">
                <span class="grid size-11 place-items-center rounded-xl bg-blue-50 text-royal"><BellRing class="size-5" /></span>
                <span><b class="block text-2xl tabular-nums">{{ summary.counts.total }}</b><small class="text-muted-foreground">كل التنبيهات</small></span>
            </button>
            <button type="button" class="panel flex items-center gap-3 p-4 text-start transition" :class="show === 'overdue' && 'ring-2 ring-red-500'" @click="show = 'overdue'">
                <span class="grid size-11 place-items-center rounded-xl bg-red-50 text-red-600"><AlarmClock class="size-5" /></span>
                <span><b class="block text-2xl tabular-nums text-red-700">{{ summary.counts.overdue }}</b><small class="text-muted-foreground">متأخرة</small></span>
            </button>
            <button type="button" class="panel flex items-center gap-3 p-4 text-start transition" :class="show === 'soon' && 'ring-2 ring-amber-500'" @click="show = 'soon'">
                <span class="grid size-11 place-items-center rounded-xl bg-amber-50 text-amber-600"><AlarmClock class="size-5" /></span>
                <span><b class="block text-2xl tabular-nums text-amber-700">{{ summary.counts.due_soon }}</b><small class="text-muted-foreground">قريبة</small></span>
            </button>
        </div>

        <div v-if="summary && !items.length" class="panel grid place-items-center gap-2 p-10 text-center text-muted-foreground">
            <CheckCircle2 class="size-10 text-emerald-500" />
            <p class="font-medium text-foreground">لا توجد تنبيهات</p>
            <p class="text-sm">كل مواعيد الرد ضمن المدة المختارة منجزة أو بعيدة.</p>
        </div>

        <ul v-else-if="summary" class="panel divide-y">
            <li v-for="item in items" :key="item.id">
                <button type="button" class="flex w-full items-center gap-4 p-4 text-start transition hover:bg-muted/40" @click="emit('open', item.id, item.record_type)">
                    <span class="grid size-10 shrink-0 place-items-center rounded-xl" :class="item.overdue ? 'bg-red-50 text-red-600' : 'bg-amber-50 text-amber-600'">
                        <component :is="item.record_type === 'circular' ? Megaphone : Send" class="size-5" />
                    </span>
                    <span class="min-w-0 flex-1">
                        <span class="block truncate font-medium">{{ item.subject || 'بدون موضوع' }}</span>
                        <span class="mt-0.5 block text-sm text-muted-foreground">
                            {{ typeWords[item.record_type] }}<template v-if="item.registration_number"> {{ item.registration_number }}/{{ item.archive_year }}</template>
                            <template v-if="item.organization"> · {{ item.organization }}</template>
                            <template v-if="item.pending_recipients > 0"> · بانتظار {{ item.pending_recipients }} اتحاد</template>
                        </span>
                    </span>
                    <span class="shrink-0 text-end">
                        <span class="block rounded-full px-2.5 py-0.5 text-sm font-medium" :class="item.overdue ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-800'">{{ when(item) }}</span>
                        <time class="mt-1 block text-xs tabular-nums text-muted-foreground" :datetime="item.due_on">{{ item.due_on }}</time>
                    </span>
                </button>
            </li>
        </ul>

        <div v-if="summary" class="flex justify-end">
            <Button variant="outline" as="a" href="/deadlines">كل المواعيد</Button>
        </div>
    </div>
</template>
