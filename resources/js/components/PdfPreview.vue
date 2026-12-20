<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';
import { GlobalWorkerOptions, getDocument } from 'pdfjs-dist';
import worker from 'pdfjs-dist/build/pdf.worker.min.mjs?url';
import { normalizeSearchText } from '@/search-text';
import { Button } from '@/components/ui/button';

GlobalWorkerOptions.workerSrc = worker;
const props = defineProps({ src: { type: String, required: true }, label: { type: String, required: true } });
const pageNumber = ref(1);
const total = ref(0);
const target = ref(null);
const canvas = ref(null);
const failed = ref(false);
const keyword = ref('');
const searching = ref(false);
const hits = ref([]);
const hitIndex = ref(-1);
const searched = ref(false);
const searchResult = computed(() => !searched.value ? '' : hits.value.length
    ? 'النتيجة ' + (hitIndex.value + 1) + ' من ' + hits.value.length : 'لم يُعثر على النص في المستند.');
let task;
let pdf;
let rendering;
let revision = 0;
let searchRevision = 0;
let resize;

async function render() {
    if (!pdf || !canvas.value || !target.value) return;
    const sequence = ++revision;
    rendering?.cancel();
    try {
        const page = await pdf.getPage(pageNumber.value);
        if (sequence !== revision || !canvas.value) return;
        const base = page.getViewport({ scale: 1 });
        const viewport = page.getViewport({ scale: Math.min(1.65, Math.max(.2, target.value.clientWidth / base.width)) });
        const output = Math.min(window.devicePixelRatio || 1, 2);
        const surface = canvas.value;
        surface.width = Math.floor(viewport.width * output);
        surface.height = Math.floor(viewport.height * output);
        surface.style.width = viewport.width + 'px';
        surface.style.height = viewport.height + 'px';
        rendering = page.render({ canvas: surface, viewport, transform: output === 1 ? null : [output, 0, 0, output, 0, 0] });
        await rendering.promise;
    } catch (error) {
        if (sequence === revision && error.name !== 'RenderingCancelledException') failed.value = true;
    }
}

const normalize = text => normalizeSearchText(text).toLowerCase();

async function findText() {
    const query = normalize(keyword.value.trim());
    if (!pdf || !query) return;
    const sequence = ++searchRevision;
    searching.value = true;
    searched.value = false;
    const pages = [];
    try {
        for (let index = 1; index <= total.value && sequence === searchRevision; index++) {
            const page = await pdf.getPage(index);
            const text = await page.getTextContent();
            if (normalize(text.items.map(item => item.str ?? '').join(' ')).includes(query)) pages.push(index);
        }
        if (sequence !== searchRevision) return;
        hits.value = pages;
        hitIndex.value = pages.length ? 0 : -1;
        if (pages.length) pageNumber.value = pages[0];
        searched.value = true;
    } catch {
        if (sequence === searchRevision) searched.value = true;
    } finally {
        if (sequence === searchRevision) searching.value = false;
    }
}

function nextMatch() {
    if (!hits.value.length) return;
    hitIndex.value = (hitIndex.value + 1) % hits.value.length;
    pageNumber.value = hits.value[hitIndex.value];
}

watch(pageNumber, render);
onMounted(async () => {
    try {
        task = getDocument({
            url: props.src,
            isEvalSupported: false,
            enableXfa: false,
            // Older PDFs use fonts they do not embed and CJK/Arabic cMaps: pdf.js needs these files to draw their text.
            cMapUrl: '/vendor/pdfjs/cmaps/',
            cMapPacked: true,
            standardFontDataUrl: '/vendor/pdfjs/standard_fonts/',
            wasmUrl: '/vendor/pdfjs/wasm/',
            iccUrl: '/vendor/pdfjs/iccs/',
            useSystemFonts: true,
        });
        pdf = await task.promise;
        if (!target.value) return;
        total.value = pdf.numPages;
        resize = new ResizeObserver(render);
        resize.observe(target.value);
    } catch {
        failed.value = true;
    }
});
onUnmounted(() => {
    revision++;
    searchRevision++;
    resize?.disconnect();
    rendering?.cancel();
    task?.destroy().catch(() => {});
});
</script>

<template>
    <div v-if="failed" class="p-5 text-sm">تعذرت المعاينة داخل الصفحة. <a :href="src" target="_blank" rel="noopener" class="text-royal underline">افتح المستند في تبويب جديد</a></div>
    <div v-else>
        <div v-if="total" class="flex flex-wrap items-center gap-2 border-b p-2">
            <Button variant="ghost" size="sm" :disabled="pageNumber <= 1" @click="pageNumber--">السابقة</Button>
            <span class="text-xs">صفحة {{ pageNumber }} من {{ total }}</span>
            <Button variant="ghost" size="sm" :disabled="pageNumber >= total" @click="pageNumber++">التالية</Button>
            <form class="ms-auto flex flex-wrap gap-1" @submit.prevent="findText">
                <input v-model="keyword" aria-label="ابحث داخل PDF" maxlength="150" class="!mt-0 max-w-40" placeholder="ابحث داخل PDF">
                <Button type="submit" variant="outline" size="sm" :disabled="searching || !keyword.trim()">بحث</Button>
                <Button v-if="hits.length > 1" type="button" variant="ghost" size="sm" @click="nextMatch">النتيجة التالية</Button>
            </form>
            <span v-if="searchResult" role="status" class="w-full px-2 text-xs text-muted-foreground">{{ searchResult }}</span>
        </div>
        <div ref="target" class="max-h-[75vh] overflow-auto bg-muted">
            <p v-if="!total" class="p-5 text-sm" role="status">جارٍ فتح المستند…</p>
            <canvas ref="canvas" dir="ltr" role="img" :aria-label="label + '، صفحة ' + pageNumber" class="mx-auto block"></canvas>
        </div>
    </div>
</template>
