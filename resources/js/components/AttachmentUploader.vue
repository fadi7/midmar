<script setup>
import { computed, onUnmounted, ref } from 'vue';
import { CheckCircle2, CircleAlert, Eye, FileImage, FileText, LoaderCircle, Upload, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { fileSize } from '@/api';

/**
 * A drop zone with a queue of files: shows each file's details and lets the user pick which one is the main file.
 * With `uploader` it uploads the queue itself; without it, the parent reads the queue through v-model.
 */
const props = defineProps({
    /** Whether the record already has a main file (then every new file is supplementary). */
    hasMain: Boolean,
    busy: Boolean,
    /** async (file, role, onProgress) => void. Omit to only collect files. */
    uploader: { type: Function, default: null },
    compact: Boolean,
});
const emit = defineEmits(['done']);
const queue = defineModel({ type: Array, default: () => [] });

const accept = '.pdf,.png,.jpg,.jpeg';
const types = { 'application/pdf': 'PDF', 'image/png': 'PNG', 'image/jpeg': 'JPG' };
const maxBytes = 20 * 1048576;
const dragging = ref(false);
const uploading = ref(false);
const input = ref(null);

function typeOf(file) {
    if (types[file.type]) return file.type;
    const ext = file.name.split('.').pop().toLowerCase();
    return { pdf: 'application/pdf', png: 'image/png', jpg: 'image/jpeg', jpeg: 'image/jpeg' }[ext] ?? null;
}

function add(files) {
    for (const file of files) {
        const type = typeOf(file);
        const problem = !type ? 'نوع غير مدعوم (PDF أو صورة فقط)' : file.size > maxBytes ? 'أكبر من 20 م.ب' : '';
        queue.value = [...queue.value, {
            id: crypto.randomUUID(), file, type, url: problem ? '' : URL.createObjectURL(file),
            role: 'supplementary', status: problem ? 'invalid' : 'ready', progress: 0, error: problem,
        }];
    }
    if (!props.hasMain && !queue.value.some(item => item.role === 'main')) {
        const first = queue.value.find(item => item.status === 'ready' && item.type === 'application/pdf');
        if (first) first.role = 'main';
    }
    if (input.value) input.value.value = '';
}

function remove(item) {
    if (item.url) URL.revokeObjectURL(item.url);
    queue.value = queue.value.filter(entry => entry.id !== item.id);
}

function makeMain(item) {
    for (const entry of queue.value) entry.role = entry.id === item.id ? 'main' : 'supplementary';
}

const pending = computed(() => queue.value.filter(item => item.status === 'ready' || item.status === 'failed'));

async function uploadAll() {
    uploading.value = true;
    for (const item of [...pending.value].sort((a, b) => (a.role === 'main' ? -1 : 0) - (b.role === 'main' ? -1 : 0))) {
        item.status = 'uploading';
        item.error = '';
        try {
            await props.uploader(item.file, item.role, value => item.progress = value);
            item.status = 'done';
            item.progress = 1;
        } catch (failure) {
            item.status = 'failed';
            item.error = failure.message;
        }
    }
    uploading.value = false;
    if (queue.value.every(item => item.status === 'done')) {
        queue.value.forEach(item => item.url && URL.revokeObjectURL(item.url));
        queue.value = [];
    }
    emit('done');
}

const formatDate = time => new Date(time).toLocaleDateString('ar', { year: 'numeric', month: 'short', day: 'numeric' });
onUnmounted(() => queue.value.forEach(item => item.url && URL.revokeObjectURL(item.url)));
</script>

<template>
    <div class="space-y-3">
        <label
            :class="['!mt-0 flex cursor-pointer flex-col items-center gap-1.5 rounded-xl border-2 border-dashed text-center transition',
                compact ? 'px-4 py-5' : 'px-4 py-8',
                dragging ? 'border-royal bg-blue-50' : 'border-border hover:border-royal/60 hover:bg-muted/50']"
            @dragover.prevent="dragging = true" @dragleave="dragging = false" @drop.prevent="dragging = false; add($event.dataTransfer.files)">
            <span class="grid size-11 place-items-center rounded-full bg-blue-50 text-royal"><Upload class="size-5" /></span>
            <span class="text-sm font-semibold">اسحب الملفات هنا أو <span class="text-royal underline underline-offset-4">اختر من جهازك</span></span>
            <span class="text-xs text-muted-foreground">PDF أو صور (PNG، JPG) · حتى 20 م.ب للملف · يمكن اختيار أكثر من ملف</span>
            <input ref="input" type="file" multiple :accept="accept" class="sr-only" @change="add($event.target.files)">
        </label>

        <ul v-if="queue.length" class="space-y-2">
            <li v-for="item in queue" :key="item.id"
                :class="['relative overflow-hidden rounded-lg border bg-white p-3', item.status === 'invalid' || item.status === 'failed' ? 'border-red-200 bg-red-50/50' : '']">
                <div class="flex items-center gap-3">
                    <img v-if="item.url && item.type !== 'application/pdf'" :src="item.url" alt="" class="size-11 shrink-0 rounded-md border object-cover">
                    <span v-else :class="['grid size-11 shrink-0 place-items-center rounded-md', item.type === 'application/pdf' ? 'bg-red-50 text-red-700' : 'bg-muted text-muted-foreground']">
                        <component :is="item.type === 'application/pdf' ? FileText : FileImage" class="size-5" />
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="truncate text-sm font-medium" dir="auto" :title="item.file.name">{{ item.file.name }}</p>
                        <p class="flex flex-wrap gap-x-2 text-xs text-muted-foreground">
                            <span>{{ types[item.type] ?? 'غير معروف' }}</span><span>·</span>
                            <span class="tabular-nums">{{ fileSize(item.file.size) }}</span><span>·</span>
                            <span>عُدل {{ formatDate(item.file.lastModified) }}</span>
                        </p>
                        <p v-if="item.error" class="mt-0.5 flex items-center gap-1 text-xs text-red-700"><CircleAlert class="size-3.5" /> {{ item.error }}</p>
                    </div>
                    <template v-if="item.status !== 'invalid'">
                        <button v-if="item.role === 'main'" type="button" class="shrink-0 rounded-full bg-royal px-2.5 py-0.5 text-xs font-medium text-white" disabled>رئيسي</button>
                        <button v-else-if="!hasMain && item.status !== 'done'" type="button"
                            class="shrink-0 rounded-full border px-2.5 py-0.5 text-xs text-muted-foreground hover:border-royal hover:text-royal"
                            :disabled="uploading" @click="makeMain(item)">تعيين رئيسي</button>
                        <span v-else class="shrink-0 rounded-full bg-secondary px-2.5 py-0.5 text-xs">إضافي</span>
                    </template>
                    <CheckCircle2 v-if="item.status === 'done'" class="size-5 shrink-0 text-emerald-600" />
                    <LoaderCircle v-else-if="item.status === 'uploading'" class="size-5 shrink-0 animate-spin text-royal" />
                    <template v-else>
                        <Button v-if="item.url" as="a" :href="item.url" target="_blank" rel="noopener" variant="ghost" size="icon" class="size-8" aria-label="معاينة"><Eye class="size-4" /></Button>
                        <Button type="button" variant="ghost" size="icon" class="size-8" aria-label="إزالة" :disabled="uploading" @click="remove(item)"><X class="size-4" /></Button>
                    </template>
                </div>
                <div v-if="item.status === 'uploading' || item.status === 'done'" class="absolute inset-x-0 bottom-0 h-1 bg-muted">
                    <div class="h-full bg-royal transition-[width]" :style="{ width: Math.round(item.progress * 100) + '%' }"></div>
                </div>
            </li>
        </ul>

        <div v-if="uploader && pending.length" class="flex items-center justify-between gap-3">
            <span class="text-sm text-muted-foreground">{{ pending.length }} ملف جاهز للرفع</span>
            <Button type="button" :disabled="busy || uploading" @click="uploadAll">
                <LoaderCircle v-if="uploading" class="size-4 animate-spin" /><Upload v-else class="size-4" />
                {{ uploading ? 'جارٍ الرفع…' : 'رفع الملفات' }}
            </Button>
        </div>
    </div>
</template>
