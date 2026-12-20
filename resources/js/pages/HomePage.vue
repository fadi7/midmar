<script setup>
import { computed, onMounted, ref } from 'vue';
import { AlarmClock, Archive, ArrowLeft, CheckCircle2, FileClock, FilePen, Inbox, Megaphone, Plus, Send } from '@lucide/vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { request } from '@/api';
import { preferenceKey, readPreference } from '@/list-preferences';
import { eventLabels, recordUrl } from '@/archive-labels';

/** The home dashboard: what needs attention today, quick actions and the latest records. */
const props = defineProps({
    me: { type: Object, default: null },
});
const emit = defineEmits(['navigate']);

// Loaded here, not through the shell's run(): the shell is still busy with its own first load.
const stats = ref(null);
const alerts = ref(null);
const awaiting = ref(null);
const activity = ref([]);
const circulars = ref([]);
const favorites = computed(() => readPreference(preferenceKey(props.me?.id, 'favorites')));
const alertsGrouped = computed(() => {
    const groups = [
        { label: 'متأخرة', matches: days => days < 0 },
        { label: 'اليوم', matches: days => days === 0 },
        { label: 'غدًا', matches: days => days === 1 },
        { label: 'خلال فترة التنبيه', matches: days => days > 1 },
    ];
    return groups.map(group => ({
        label: group.label, items: (alerts.value?.items ?? []).filter(item => group.matches(item.days_left)),
    })).filter(group => group.items.length);
});

// Work queues: what still needs someone to act on it.
const queues = [
    { key: 'draft', label: 'مسودات', query: 'type=outgoing&status=draft', more: '/records/outgoing?status=draft', empty: 'لا توجد مسودات.' },
    { key: 'submitted', label: 'بانتظار الاعتماد', query: 'status=submitted', more: '/records/outgoing?status=submitted', empty: 'لا توجد معاملات بانتظار الاعتماد.' },
    { key: 'pending_archive', label: 'وارد غير مؤرشف', query: 'type=incoming&status=pending_archive', more: '/records/incoming?status=pending_archive', empty: 'تمت أرشفة جميع الوارد.' },
    { key: 'unanswered', label: 'وارد بانتظار الرد', query: 'type=incoming&follow_up=no_reply', more: '/records/incoming?follow_up=no_reply', empty: 'لا توجد معاملات واردة بانتظار الرد.' },
    { key: 'issued', label: 'معتمد لم يُرسل', query: 'type=outgoing&status=issued', more: '/records/outgoing?status=issued', empty: 'أُرسلت جميع الكتب المعتمدة.' },
];
const work = ref({});
const tab = ref('draft');
const current = computed(() => queues.find(queue => queue.key === tab.value));
onMounted(() => {
    request('stats').then(value => { stats.value = value; }).catch(() => {});
    request('records/activity').then(value => { activity.value = value ?? []; }).catch(() => {});
    request('records?type=circular&status=sent&sort=newest').then(value => {
        circulars.value = (value?.data ?? []).filter(item => item.tracks_circular_replies).slice(0, 8);
    }).catch(() => {});
    request('alerts').then(value => { alerts.value = value; }).catch(() => {});
    for (const queue of queues) {
        request('records?' + queue.query).then(value => {
            work.value = { ...work.value, [queue.key]: { items: value?.data?.slice(0, 8) ?? [], total: value?.total ?? 0 } };
            if (queue.key === 'submitted') awaiting.value = value?.data ?? [];
        }).catch(() => { work.value = { ...work.value, [queue.key]: { items: [], total: 0 } }; });
    }
});

const go = path => emit('navigate', path);
const can = computed(() => props.me?.abilities ?? {});

const greeting = computed(() => {
    const hour = new Date().getHours();
    return hour < 12 ? 'صباح الخير' : 'مساء الخير';
});
const today = new Intl.DateTimeFormat('ar', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }).format(new Date());

const actions = [
    { path: '/records/incoming/new', label: 'وارد جديد', hint: 'قيد كتاب وصل إلى الاتحاد', icon: Inbox, tone: 'bg-sky-50 text-sky-700' },
    { path: '/records/outgoing/new', label: 'صادر جديد', hint: 'كتاب يُعتمد ويُختم ويُرسل', icon: Send, tone: 'bg-blue-50 text-royal' },
    { path: '/records/circular/new', label: 'تعميم جديد', hint: 'تعميم على الاتحادات الأعضاء', icon: Megaphone, tone: 'bg-amber-50 text-amber-700' },
];

