<script setup>
import { computed, defineAsyncComponent, onMounted, ref } from 'vue';
import { Download, Eye, Paperclip, StickyNote, Tag } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import RecordTagPicker from '@/components/RecordTagPicker.vue';
import { fileSize, request, upload } from '@/api';
import { plainText, renderRich } from '@/rich-text';

const RichEditor = defineAsyncComponent(() => import('@/components/RichEditor.vue'));
const props = defineProps({ decisionId: { type: String, required: true }, canWrite: Boolean });
const emit = defineEmits(['changed']);
const endpoint = 'board-decisions/' + props.decisionId;
const resources = ref(null);
const tagOptions = ref([]);
const note = ref('');
const files = ref([]);
const fileInput = ref(null);
const progress = ref(null);
const error = ref('');
const busy = ref(false);
const selectedTags = computed(() => (resources.value?.tags ?? []).map(tag => tag.id));
const viewable = ['application/pdf', 'image/png', 'image/jpeg'];
const fileUrl = id => '/api/' + endpoint + '/attachments/' + id;
const noteDate = value => value.slice(0, 16).replace('T', ' ');

async function run(action) {
    busy.value = true;
    error.value = '';
    try {
        await action();
    } catch (failure) {
        error.value = failure.message;
    } finally {
        busy.value = false;
    }
}

async function refresh() {
    resources.value = await request(endpoint + '/resources');
}

onMounted(() => run(async () => {
    await refresh();
    if (props.canWrite) tagOptions.value = await request('record-tags');
}));

function saveTags(ids) {
    return run(async () => {
        await request(endpoint + '/tags', { method: 'PUT', body: JSON.stringify({ tag_ids: ids }) });
        await refresh();
        emit('changed');
    });
}

function saveNote() {
    return run(async () => {
        await request(endpoint + '/notes', { method: 'POST', body: JSON.stringify({ body: note.value }) });
        note.value = '';
        await refresh();
        emit('changed');
    });
}

function uploadFiles() {
    return run(async () => {
        const total = files.value.length;
        try {
            while (files.value.length) {
                progress.value = 0;
                const form = new FormData();
                form.append('file', files.value[0]);
                await upload(endpoint + '/attachments', form, value => progress.value = value);
                files.value = files.value.slice(1);
            }
        } finally {
            progress.value = null;
            if (fileInput.value) fileInput.value.value = '';
            await refresh();
            if (files.value.length < total) emit('changed');
        }
    });
}
</script>

<template>
    <div class="space-y-4" aria-label="مرفقات القرار وملاحظاته ووسومه">
        <p v-if="error" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800" role="alert">{{ error }}</p>
        <div v-if="resources" class="grid gap-4 lg:grid-cols-2">
            <section class="space-y-3 rounded-xl border bg-card p-5">
                <h3 class="no-rule flex items-center gap-2 font-bold"><Paperclip class="size-5 text-royal" /> المرفقات</h3>
                <ul v-if="resources.attachments.length" class="divide-y">
                    <li v-for="file in resources.attachments" :key="file.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <div class="min-w-0">
                            <p class="break-all text-sm font-medium" dir="auto">{{ file.original_name }}</p>
                            <p class="text-xs text-muted-foreground">{{ fileSize(file.byte_size) }}</p>
                        </div>
                        <div class="flex shrink-0 gap-1">
                            <Button v-if="viewable.includes(file.media_type)" as="a" :href="fileUrl(file.id) + '?inline=1'" target="_blank" rel="noopener" variant="ghost" size="icon" :aria-label="'عرض ' + file.original_name"><Eye class="size-4" /></Button>
                            <Button as="a" :href="fileUrl(file.id)" variant="ghost" size="icon" :aria-label="'تنزيل ' + file.original_name"><Download class="size-4" /></Button>
                        </div>
                    </li>
                </ul>
                <p v-else class="text-sm text-muted-foreground">لا توجد مرفقات.</p>
                <form v-if="canWrite" class="space-y-2 border-t pt-3" @submit.prevent="uploadFiles">
                    <label class="block text-sm font-medium">إضافة ملفات
                        <input ref="fileInput" type="file" multiple accept=".pdf,.png,.jpg,.jpeg,.docx,.xlsx,.pptx,.txt" :disabled="busy" @change="files = Array.from($event.target.files)" />
                    </label>
                    <p class="text-xs text-muted-foreground">PDF وصور وملفات Word وExcel وPowerPoint وملفات نصية، حتى 20 م.ب للملف.</p>
                    <p v-if="files.length" class="text-xs text-muted-foreground" dir="auto">{{ files.map(file => file.name).join('، ') }}</p>
                    <Button type="submit" variant="outline" :disabled="busy || !files.length">{{ progress === null ? 'رفع المرفقات' : 'جارٍ الرفع ' + Math.round(progress * 100) + '%' }}</Button>
                </form>
            </section>

            <section class="space-y-3 rounded-xl border bg-card p-5">
                <h3 class="no-rule flex items-center gap-2 font-bold"><Tag class="size-5 text-royal" /> الوسوم</h3>
                <RecordTagPicker v-if="canWrite" :model-value="selectedTags" :tags="tagOptions" :disabled="busy"
                    @update:model-value="saveTags" @created="tag => tagOptions.push(tag)" />
                <ul v-else-if="resources.tags.length" class="flex flex-wrap gap-2">
                    <li v-for="tag in resources.tags" :key="tag.id" class="rounded-full bg-muted px-3 py-1 text-sm">{{ tag.name }}</li>
                </ul>
                <p v-else class="text-sm text-muted-foreground">لا توجد وسوم.</p>
            </section>

            <section class="space-y-3 rounded-xl border bg-card p-5 lg:col-span-2">
                <h3 class="no-rule flex items-center gap-2 font-bold"><StickyNote class="size-5 text-royal" /> الملاحظات</h3>
                <ul v-if="resources.notes.length" class="space-y-2">
                    <li v-for="item in resources.notes" :key="item.id" class="rounded-lg border p-3">
                        <div class="flex flex-wrap gap-x-3 text-xs text-muted-foreground">
                            <span v-if="item.author">{{ item.author }}</span><bdi>{{ noteDate(item.created_at) }}</bdi>
                        </div>
                        <div class="rich-text text-sm" v-html="renderRich(item.body)" />
                    </li>
                </ul>
                <p v-else class="text-sm text-muted-foreground">لا توجد ملاحظات.</p>
                <form v-if="canWrite" class="space-y-2 border-t pt-3" @submit.prevent="saveNote">
                    <RichEditor v-model="note" variant="basic" direction="rtl" label="ملاحظة جديدة" placeholder="اكتب ملاحظة لهذا القرار" :disabled="busy" />
                    <Button type="submit" variant="outline" :disabled="busy || !plainText(note).trim()">إضافة الملاحظة</Button>
                </form>
            </section>
        </div>
        <p v-else-if="busy" class="text-sm text-muted-foreground" role="status">جارٍ تحميل ملحقات القرار…</p>
    </div>
</template>
