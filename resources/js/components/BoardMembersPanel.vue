<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { CheckCircle2, PenLine, Plus, UserMinus, UserPlus, Users, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { request } from '@/api';

const props = defineProps({ busy: Boolean, run: { type: Function, required: true } });
/** Must match ExecutiveBoardMemberController::HONORIFICS. */
const honorifics = ['الدكتور', 'الدكتورة', 'السيد', 'السيدة', 'الأستاذ', 'الأستاذة', 'المهندس', 'المهندسة', 'اللواء', 'العميد'];
const positions = ['رئيس الاتحاد', 'نائب الرئيس', 'الأمين العام', 'أمين الصندوق', 'عضو'];
const members = ref([]);
const saved = ref('');
/** The member being edited, or "new" while adding one; null when the form is closed. */
const editing = ref(null);
const draft = reactive({ honorific: 'السيد', name: '', position: 'عضو', sort_order: null });
const active = computed(() => members.value.filter(member => member.is_active));
const inactive = computed(() => members.value.filter(member => !member.is_active));

async function load() {
    members.value = (await request('board-members')).map(member => ({ ...member, is_active: Boolean(member.is_active) }));
}

onMounted(() => props.run(load));

function open(member = null) {
    saved.value = '';
    editing.value = member ? member.id : 'new';
    Object.assign(draft, member
        ? { honorific: member.honorific, name: member.name, position: member.position, sort_order: member.sort_order }
        : { honorific: 'السيد', name: '', position: 'عضو', sort_order: null });
}

function submit() {
    return props.run(async () => {
        const isNew = editing.value === 'new';
        await request(isNew ? 'board-members' : 'board-members/' + editing.value, {
            method: isNew ? 'POST' : 'PATCH',
            body: JSON.stringify(draft),
        });
        saved.value = (isNew ? 'أُضيف ' : 'حُفظت بيانات ') + draft.honorific + ' / ' + draft.name + '.';
        editing.value = null;
        await load();
    });
}

function toggle(member) {
    return props.run(async () => {
        await request('board-members/' + member.id, { method: 'PATCH', body: JSON.stringify({ is_active: !member.is_active }) });
        saved.value = (member.is_active ? 'أُوقف ' : 'أُعيد ') + member.name + '.';
        await load();
    });
}
</script>

<template>
    <div class="space-y-5">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h3 class="text-lg font-bold">أعضاء المكتب التنفيذي</h3>
                <p class="mt-1 text-sm text-muted-foreground">يُدرج الأعضاء النشطون بهذا الترتيب في كل قرار يُطرح للتصويت. تغيير الأعضاء لا يمس القرارات السابقة.</p>
            </div>
            <Button v-if="editing !== 'new'" :disabled="busy" @click="open()"><Plus class="size-4" /> إضافة عضو</Button>
        </div>

        <p v-if="saved" role="status" class="flex items-center gap-2 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
            <CheckCircle2 class="size-4 shrink-0" /> {{ saved }}
        </p>

        <form v-if="editing" class="panel space-y-4 p-5 sm:p-6" @submit.prevent="submit">
            <div class="flex items-center justify-between">
                <h3 class="flex items-center gap-2 font-bold">
                    <component :is="editing === 'new' ? UserPlus : PenLine" class="size-5 text-royal" /> {{ editing === 'new' ? 'عضو جديد' : 'تعديل بيانات العضو' }}
                </h3>
                <Button type="button" variant="ghost" size="icon" aria-label="إغلاق" @click="editing = null"><X class="size-4" /></Button>
            </div>
            <div class="grid gap-4 sm:grid-cols-[9rem_minmax(0,1fr)] lg:grid-cols-[9rem_minmax(0,2fr)_minmax(0,1.3fr)_7rem]">
                <label class="block">اللقب
                    <select v-model="draft.honorific" required><option v-for="title in honorifics" :key="title">{{ title }}</option></select>
                </label>
                <label class="block">الاسم الكامل <span class="text-brand-red">*</span>
                    <input v-model="draft.name" required maxlength="160" placeholder="مثال: عضو مثال 3">
                </label>
                <label class="block">المنصب <span class="text-brand-red">*</span>
                    <input v-model="draft.position" required maxlength="80" list="board-positions">
                </label>
                <label class="block">الترتيب
                    <input v-model.number="draft.sort_order" type="number" min="0" max="999" placeholder="تلقائي" dir="ltr">
                </label>
            </div>
            <datalist id="board-positions"><option v-for="position in positions" :key="position" :value="position" /></datalist>
            <div class="flex justify-end gap-2">
                <Button type="button" variant="outline" :disabled="busy" @click="editing = null">إلغاء</Button>
                <Button type="submit" class="min-w-28" :disabled="busy">{{ editing === 'new' ? 'إضافة' : 'حفظ' }}</Button>
            </div>
        </form>

        <section class="panel">
            <table v-if="members.length" class="w-full text-sm">
                <thead class="border-b bg-muted/50 text-xs text-muted-foreground">
                    <tr><th class="w-14">#</th><th>العضو</th><th>المنصب</th><th class="w-44"><span class="sr-only">إجراءات</span></th></tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="member in [...active, ...inactive]" :key="member.id" :class="{ 'bg-muted/30 text-muted-foreground': !member.is_active }">
                        <td class="tabular-nums text-muted-foreground">{{ member.sort_order }}</td>
                        <td>
                            <span class="font-semibold">{{ member.honorific }} / {{ member.name }}</span>
                            <span v-if="!member.is_active" class="ms-2 rounded-full bg-muted px-2 py-0.5 text-xs">موقوف</span>
                        </td>
                        <td>{{ member.position }}</td>
                        <td>
                            <div class="flex justify-end gap-1">
                                <Button size="sm" variant="ghost" :disabled="busy" @click="open(member)"><PenLine class="size-4" /> تعديل</Button>
                                <Button size="sm" variant="ghost" :disabled="busy" @click="toggle(member)">
                                    <component :is="member.is_active ? UserMinus : UserPlus" class="size-4" /> {{ member.is_active ? 'إيقاف' : 'إعادة' }}
                                </Button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
            <div v-else-if="!busy" class="grid place-items-center gap-3 px-6 py-14 text-center">
                <span class="grid size-12 place-items-center rounded-full bg-blue-50 text-royal"><Users class="size-6" /></span>
                <p class="text-muted-foreground">لم يُضف أي عضو بعد. أضف أعضاء المكتب قبل طرح أول قرار للتصويت.</p>
            </div>
        </section>
    </div>
</template>