const counters = computed(() => stats.value ? [
    { label: 'وارد بانتظار الأرشفة', value: stats.value.pending.incoming_awaiting_archive, icon: Archive, tone: 'bg-sky-50 text-sky-700', path: '/records/incoming?status=pending_archive' },
    { label: 'مسودات', value: stats.value.pending.drafts, icon: FilePen, tone: 'bg-slate-100 text-slate-700', path: '/records/outgoing?status=draft' },
    { label: 'بانتظار الاعتماد', value: stats.value.pending.drafts_awaiting_approval, icon: FileClock, tone: 'bg-orange-50 text-orange-700', path: '/records/outgoing?status=submitted' },
    { label: 'مواعيد متأخرة', value: stats.value.pending.overdue_deadlines, icon: AlarmClock, tone: 'bg-red-50 text-red-700', path: '/alerts' },
] : []);

const typeIcons = { incoming: Inbox, outgoing: Send, circular: Megaphone };
const typeWords = { incoming: 'وارد', outgoing: 'صادر', circular: 'تعميم' };
/** Each type has its own colour so they are told apart at a glance. */
const typeTones = {
    incoming: { tile: 'bg-sky-100 text-sky-700', chip: 'bg-sky-50 text-sky-700 ring-sky-200' },
    outgoing: { tile: 'bg-blue-100 text-royal', chip: 'bg-blue-50 text-royal ring-blue-200' },
    circular: { tile: 'bg-amber-100 text-amber-700', chip: 'bg-amber-50 text-amber-800 ring-amber-200' },
};
const number = item => item.registration_number ? item.registration_number + (item.number_year ? '/' + item.number_year : '') : null;
const date = item => item.received_on ?? item.document_date ?? item.draft_document_date ?? '';

function when(item) {
    if (item.days_left < 0) return 'متأخر ' + Math.abs(item.days_left) + ' يوم';
    if (item.days_left === 0) return 'اليوم';
    if (item.days_left === 1) return 'غدًا';
    return 'بعد ' + item.days_left + ' أيام';
}
</script>

