<script setup>
import { computed, onMounted, ref } from 'vue';
import { AlarmClock, Archive, Building2, FileClock, FilePen, Inbox, Megaphone, Send, Timer } from '@lucide/vue';
import { request } from '@/api';

const props = defineProps({
    busy: Boolean,
    run: { type: Function, required: true },
});
const emit = defineEmits(['navigate']);

const stats = ref(null);
onMounted(() => props.run(async () => {
    stats.value = await request('stats');
}));

const series = [
    { key: 'incoming', label: 'وارد', color: 'bg-sky-500', icon: Inbox },
    { key: 'outgoing', label: 'صادر', color: 'bg-royal', icon: Send },
    { key: 'circular', label: 'تعاميم', color: 'bg-amber-500', icon: Megaphone },
];
const monthNames = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
const monthLabel = month => monthNames[Number(month.slice(5, 7)) - 1];

const monthly = computed(() => stats.value?.monthly ?? []);
const peak = computed(() => Math.max(1, ...monthly.value.map(month => month.incoming + month.outgoing + month.circular)));
const totals = computed(() => Object.fromEntries(series.map(item => [item.key, monthly.value.reduce((sum, month) => sum + month[item.key], 0)])));
const topPeak = computed(() => Math.max(1, ...(stats.value?.top_organizations ?? []).map(item => item.total)));

const rate = computed(() => stats.value?.reply_within_deadline?.rate);
const federations = computed(() => stats.value?.federation_responses ?? []);
const pending = computed(() => stats.value ? [
    { label: 'وارد بانتظار الأرشفة', value: stats.value.pending.incoming_awaiting_archive, icon: Archive, tone: 'text-sky-700 bg-sky-50', path: '/records/incoming?status=pending_archive' },
    { label: 'مسودات', value: stats.value.pending.drafts, icon: FilePen, tone: 'text-slate-700 bg-slate-100', path: '/records/outgoing?status=draft' },
    { label: 'بانتظار الاعتماد', value: stats.value.pending.drafts_awaiting_approval, icon: FileClock, tone: 'text-amber-700 bg-amber-50', path: '/records/outgoing?status=submitted' },
    { label: 'مواعيد متأخرة', value: stats.value.pending.overdue_deadlines, icon: AlarmClock, tone: 'text-red-700 bg-red-50', path: '/alerts' },
] : []);
</script>

