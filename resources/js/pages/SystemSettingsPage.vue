<script setup>
import { onMounted, ref } from 'vue';
import { CheckCircle2, Hash, Inbox, Megaphone, Send, Users } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { request } from '@/api';
import BoardMembersPanel from '@/components/BoardMembersPanel.vue';

const props = defineProps({ busy: Boolean, run: { type: Function, required: true } });
/** Settings are split into tabs; ?tab=board opens the executive board directly. */
const tabs = [{ key: 'counters', label: 'عدادات الترقيم', icon: Hash }, { key: 'board', label: 'أعضاء المكتب التنفيذي', icon: Users }];
const tab = ref(new URLSearchParams(window.location.search).get('tab') === 'board' ? 'board' : 'counters');
const year = ref('');
const settings = ref(null);
const saved = ref('');
const labels = { incoming: 'الوارد', outgoing: 'الصادر', circular: 'التعاميم', board_decision: 'قرارات المكتب التنفيذي' };

const counterStyles = {
    incoming: { icon: Inbox, tone: 'bg-sky-100 text-sky-800' },
    outgoing: { icon: Send, tone: 'bg-blue-100 text-blue-800' },
    circular: { icon: Megaphone, tone: 'bg-amber-100 text-amber-900' },
    board_decision: { icon: Users, tone: 'bg-indigo-100 text-indigo-900' },
};

async function load(yearValue) {
    settings.value = await request('system-settings' + (yearValue ? '?year=' + yearValue : ''));
    settings.value.counters.forEach(counter => { counter.savedNumber = counter.next_number; });
    year.value = settings.value.year;
}

onMounted(() => props.run(() => load()));

function changeYear() {
    saved.value = '';
    return props.run(() => load(year.value));
}

function save(counter) {
    saved.value = '';
    return props.run(async () => {
        const selectedYear = settings.value.year;
        await request('system-settings', { method: 'PATCH',
            body: JSON.stringify({ year: selectedYear, type: counter.type, next_number: counter.next_number }) });
        await load(selectedYear);
        saved.value = 'تم ضبط عداد ' + labels[counter.type] + ' لعام ' + selectedYear + '.';
    });
}
</script>

<template>
    <div class="space-y-5">
        <div>
            <h2 class="no-rule text-2xl font-bold">إعدادات النظام</h2>
            <div class="tabs mt-4" role="tablist" aria-label="أقسام الإعدادات">
                <button v-for="item in tabs" :key="item.key" type="button" role="tab" :aria-selected="tab === item.key" @click="tab = item.key">
                    <component :is="item.icon" class="size-4" /> {{ item.label }}
                </button>
            </div>
        </div>

        <BoardMembersPanel v-if="tab === 'board'" :busy="busy" :run="run" />

        <div v-else class="space-y-5">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h3 class="text-lg font-bold">عدادات الترقيم</h3>
                <p class="mt-1 text-sm text-muted-foreground">الرقم الذي ستأخذه المعاملة القادمة من كل نوع في السنة المختارة.</p>
            </div>
            <label class="flex items-center gap-2 text-sm">السنة
                <select v-model.number="year" class="mt-0! w-28!" :disabled="busy || !settings" @change="changeYear">
                    <option v-for="option in settings?.years" :key="option" :value="option">{{ option }}</option>
                </select>
            </label>
        </div>

        <p v-if="saved" role="status" class="flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
            <CheckCircle2 class="size-4 shrink-0" /> {{ saved }}
        </p>
        <p v-if="!settings && busy" role="status" class="text-sm text-muted-foreground">جارٍ تحميل العدادات…</p>

        <div v-if="settings" class="grid gap-4 lg:grid-cols-3">
            <form v-for="counter in settings.counters" :key="counter.type" class="panel flex flex-col" @submit.prevent="save(counter)">
                <div class="flex items-center gap-3 border-b px-5 py-4">
                    <span class="grid size-9 shrink-0 place-items-center rounded-lg" :class="counterStyles[counter.type].tone">
                        <component :is="counterStyles[counter.type].icon" class="size-4" />
                    </span>
                    <h3 class="font-bold">{{ labels[counter.type] }}</h3>
                </div>

                <div class="px-5 pt-5">
                    <p class="text-xs text-muted-foreground">المعاملة القادمة</p>
                    <p class="stamp" dir="ltr"><span>{{ settings.year }}/</span>{{ counter.savedNumber }}</p>
                    <p class="mt-2 text-xs text-muted-foreground">
                        <template v-if="counter.minimum > 1">آخر رقم مستخدم <bdi class="tabular-nums">{{ counter.minimum - 1 }}</bdi>، فأقل رقم يمكن ضبطه <bdi class="tabular-nums">{{ counter.minimum }}</bdi>.</template>
                        <template v-else>لم يُستخدم أي رقم في هذه السنة بعد.</template>
                    </p>
                </div>

                <div class="mt-auto flex items-end gap-2 p-5">
                    <label class="flex-1 text-sm font-medium">ضبط الرقم القادم
                        <input v-model.number="counter.next_number" dir="ltr" type="number" :min="counter.minimum" :max="counter.type === 'board_decision' ? 9999 : 4294967295" required
                            class="tabular-nums" :disabled="busy">
                    </label>
                    <Button type="submit" class="h-[2.6rem]" :disabled="busy || counter.next_number === counter.savedNumber">حفظ</Button>
                </div>
            </form>
        </div>
        </div>
    </div>
</template>

<style scoped>
@reference "../../css/app.css";
.tabs { @apply flex gap-1 border-b; }
.tabs button { @apply -mb-px inline-flex items-center gap-2 border-b-2 border-transparent px-4 py-2.5 text-sm font-semibold text-muted-foreground transition-colors hover:text-navy; }
.tabs button[aria-selected="true"] { @apply border-royal text-navy; }
.stamp { @apply mt-1 text-start text-4xl font-bold tabular-nums text-navy; }
.stamp span { @apply text-2xl font-semibold text-muted-foreground; }
</style>
