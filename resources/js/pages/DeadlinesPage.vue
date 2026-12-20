<script setup>
import { computed, ref } from 'vue';
import { AlarmClock, CalendarCheck2, CalendarClock, CalendarDays, ChevronLeft, ChevronRight, CircleCheck, List, Megaphone, Search, Send, TriangleAlert } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { request } from '@/api';
import { labels, recordUrl } from '@/archive-labels';

const props = defineProps({
    deadlines: { type: Array, required: true },
    busy: Boolean,
    run: { type: Function, default: null },
    reload: { type: Function, default: async () => {} },
});
const emit = defineEmits(['open']);

const today = computed(() => props.deadlines[0]?.today ?? new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Dubai' }).format());
const startOfToday = computed(() => new Date(today.value + 'T12:00'));
const alertDays = computed(() => props.deadlines[0]?.alert_days);

function bucketOf(item) {
    return ['closed', 'complete'].includes(item.status) ? 'done' : item.status;
}
const buckets = computed(() => ({
    overdue: { label: 'متأخرة', icon: TriangleAlert, card: 'border-red-200 bg-red-50 text-red-800', badge: 'bg-red-100 text-red-800', bar: 'bg-red-500' },
    soon: { label: alertDays.value === 0 ? 'اليوم' : alertDays.value ? 'خلال ' + alertDays.value + ' أيام' : 'قريبة', icon: AlarmClock, card: 'border-amber-200 bg-amber-50 text-amber-800', badge: 'bg-amber-100 text-amber-800', bar: 'bg-amber-500' },
    later: { label: 'قادمة', icon: CalendarClock, card: 'border-blue-200 bg-blue-50 text-royal', badge: 'bg-blue-100 text-royal', bar: 'bg-royal' },
    done: { label: 'منجزة', icon: CircleCheck, card: 'border-emerald-200 bg-emerald-50 text-emerald-800', badge: 'bg-emerald-100 text-emerald-800', bar: 'bg-emerald-500' },
}));
const order = ['overdue', 'soon', 'later', 'done'];

const view = ref('list');
const bucket = ref('open'); // open | overdue | soon | later | done
const recordType = ref('');
const query = ref('');

const items = computed(() => props.deadlines.map(item => ({ ...item, bucket: bucketOf(item), days: item.days_left })));
const counts = computed(() => Object.fromEntries(order.map(key => [key, items.value.filter(item => item.bucket === key).length])));
const filtered = computed(() => items.value.filter(item =>
    (bucket.value === 'open' ? item.bucket !== 'done' : item.bucket === bucket.value)
    && (!recordType.value || item.record_type === recordType.value)
    && (!query.value.trim() || (item.subject + ' ' + (item.registration_number ?? '')).includes(query.value.trim()))));
const grouped = computed(() => order.map(key => ({ key, items: filtered.value.filter(item => item.bucket === key) })).filter(group => group.items.length));

function remaining(item) {
    if (item.bucket === 'done') return item.deadline_closed_at ? 'أغلقت' : 'اكتملت الردود';
    if (item.days === 0) return 'اليوم';
    if (item.days === 1) return 'غدًا';
    if (item.days === -1) return 'متأخرة يومًا';
    return item.days < 0 ? 'متأخرة ' + -item.days + ' يوم' : 'بعد ' + item.days + ' يوم';
}
const dayOf = date => Number(date.slice(8, 10));
const monthOf = date => new Date(date + 'T12:00').toLocaleDateString('ar', { month: 'short' });

const confirming = ref(null);
const closureReason = ref('');
const close = item => props.run?.(async () => {
    await request('records/' + item.id + '/deadline/close', { method: 'POST', body: JSON.stringify({ note: closureReason.value.trim() }) });
    confirming.value = null;
    await props.reload();
});

// Month calendar
const currentMonth = () => new Date(startOfToday.value.getFullYear(), startOfToday.value.getMonth(), 1);
const month = ref(currentMonth());
const monthLabel = computed(() => month.value.toLocaleDateString('ar', { month: 'long', year: 'numeric' }));
const weekdays = ['أحد', 'اثنين', 'ثلاثاء', 'أربعاء', 'خميس', 'جمعة', 'سبت'];
const cells = computed(() => {
    const first = month.value;
    const start = new Date(first);
    start.setDate(1 - first.getDay());
    return Array.from({ length: 42 }, (_, index) => {
        const date = new Date(start);
        date.setDate(start.getDate() + index);
        const key = date.toLocaleDateString('en-CA');
        return {
            key, day: date.getDate(), inMonth: date.getMonth() === first.getMonth(),
            today: key === today.value,
            items: filtered.value.filter(item => item.due_on === key),
        };
    });
});
const shiftMonth = step => { month.value = new Date(month.value.getFullYear(), month.value.getMonth() + step, 1); };
</script>

<template>
    <div class="space-y-5">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="no-rule text-2xl font-bold">المواعيد</h2>
                <p class="mt-1 text-sm text-muted-foreground">مهل الردود على الكتب الصادرة والتعاميم المعتمدة.</p>
            </div>
            <div class="inline-flex rounded-lg border bg-white p-1" role="tablist" aria-label="طريقة العرض">
                <button type="button" role="tab" :aria-selected="view === 'list'" :class="['flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm', view === 'list' ? 'bg-royal text-white' : 'hover:bg-muted']" @click="view = 'list'"><List class="size-4" /> قائمة</button>
                <button type="button" role="tab" :aria-selected="view === 'calendar'" :class="['flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm', view === 'calendar' ? 'bg-royal text-white' : 'hover:bg-muted']" @click="view = 'calendar'"><CalendarDays class="size-4" /> تقويم</button>
            </div>
        </div>

        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            <button v-for="key in order" :key="key" type="button"
                :class="['flex items-center gap-3 rounded-xl border p-4 text-start transition hover:shadow-md', buckets[key].card, bucket === key && 'ring-2 ring-current']"
                @click="bucket = bucket === key ? 'open' : key">
                <component :is="buckets[key].icon" class="size-6 shrink-0" />
                <span>
                    <span class="block text-2xl font-bold tabular-nums leading-none">{{ counts[key] }}</span>
                    <span class="text-sm">{{ buckets[key].label }}</span>
                </span>
            </button>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <div class="relative min-w-60 flex-1">
                <Search class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground" />
                <Input v-model="query" placeholder="ابحث بالموضوع أو الرقم" class="h-10 bg-white pr-9" />
            </div>
            <div class="inline-flex rounded-lg border bg-white p-1">
                <button v-for="option in [['', 'الكل'], ['outgoing', 'الصادر'], ['circular', 'التعاميم']]" :key="option[0]" type="button"
                    :class="['rounded-md px-3 py-1.5 text-sm', recordType === option[0] ? 'bg-secondary font-semibold text-royal' : 'hover:bg-muted']"
                    @click="recordType = option[0]">{{ option[1] }}</button>
            </div>
            <Button v-if="bucket !== 'open'" variant="ghost" size="sm" @click="bucket = 'open'">عرض كل المفتوحة</Button>
        </div>

        <!-- List -->
        <template v-if="view === 'list'">
            <div v-if="!grouped.length" class="panel grid place-items-center gap-2 px-6 py-16 text-center text-muted-foreground">
                <CalendarCheck2 class="size-10 opacity-40" />
                <p>{{ deadlines.length ? 'لا توجد مهل مطابقة.' : 'لا توجد مهل مسجلة.' }}</p>
            </div>
            <section v-for="group in grouped" :key="group.key" class="panel overflow-hidden">
                <h3 :class="['flex items-center gap-2 border-b px-5 py-3 text-sm font-bold', buckets[group.key].card, 'border-x-0 border-t-0']">
                    <component :is="buckets[group.key].icon" class="size-4" /> {{ buckets[group.key].label }}
                    <span class="rounded-full bg-white/70 px-2 text-xs">{{ group.items.length }}</span>
                </h3>
                <ul class="divide-y">
                    <li v-for="item in group.items" :key="item.id" class="relative flex flex-wrap items-center gap-4 px-5 py-3.5 hover:bg-muted/30">
                        <span :class="['absolute inset-y-0 start-0 w-1', buckets[item.bucket].bar]" aria-hidden="true"></span>
                        <time :datetime="item.due_on" class="grid w-14 shrink-0 place-items-center rounded-lg border bg-white py-1 leading-tight">
                            <span class="text-xl font-bold tabular-nums">{{ dayOf(item.due_on) }}</span>
                            <span class="text-[11px] text-muted-foreground">{{ monthOf(item.due_on) }}</span>
                        </time>
                        <div class="min-w-0 flex-1">
                            <a :href="recordUrl(item.record_type, item.id)" class="font-semibold hover:text-royal hover:underline underline-offset-4"
                                @click.left.exact.prevent="emit('open', item.id, item.record_type)">{{ item.subject }}</a>
                            <p class="mt-0.5 flex items-center gap-1.5 text-sm text-muted-foreground">
                                <component :is="item.record_type === 'circular' ? Megaphone : Send" class="size-3.5" />
                                {{ labels[item.record_type] }} <span v-if="item.registration_number" class="font-medium tabular-nums">{{ item.registration_number }}</span>
                                · <span class="tabular-nums">{{ item.due_on }}</span>
                            </p>
                        </div>
                        <span :class="['rounded-full px-2.5 py-0.5 text-xs font-semibold', buckets[item.bucket].badge]">{{ remaining(item) }}</span>
                        <template v-if="run && item.bucket !== 'done'">
                            <Button v-if="confirming !== item.id" variant="outline" size="sm" :disabled="busy" @click="confirming = item.id; closureReason = ''"><CircleCheck class="size-4" /> تم الإنجاز</Button>
                            <span v-else class="flex gap-1">
                                <Input v-if="item.record_type === 'circular'" v-model="closureReason" aria-label="سبب الإغلاق" placeholder="سبب الإغلاق" maxlength="5000" />
                                <Button size="sm" :disabled="busy || (item.record_type === 'circular' && !closureReason.trim())" @click="close(item)">تأكيد الإغلاق</Button>
                                <Button size="sm" variant="ghost" @click="confirming = null">إلغاء</Button>
                            </span>
                        </template>
                    </li>
                </ul>
            </section>
        </template>

        <!-- Calendar -->
        <section v-else class="panel overflow-hidden">
            <div class="flex items-center justify-between border-b px-4 py-3">
                <Button variant="ghost" size="icon" aria-label="الشهر السابق" @click="shiftMonth(-1)"><ChevronRight class="size-5" /></Button>
                <div class="flex items-center gap-3">
                    <h3 class="font-bold">{{ monthLabel }}</h3>
                    <Button variant="outline" size="sm" @click="month = currentMonth()">اليوم</Button>
                </div>
                <Button variant="ghost" size="icon" aria-label="الشهر التالي" @click="shiftMonth(1)"><ChevronLeft class="size-5" /></Button>
            </div>
            <div class="grid grid-cols-7 border-b bg-muted/40 text-center text-xs font-semibold text-muted-foreground">
                <span v-for="name in weekdays" :key="name" class="py-2">{{ name }}</span>
            </div>
            <div class="grid grid-cols-7">
                <div v-for="cell in cells" :key="cell.key"
                    :class="['min-h-24 border-b border-s p-1.5 text-sm [&:nth-child(7n+1)]:border-s-0', !cell.inMonth && 'bg-muted/30 text-muted-foreground/60']">
                    <span :class="['mb-1 grid size-6 place-items-center rounded-full text-xs tabular-nums', cell.today && 'bg-royal font-bold text-white']">{{ cell.day }}</span>
                    <a v-for="item in cell.items.slice(0, 3)" :key="item.id" :href="recordUrl(item.record_type, item.id)" :title="item.subject"
                        :class="['mb-0.5 block truncate rounded px-1.5 py-0.5 text-[11px] font-medium', buckets[item.bucket].badge]"
                        @click.left.exact.prevent="emit('open', item.id, item.record_type)">{{ item.subject }}</a>
                    <span v-if="cell.items.length > 3" class="text-[11px] text-muted-foreground">+{{ cell.items.length - 3 }} أخرى</span>
                </div>
            </div>
        </section>
    </div>
</template>