<template>
    <div class="space-y-5">
        <div>
            <h2 class="no-rule text-2xl font-bold">الإحصائيات</h2>
            <p class="mt-1 text-sm text-muted-foreground">آخر 12 شهرًا<template v-if="stats"> · حتى {{ stats.generated_on }}</template></p>
        </div>

        <template v-if="stats">
            <!-- What needs attention -->
            <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <a v-for="item in pending" :key="item.label" :href="item.path" class="panel flex items-center gap-3 p-4 transition hover:shadow-md"
                    @click.left.exact.prevent="emit('navigate', item.path)">
                    <span class="grid size-11 place-items-center rounded-xl" :class="item.tone"><component :is="item.icon" class="size-5" /></span>
                    <span><b class="block text-2xl tabular-nums">{{ item.value }}</b><small class="text-muted-foreground">{{ item.label }}</small></span>
                </a>
            </div>

            <div class="grid gap-5 xl:grid-cols-3">
                <!-- Monthly volume -->
                <section class="panel p-5 xl:col-span-2">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <h3 class="font-bold">الحركة الشهرية</h3>
                        <div class="flex flex-wrap gap-3 text-sm">
                            <span v-for="item in series" :key="item.key" class="flex items-center gap-1.5">
                                <i class="size-2.5 rounded-sm" :class="item.color"></i>{{ item.label }} <b class="tabular-nums">{{ totals[item.key] }}</b>
                            </span>
                        </div>
                    </div>
                    <div class="flex h-56 items-end gap-1.5 sm:gap-2.5" role="img" :aria-label="'الحركة الشهرية: ' + monthly.map(m => monthLabel(m.month) + ' ' + (m.incoming + m.outgoing + m.circular)).join('، ')">
                        <div v-for="month in monthly" :key="month.month" class="group flex h-full flex-1 flex-col items-center justify-end gap-1">
                            <span class="text-[0.7rem] tabular-nums text-muted-foreground opacity-0 transition group-hover:opacity-100">{{ month.incoming + month.outgoing + month.circular }}</span>
                            <div class="flex w-full max-w-9 flex-col-reverse overflow-hidden rounded-t-md bg-muted/40"
                                :style="{ height: ((month.incoming + month.outgoing + month.circular) / peak * 100) + '%', minHeight: '3px' }"
                                :title="series.map(item => item.label + ': ' + month[item.key]).join(' · ')">
                                <div v-for="item in series" :key="item.key" :class="item.color" :style="{ flexGrow: month[item.key] }"></div>
                            </div>
                            <span class="text-[0.7rem] text-muted-foreground">{{ monthLabel(month.month) }}</span>
                        </div>
                    </div>
                </section>

                <!-- Replies within deadline -->
                <section class="panel flex flex-col p-5">
                    <h3 class="mb-4 flex items-center gap-2 font-bold"><Timer class="size-5 text-royal" /> الرد ضمن المهلة</h3>
                    <div class="grid flex-1 place-items-center gap-3 text-center">
                        <div class="relative size-36">
                            <svg viewBox="0 0 36 36" class="size-full -rotate-90">
                                <circle cx="18" cy="18" r="15.9" fill="none" stroke-width="3.2" class="stroke-muted" />
                                <circle cx="18" cy="18" r="15.9" fill="none" stroke-width="3.2" stroke-linecap="round" class="stroke-emerald-500"
                                    :stroke-dasharray="((rate ?? 0) * 100) + ' 100'" pathLength="100" />
                            </svg>
                            <b class="absolute inset-0 grid place-items-center text-3xl tabular-nums">{{ rate === null ? '—' : Math.round(rate * 100) + '%' }}</b>
                        </div>
                        <p class="text-sm text-muted-foreground">
                            <template v-if="stats.reply_within_deadline.considered">{{ stats.reply_within_deadline.on_time }} من {{ stats.reply_within_deadline.considered }} كتابًا رُد عليها أو أُنجزت في موعدها</template>
                            <template v-else>لا توجد مهل منتهية بعدُ لاحتساب النسبة.</template>
                        </p>
                    </div>
                </section>
            </div>

            <section class="panel p-5">
                <h3 class="mb-4 flex items-center gap-2 font-bold"><Megaphone class="size-5 text-royal" /> استجابة الاتحادات للتعاميم</h3>
                <p v-if="!federations.length" class="text-sm text-muted-foreground">لا توجد تعاميم بمتابعة اتحادات في الفترة المعروضة.</p>
                <div v-else class="overflow-x-auto">
                    <table class="w-full min-w-[42rem] text-start text-sm">
                        <thead class="bg-muted/60">
                            <tr>
                                <th scope="col" class="p-2.5 text-start">الاتحاد</th>
                                <th scope="col" class="p-2.5">مطلوب</th>
                                <th scope="col" class="p-2.5">رد</th>
                                <th scope="col" class="p-2.5">بانتظار الرد</th>
                                <th scope="col" class="p-2.5">منها متأخر</th>
                                <th scope="col" class="p-2.5">معفى</th>
                                <th scope="col" class="p-2.5">مغلق بلا رد</th>
                                <th scope="col" class="p-2.5">نسبة الاستجابة</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="item in federations" :key="item.organization_id" class="text-center tabular-nums">
                                <th scope="row" class="p-2.5 text-start font-medium">{{ item.organization_name }}</th>
                                <td class="p-2.5">{{ item.required }}</td>
                                <td class="p-2.5 text-emerald-800">{{ item.replied }}</td>
                                <td class="p-2.5">{{ item.pending }}</td>
                                <td class="p-2.5" :class="{ 'font-semibold text-red-700': item.overdue }">{{ item.overdue }}</td>
                                <td class="p-2.5">{{ item.exempt }}</td>
                                <td class="p-2.5">{{ item.closed_without_reply }}</td>
                                <td class="p-2.5 font-semibold">{{ item.rate === null ? '—' : Math.round(item.rate * 100) + '%' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- Top organizations -->
            <section class="panel p-5">
                <h3 class="mb-4 flex items-center gap-2 font-bold"><Building2 class="size-5 text-royal" /> أكثر الجهات مراسلة</h3>
                <p v-if="!stats.top_organizations.length" class="text-sm text-muted-foreground">لا توجد مراسلات مرتبطة بجهات بعد.</p>
                <ol v-else class="space-y-3">
                    <li v-for="(item, index) in stats.top_organizations" :key="item.id" class="flex items-center gap-3">
                        <span class="w-5 text-center text-sm font-bold text-muted-foreground tabular-nums">{{ index + 1 }}</span>
                        <img v-if="item.logo_url" :src="item.logo_url" alt="" class="size-9 shrink-0 rounded-lg border bg-white object-contain p-0.5">
                        <span v-else class="grid size-9 shrink-0 place-items-center rounded-lg bg-muted text-sm font-bold">{{ item.name.charAt(0) }}</span>
                        <div class="min-w-0 flex-1">
                            <div class="flex items-baseline justify-between gap-2">
                                <span class="truncate font-medium">{{ item.name }}</span>
                                <b class="tabular-nums">{{ item.total }}</b>
                            </div>
                            <div class="mt-1 flex h-2 overflow-hidden rounded-full bg-muted" :style="{ width: (item.total / topPeak * 100) + '%' }"
                                :title="series.map(s => s.label + ': ' + item[s.key]).join(' · ')">
                                <div v-for="s in series" :key="s.key" :class="s.color" :style="{ flexGrow: item[s.key] }"></div>
                            </div>
                        </div>
                    </li>
                </ol>
            </section>
        </template>
        <div v-else class="grid gap-3 sm:grid-cols-4">
            <div v-for="n in 4" :key="n" class="panel h-20 animate-pulse bg-muted/50"></div>
        </div>
    </div>
</template>
