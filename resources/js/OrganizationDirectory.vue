<script setup>
import { computed, ref } from 'vue';
import { Building2, ImageUp, PenLine, Plus, Search, Tag, Trash2, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { request } from '@/api';

const props = defineProps({
    items: { type: Array, default: () => [] },
    tags: { type: Array, default: () => [] },
    busy: Boolean,
    /** Optional: runs an async action with the shell's busy/error handling (needed for logo upload). */
    run: { type: Function, default: null },
    /** Reloads the directory after a logo change. */
    reload: { type: Function, default: async () => {} },
});
const emit = defineEmits(['save', 'tag', 'close']);

const query = ref('');
const tagFilter = ref(null);
const panel = ref(null); // null | 'new' | organization id
const name = ref('');
const tagIds = ref([]);
const arabFederation = ref(false);
const newTag = ref('');

const visibleItems = computed(() => props.items.filter(item => {
    const term = query.value.trim().toLocaleLowerCase();
    const matches = !term || [item.name, ...item.tags.map(tag => tag.name)].some(value => value.toLocaleLowerCase().includes(term));
    return matches && (!tagFilter.value || item.tags.some(tag => tag.id === tagFilter.value));
}));
const tagCounts = computed(() => Object.fromEntries(props.tags.map(tag => [tag.id, props.items.filter(item => item.tags.some(t => t.id === tag.id)).length])));
const edited = computed(() => props.items.find(item => item.id === panel.value) ?? null);
const initial = item => item.name.replace(/^ال/, '').charAt(0);

function open(item) {
    panel.value = item?.id ?? 'new';
    name.value = item?.name ?? '';
    tagIds.value = item?.tags.map(tag => tag.id) ?? [];
    arabFederation.value = Boolean(item?.is_arab_federation);
}

function save() {
    emit('save', { id: edited.value?.id ?? null, name: name.value.trim(), tag_ids: [...tagIds.value], is_arab_federation: arabFederation.value }, () => { panel.value = null; });
}

function toggleTag(id) {
    tagIds.value = tagIds.value.includes(id) ? tagIds.value.filter(value => value !== id) : [...tagIds.value, id];
}

function uploadLogo(event) {
    const file = event.target.files[0];
    event.target.value = '';
    if (!file || !props.run) return;
    const body = new FormData();
    body.append('logo', file);
    const id = edited.value.id;
    return props.run(async () => {
        await request('organizations/' + id + '/logo', { method: 'POST', body });
        await props.reload();
    });
}

const removeLogo = () => props.run?.(async () => {
    await request('organizations/' + edited.value.id + '/logo', { method: 'DELETE' });
    await props.reload();
});
</script>

<template>
    <div class="space-y-5">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="no-rule text-2xl font-bold">الجهات والوسوم</h2>
                <p class="mt-1 text-sm text-muted-foreground">{{ items.length }} جهة · {{ tags.length }} وسم</p>
            </div>
            <Button :disabled="busy" @click="open(null)"><Plus class="size-4" /> إضافة جهة</Button>
        </div>

        <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="space-y-4">
                <div class="relative">
                    <Search class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input v-model="query" type="search" placeholder="ابحث في الجهات والوسوم" class="h-10 bg-white pr-9" />
                </div>
                <div v-if="tags.length" class="flex flex-wrap gap-2">
                    <button type="button" :class="['rounded-full border px-3 py-1 text-sm', !tagFilter ? 'border-royal bg-royal text-white' : 'bg-white hover:border-royal']" @click="tagFilter = null">الكل</button>
                    <button v-for="tag in tags" :key="tag.id" type="button"
                        :class="['rounded-full border px-3 py-1 text-sm', tagFilter === tag.id ? 'border-royal bg-royal text-white' : 'bg-white hover:border-royal']"
                        @click="tagFilter = tagFilter === tag.id ? null : tag.id">{{ tag.name }} <span class="opacity-60">{{ tagCounts[tag.id] }}</span></button>
                </div>

                <p v-if="!visibleItems.length" class="panel p-10 text-center text-muted-foreground">لا توجد جهات مطابقة.</p>
                <div v-else class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    <button v-for="item in visibleItems" :key="item.id" type="button"
                        :class="['panel flex items-center gap-3 p-4 text-start transition hover:border-royal/50 hover:shadow-md', panel === item.id && 'ring-2 ring-royal']"
                        :disabled="busy" @click="open(item)">
                        <img v-if="item.logo_url" :src="item.logo_url" alt="" class="size-12 shrink-0 rounded-lg border bg-white object-contain p-1" loading="lazy">
                        <span v-else class="grid size-12 shrink-0 place-items-center rounded-lg bg-secondary text-lg font-bold text-royal" aria-hidden="true">{{ initial(item) }}</span>
                        <span class="min-w-0 flex-1">
                            <span class="block truncate font-semibold">{{ item.name }}</span>
                            <span v-if="item.tags.length || item.is_arab_federation" class="mt-1 flex flex-wrap gap-1">
                                <span v-if="item.is_arab_federation" class="rounded-full bg-blue-50 px-2 text-[11px] text-royal">اتحاد عربي</span>
                                <span v-for="tag in item.tags" :key="tag.id" class="rounded-full bg-muted px-2 text-[11px] text-muted-foreground">{{ tag.name }}</span>
                            </span>
                        </span>
                        <PenLine class="size-4 shrink-0 text-muted-foreground" />
                    </button>
                </div>
            </div>

            <aside class="space-y-5 lg:sticky lg:top-20 lg:self-start">
                <form v-if="panel" class="panel space-y-4 p-5" @submit.prevent="save">
                    <div class="flex items-center justify-between">
                        <h3 class="flex items-center gap-2 font-bold"><Building2 class="size-5 text-royal" /> {{ edited ? 'تعديل الجهة' : 'جهة جديدة' }}</h3>
                        <Button type="button" variant="ghost" size="icon" class="size-8" aria-label="إغلاق" @click="panel = null"><X class="size-4" /></Button>
                    </div>
                    <div v-if="edited" class="flex items-center gap-3">
                        <img v-if="edited.logo_url" :src="edited.logo_url" alt="" class="size-16 rounded-lg border bg-white object-contain p-1">
                        <span v-else class="grid size-16 place-items-center rounded-lg bg-secondary text-2xl font-bold text-royal">{{ initial(edited) }}</span>
                        <div v-if="run" class="flex flex-col gap-1">
                            <Button as="label" variant="outline" size="sm" class="!mt-0 cursor-pointer">
                                <ImageUp class="size-3.5" /> {{ edited.logo_url ? 'تغيير الشعار' : 'رفع شعار' }}
                                <input type="file" accept="image/png,image/jpeg,image/webp" class="sr-only" :disabled="busy" @change="uploadLogo">
                            </Button>
                            <Button v-if="edited.logo_url" type="button" variant="ghost" size="sm" class="text-red-700" :disabled="busy" @click="removeLogo"><Trash2 class="size-3.5" /> إزالة</Button>
                        </div>
                    </div>
                    <label class="block">اسم الجهة <input v-model="name" required maxlength="255"></label>
                    <label class="flex items-center gap-2">
                        <input v-model="arabFederation" type="checkbox" class="!m-0 !size-4 accent-royal">
                        اتحاد عربي
                    </label>
                    <div v-if="tags.length">
                        <p class="mb-2 text-sm font-medium">الوسوم</p>
                        <div class="flex flex-wrap gap-2">
                            <button v-for="tag in tags" :key="tag.id" type="button"
                                :class="['rounded-full border px-3 py-1 text-sm', tagIds.includes(tag.id) ? 'border-royal bg-blue-50 font-semibold text-royal' : 'hover:border-royal']"
                                @click="toggleTag(tag.id)">{{ tag.name }}</button>
                        </div>
                    </div>
                    <Button type="submit" class="w-full" :disabled="busy || !name.trim()">حفظ الجهة</Button>
                </form>

                <form class="panel space-y-3 p-5" @submit.prevent="emit('tag', newTag.trim(), () => newTag = '')">
                    <h3 class="flex items-center gap-2 font-bold"><Tag class="size-5 text-royal" /> وسم جديد</h3>
                    <div class="flex gap-2">
                        <input v-model="newTag" required maxlength="150" placeholder="مثال: اتحاد عضو" class="!mt-0">
                        <Button type="submit" variant="secondary" :disabled="busy || !newTag.trim()">إضافة</Button>
                    </div>
                </form>
            </aside>
        </div>
    </div>
</template>
