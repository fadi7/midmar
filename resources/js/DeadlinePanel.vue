<script setup>
import { computed, reactive, ref } from 'vue';
import { CalendarClock } from '@lucide/vue';
import { Button } from '@/components/ui/button';

const props = defineProps({ date: String, description: String, extensions: Array, editable: Boolean, busy: Boolean, deadlineStatus: Object });
const emit = defineEmits(['extend']);
const draft = reactive({ new_due_on: '', reason: '', reference_text: '' });
const extending = ref(false);

const displayedDate = computed(() => props.deadlineStatus?.due_on ?? props.date);
const tones = {
    closed: 'bg-emerald-50 text-emerald-800',
    complete: 'bg-emerald-50 text-emerald-800',
    overdue: 'bg-red-50 text-red-800',
    soon: 'bg-amber-50 text-amber-800',
};
const tone = computed(() => tones[props.deadlineStatus?.status] ?? 'bg-blue-50 text-royal');
const remaining = computed(() => {
    if (!props.deadlineStatus) return '';
    if (props.deadlineStatus.status === 'closed') return 'أغلقت المتابعة';
    if (props.deadlineStatus.status === 'complete') return 'اكتملت الردود';
    const days = props.deadlineStatus.days_left;
    if (days === 0) return 'تنتهي اليوم';
    if (days < 0) return 'متأخرة ' + -days + ' يوم';
    return days === 1 ? 'باقي يوم واحد' : 'باقي ' + days + ' يوم';
});

function submit() {
    emit('extend', { ...draft }, () => {
        Object.assign(draft, { new_due_on: '', reason: '', reference_text: '' });
        extending.value = false;
    });
}
</script>

<template>
    <section class="space-y-4">
        <h3 class="flex items-center gap-2 font-bold"><CalendarClock class="size-5 text-royal" /> المهلة</h3>
        <div :class="['rounded-lg p-3', tone]">
            <p class="text-xs opacity-80">{{ date && date !== displayedDate ? 'موعد المتابعة' : 'آخر موعد' }}</p>
            <p class="flex items-baseline justify-between gap-2">
                <time :datetime="displayedDate" class="text-lg font-bold tabular-nums">{{ displayedDate }}</time>
                <span v-if="remaining" class="text-sm font-semibold">{{ remaining }}</span>
            </p>
            <p v-if="date && date !== displayedDate" class="mt-1 text-sm">المهلة العامة <time :datetime="date">{{ date }}</time></p>
            <p v-if="description" class="mt-1 text-sm">{{ description }}</p>
        </div>
        <ol v-if="extensions?.length" class="space-y-3 border-s-2 ps-3">
            <li v-for="item in extensions" :key="item.id ?? item.created_at" class="text-sm">
                <p class="font-semibold">مُددت من <span class="tabular-nums">{{ item.previous_due_on }}</span> إلى <span class="tabular-nums">{{ item.new_due_on }}</span></p>
                <p class="whitespace-pre-wrap text-muted-foreground">{{ item.reason }}</p>
                <p v-if="item.reference_text" class="text-xs text-muted-foreground">المرجع {{ item.reference_text }}</p>
            </li>
        </ol>
        <template v-if="editable">
            <Button v-if="!extending" variant="outline" size="sm" class="w-full" :disabled="busy" @click="extending = true">تمديد المهلة</Button>
            <form v-else class="space-y-3 rounded-lg border p-3" @submit.prevent="submit">
                <label class="block">الموعد الجديد <input v-model="draft.new_due_on" type="date" :min="date" required></label>
                <label class="block">مرجع التمديد <input v-model="draft.reference_text" maxlength="255" placeholder="اختياري"></label>
                <label class="block">سبب التمديد <textarea v-model="draft.reason" rows="2" required maxlength="5000"></textarea></label>
                <p v-if="draft.new_due_on && draft.new_due_on <= date" class="text-sm text-red-800">اختر تاريخًا بعد الموعد الحالي.</p>
                <div class="flex gap-2">
                    <Button type="submit" size="sm" :disabled="busy || draft.new_due_on <= date || !draft.reason.trim()">حفظ التمديد</Button>
                    <Button type="button" size="sm" variant="ghost" @click="extending = false">إلغاء</Button>
                </div>
            </form>
        </template>
    </section>
</template>
