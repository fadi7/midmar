<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { ImageUp, PenLine, Plus, Search, Trash2, UserRound, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { request } from '@/api';

const props = defineProps({
    busy: Boolean,
    /** Runs an async action with the shell's busy/error handling. */
    run: { type: Function, required: true },
});

const signers = ref([]);
const query = ref('');
const showInactive = ref(false);
const editing = ref(null); // signer id, 'new', or null
const form = reactive({ name: '', title: '' });

const visible = computed(() => signers.value.filter(item => (showInactive.value || item.active)
    && (!query.value.trim() || (item.name + ' ' + item.title).includes(query.value.trim()))));
const inactiveCount = computed(() => signers.value.filter(item => !item.active).length);

const load = async () => { signers.value = await request('signers') ?? []; };
onMounted(() => props.run(load));

function startEdit(item) {
    editing.value = item?.id ?? 'new';
    form.name = item?.name ?? '';
    form.title = item?.title ?? '';
}

const save = () => props.run(async () => {
    const body = JSON.stringify({ name: form.name.trim(), title: form.title.trim() });
    if (editing.value === 'new') await request('signers', { method: 'POST', body });
    else await request('signers/' + editing.value, { method: 'PATCH', body });
    editing.value = null;
    await load();
});

const toggle = item => props.run(async () => {
    await request('signers/' + item.id, { method: 'PATCH', body: JSON.stringify({ active: !item.active }) });
    await load();
});

function uploadSignature(item, event) {
    const file = event.target.files[0];
    event.target.value = '';
    if (!file) return;
    const body = new FormData();
    body.append('signature', file);
    return props.run(async () => {
        await request('signers/' + item.id + '/signature', { method: 'POST', body });
        await load();
    });
}

const removeSignature = item => props.run(async () => {
    await request('signers/' + item.id + '/signature', { method: 'DELETE' });
    await load();
});
</script>

<template>
    <div class="space-y-5">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="no-rule text-2xl font-bold">الموقعين</h2>
                <p class="mt-1 text-sm text-muted-foreground">{{ signers.filter(item => item.active).length }} مفعل<template v-if="inactiveCount"> · {{ inactiveCount }} موقوف</template></p>
            </div>
            <Button :disabled="busy" @click="startEdit(null)"><Plus class="size-4" /> إضافة موقع</Button>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <div class="relative min-w-64 flex-1">
                <Search class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground" />
                <Input v-model="query" placeholder="ابحث بالاسم أو الصفة" class="h-10 bg-white pr-9" />
            </div>
            <label v-if="inactiveCount" class="!mt-0 flex items-center gap-2 text-sm">
                <input v-model="showInactive" type="checkbox" class="!m-0 !w-auto"> إظهار الموقوفين
            </label>
        </div>

        <form v-if="editing === 'new'" class="panel grid gap-3 p-5 sm:grid-cols-[1fr_1fr_auto]" @submit.prevent="save">
            <label>اسم الموقع <input v-model="form.name" required maxlength="180" autofocus></label>
            <label>الصفة <input v-model="form.title" required maxlength="180" placeholder="مثال: الأمين العام"></label>
            <div class="flex items-end gap-2">
                <Button type="submit" :disabled="busy || !form.name.trim() || !form.title.trim()">حفظ</Button>
                <Button type="button" variant="ghost" size="icon" aria-label="إلغاء" @click="editing = null"><X class="size-4" /></Button>
            </div>
        </form>

        <p v-if="!visible.length" class="panel p-10 text-center text-muted-foreground">{{ busy ? 'جارٍ التحميل…' : 'لا يوجد موقعون مطابقون.' }}</p>
        <div v-else class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <article v-for="item in visible" :key="item.id" :class="['panel flex flex-col overflow-hidden', !item.active && 'opacity-60']">
                <div class="grid h-28 place-items-center border-b bg-[repeating-linear-gradient(45deg,transparent,transparent_8px,rgb(0_0_0/.025)_8px,rgb(0_0_0/.025)_16px)]">
                    <img v-if="item.signature_url" :src="item.signature_url" alt="صورة التوقيع" class="max-h-24 max-w-[85%] object-contain">
                    <span v-else class="flex flex-col items-center gap-1 text-xs text-muted-foreground"><PenLine class="size-5" /> لم تُرفع صورة توقيع</span>
                </div>
                <form v-if="editing === item.id" class="space-y-3 p-4" @submit.prevent="save">
                    <label>الاسم <input v-model="form.name" required maxlength="180"></label>
                    <label>الصفة <input v-model="form.title" required maxlength="180"></label>
                    <div class="flex gap-2">
                        <Button type="submit" size="sm" :disabled="busy || !form.name.trim() || !form.title.trim()">حفظ</Button>
                        <Button type="button" size="sm" variant="outline" @click="editing = null">إلغاء</Button>
                    </div>
                </form>
                <div v-else class="flex flex-1 items-start gap-3 p-4">
                    <span class="grid size-10 shrink-0 place-items-center rounded-full bg-secondary text-royal"><UserRound class="size-5" /></span>
                    <div class="min-w-0 flex-1">
                        <p class="font-bold">{{ item.name }}</p>
                        <p class="text-sm text-muted-foreground">{{ item.title }}</p>
                    </div>
                    <span :class="['rounded-full px-2 py-0.5 text-xs', item.active ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600']">{{ item.active ? 'مفعل' : 'موقوف' }}</span>
                </div>
                <div v-if="editing !== item.id" class="flex flex-wrap gap-1 border-t px-3 py-2">
                    <Button variant="ghost" size="sm" :disabled="busy" @click="startEdit(item)"><PenLine class="size-3.5" /> تعديل</Button>
                    <Button as="label" variant="ghost" size="sm" class="!mt-0 cursor-pointer">
                        <ImageUp class="size-3.5" /> {{ item.signature_url ? 'تغيير التوقيع' : 'رفع توقيع' }}
                        <input type="file" accept="image/png,image/jpeg" class="sr-only" :disabled="busy" @change="uploadSignature(item, $event)">
                    </Button>
                    <Button v-if="item.signature_url" variant="ghost" size="sm" class="text-red-700" :disabled="busy" @click="removeSignature(item)"><Trash2 class="size-3.5" /></Button>
                    <Button variant="ghost" size="sm" class="ms-auto" :disabled="busy" @click="toggle(item)">{{ item.active ? 'إيقاف' : 'تفعيل' }}</Button>
                </div>
            </article>
        </div>
    </div>
</template>