<template>
    <div class="space-y-5">
        <!-- Welcome -->
        <section class="relative overflow-hidden rounded-2xl bg-navy p-6 text-white sm:p-8">
            <img src="../../images/brand/midmar-mark.svg" alt="" aria-hidden="true"
                class="pointer-events-none absolute -bottom-10 -left-6 size-56 opacity-[0.07]">
            <p class="text-sm text-sky">{{ today }}</p>
            <h2 class="no-rule mt-1 text-2xl font-bold sm:text-3xl">{{ greeting }}<template v-if="me?.name">، {{ me.name }}</template></h2>
            <p class="mt-2 max-w-xl text-sm text-white/75">مضمار: إدارة المراسلات الواردة والصادرة والتعاميم في مكان واحد.</p>
            <div v-if="can.write !== false" class="mt-5 flex flex-wrap gap-2">
                <a v-for="item in actions" :key="item.path" :href="item.path"
                    class="inline-flex items-center gap-2 rounded-lg bg-white/10 px-4 py-2 text-sm font-medium backdrop-blur transition hover:bg-white/20"
                    @click.left.exact.prevent="go(item.path)">
                    <Plus class="size-4" /> {{ item.label }}
                </a>
            </div>
        </section>

        <!-- What needs attention -->
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <template v-if="stats">
                <a v-for="item in counters" :key="item.label" :href="item.path" class="panel group flex items-center gap-3 p-4 transition hover:shadow-md"
                    @click.left.exact.prevent="go(item.path)">
                    <span class="grid size-11 place-items-center rounded-xl" :class="item.tone"><component :is="item.icon" class="size-5" /></span>
                    <span class="flex-1"><b class="block text-2xl tabular-nums">{{ item.value }}</b><small class="text-muted-foreground">{{ item.label }}</small></span>
                    <ArrowLeft class="size-4 text-muted-foreground opacity-0 transition group-hover:opacity-100" />
                </a>
            </template>
            <div v-for="n in (stats ? 0 : 4)" :key="n" class="panel h-[4.75rem] animate-pulse bg-muted/50"></div>
        </div>

        <div class="grid gap-5 xl:grid-cols-3">
            <!-- Records that need work -->
            <section class="panel xl:col-span-2">
                <div class="flex flex-wrap items-center justify-between gap-2 border-b p-4">
                    <h3 class="font-bold">مهام اليوم</h3>
                    <a :href="current.more" class="text-sm text-royal hover:underline" @click.left.exact.prevent="go(current.more)">عرض الكل</a>
                </div>
                <div class="flex gap-1 overflow-x-auto border-b px-3 pt-2" role="tablist">
                    <button v-for="queue in queues" :key="queue.key" type="button" role="tab" :aria-selected="tab === queue.key"
                        class="-mb-px flex shrink-0 items-center gap-1.5 border-b-2 px-3 py-2 text-sm transition"
                        :class="tab === queue.key ? 'border-royal font-bold text-royal' : 'border-transparent text-muted-foreground hover:text-foreground'"
                        @click="tab = queue.key">
                        {{ queue.label }}
                        <span v-if="work[queue.key]" class="rounded-full px-1.5 text-xs tabular-nums"
                            :class="work[queue.key].total ? 'bg-royal/10 text-royal' : 'bg-muted text-muted-foreground'">{{ work[queue.key].total }}</span>
                    </button>
                </div>
                <ul v-if="work[tab]?.items.length" class="divide-y">
                    <li v-for="item in work[tab].items" :key="item.id">
                        <a :href="recordUrl(item.record_type, item.id)" class="flex items-center gap-3 px-4 py-3 transition hover:bg-muted/40"
                            @click.left.exact.prevent="go(recordUrl(item.record_type, item.id))">
                            <span class="grid size-9 shrink-0 place-items-center rounded-lg" :class="typeTones[item.record_type].tile"><component :is="typeIcons[item.record_type]" class="size-4" /></span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-medium">{{ item.subject || 'بدون موضوع' }}</span>
                                <span class="mt-0.5 flex items-center gap-1.5 truncate text-xs text-muted-foreground">
                                    <span class="shrink-0 rounded px-1.5 py-px font-medium ring-1 ring-inset" :class="typeTones[item.record_type].chip">{{ typeWords[item.record_type] }}<template v-if="number(item)"> {{ number(item) }}</template></span>
                                    <span class="truncate">{{ [item.organization, date(item)].filter(Boolean).join(' · ') }}</span>
                                </span>
                            </span>
                            <StatusBadge :record="item" />
                        </a>
                    </li>
                    <li v-if="work[tab].total > work[tab].items.length" class="px-4 py-2.5 text-center">
                        <a :href="current.more" class="text-sm text-royal hover:underline" @click.left.exact.prevent="go(current.more)">و{{ work[tab].total - work[tab].items.length }} أخرى</a>
                    </li>
                </ul>
                <div v-else-if="work[tab]" class="flex flex-col items-center gap-1 p-8 text-center text-sm text-muted-foreground">
                    <CheckCircle2 class="size-8 text-emerald-500" /> {{ current.empty }}
                </div>
                <div v-else class="space-y-2 p-4"><div v-for="n in 5" :key="n" class="h-10 animate-pulse rounded-lg bg-muted/50"></div></div>
            </section>

            <div class="space-y-5">
                <!-- Awaiting approval (approvers) -->
                <section v-if="can.approve && awaiting?.length" class="panel">
                    <div class="flex items-center justify-between border-b p-4">
                        <h3 class="flex items-center gap-2 font-bold"><FileClock class="size-5 text-orange-600" /> بانتظار اعتمادك</h3>
                        <span class="rounded-full bg-orange-50 px-2 text-sm font-bold tabular-nums text-orange-700">{{ awaiting.length }}</span>
                    </div>
                    <ul class="divide-y">
                        <li v-for="item in awaiting.slice(0, 5)" :key="item.id">
                            <a :href="recordUrl(item.record_type, item.id)" class="block px-4 py-3 transition hover:bg-muted/40"
                                @click.left.exact.prevent="go(recordUrl(item.record_type, item.id))">
                                <span class="block truncate text-sm font-medium">{{ item.subject || 'بدون موضوع' }}</span>
                                <span class="mt-0.5 flex items-center gap-1.5 text-xs text-muted-foreground"><span class="rounded px-1.5 py-px font-medium ring-1 ring-inset" :class="typeTones[item.record_type].chip">{{ typeWords[item.record_type] }}</span><span v-if="item.organization" class="truncate">{{ item.organization }}</span></span>
                            </a>
                        </li>
                    </ul>
                </section>

                <!-- Deadlines -->
                <section class="panel">
                    <div class="flex items-center justify-between border-b p-4">
                        <h3 class="flex items-center gap-2 font-bold"><AlarmClock class="size-5 text-royal" /> مواعيد قريبة</h3>
                        <a href="/alerts" class="text-sm text-royal hover:underline" @click.left.exact.prevent="go('/alerts')">الكل</a>
                    </div>
                    <div v-if="alertsGrouped.length" class="divide-y">
                        <section v-for="group in alertsGrouped" :key="group.label">
                            <h4 class="px-4 pt-3 text-xs font-semibold text-muted-foreground">{{ group.label }} · {{ group.items.length }}</h4>
                            <ul>
                        <li v-for="item in group.items.slice(0, 4)" :key="item.id">
                            <a :href="recordUrl(item.record_type, item.id)" class="flex items-center gap-3 px-4 py-3 transition hover:bg-muted/40"
                                @click.left.exact.prevent="go(recordUrl(item.record_type, item.id))">
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-medium">{{ item.subject || 'بدون موضوع' }}</span>
                                    <span class="mt-0.5 inline-block rounded px-1.5 py-px text-xs font-medium ring-1 ring-inset" :class="typeTones[item.record_type].chip">{{ typeWords[item.record_type] }}<template v-if="item.registration_number"> {{ item.registration_number }}/{{ item.archive_year }}</template></span>
                                </span>
                                <span class="shrink-0 rounded-full px-2 py-0.5 text-xs font-medium" :class="item.overdue ? 'bg-red-50 text-red-700' : 'bg-amber-50 text-amber-800'">{{ when(item) }}</span>
                            </a>
                        </li>
                            </ul>
                        </section>
                    </div>
                    <div v-else-if="alerts" class="flex flex-col items-center gap-1 p-6 text-center text-sm text-muted-foreground">
                        <CheckCircle2 class="size-8 text-emerald-500" /> لا توجد مواعيد متأخرة أو قريبة.
                    </div>
                    <div v-else class="space-y-2 p-4"><div v-for="n in 3" :key="n" class="h-9 animate-pulse rounded-lg bg-muted/50"></div></div>
                </section>
            </div>
        </div>

        <div class="grid gap-5 lg:grid-cols-3">
            <section class="panel">
                <h3 class="border-b p-4 font-bold">متابعة التعاميم</h3>
                <ul v-if="circulars.length" class="divide-y">
                    <li v-for="item in circulars" :key="item.id">
                        <a :href="recordUrl('circular', item.id)" class="block p-4 hover:bg-muted/40" @click.left.exact.prevent="go(recordUrl('circular', item.id))">
                            <p class="truncate text-sm font-medium">{{ item.subject }}</p>
                            <p class="text-xs text-muted-foreground">
                                {{ item.required_recipients > 0 ? Math.round((item.required_recipients - item.pending_recipients) * 100 / item.required_recipients) + '% استجابة' : 'لا توجد ردود مطلوبة' }}
                                <template v-if="item.deadline_closed_at"> · أُغلقت المتابعة</template>
                                <template v-else-if="item.pending_recipients > 0">
                                    · بانتظار {{ item.pending_recipients }} اتحاد
                                    <span v-if="item.overdue_recipients > 0" class="text-red-700"> · متأخر {{ item.overdue_recipients }}</span>
                                </template>
                            </p>
                        </a>
                    </li>
                </ul>
                <p v-else class="p-4 text-sm text-muted-foreground">لا توجد تعاميم بقوائم متابعة.</p>
            </section>
            <section class="panel">
                <h3 class="border-b p-4 font-bold">آخر النشاطات</h3>
                <ul v-if="activity.length" class="divide-y">
                    <li v-for="item in activity" :key="item.id">
                        <a :href="recordUrl(item.record_type, item.record_id)" class="block p-4 hover:bg-muted/40" @click.left.exact.prevent="go(recordUrl(item.record_type, item.record_id))">
                            <p class="truncate text-sm font-medium">{{ eventLabels[item.event_type] ?? 'تحديث معاملة' }} · {{ item.subject }}</p>
                            <p class="text-xs text-muted-foreground">{{ item.actor }} · <bdi>{{ item.recorded_at }}</bdi></p>
                        </a>
                    </li>
                </ul>
                <p v-else class="p-4 text-sm text-muted-foreground">لا توجد نشاطات حديثة.</p>
            </section>
            <section class="panel">
                <h3 class="border-b p-4 font-bold">المفضلة</h3>
                <ul v-if="favorites.length" class="divide-y">
                    <li v-for="item in favorites" :key="item.id">
                        <a :href="recordUrl(item.type, item.id)" class="block truncate p-4 text-sm hover:bg-muted/40" @click.left.exact.prevent="go(recordUrl(item.type, item.id))">{{ item.subject }}</a>
                    </li>
                </ul>
                <p v-else class="p-4 text-sm text-muted-foreground">ثبّت المعاملات من صفحة التفاصيل لتظهر هون.</p>
            </section>
        </div>
    </div>
</template>
