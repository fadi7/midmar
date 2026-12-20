<script setup>
import { computed, onMounted, ref } from 'vue';
import BrandHeader from './BrandHeader.vue';

const props = defineProps({ path: { type: String, required: true }, siteUrl: { type: String, default: '' } });
const isCircular = computed(() => documentInfo.value?.record_type === 'circular');
const typeLabel = computed(() => isCircular.value ? 'تعميم' : 'كتاب صادر');
const matchMessage = computed(() => ({
    too_large: 'اختر ملف PDF بحجم لا يتجاوز 20 ميغابايت.',
    historical: previousMatch.value ? 'الملف يطابق نسخة سابقة رقم ' + previousMatch.value.registration_number + '/' + previousMatch.value.archive_year + '. يظهر الرقم الحالي أعلاه.' : '',
    unavailable: 'تعذر حساب بصمة الملف. افتح الصفحة عبر HTTPS وحاول مجددًا.',
    true: 'الملف مطابق للنسخة المؤرشفة.',
    false: 'الملف يختلف عن النسخة المؤرشفة.',
})[String(match.value)]);
const documentInfo = ref(null);
const error = ref('');
const match = ref(null);
const previousMatch = ref(null);
const hashing = ref(false);

onMounted(async () => {
    try {
        const response = await fetch('/' + props.path, { headers: { Accept: 'application/json' } });
        if (response.status === 404) {
            error.value = 'لم يتم العثور على كتاب صادر بهذا الرمز.';
            return;
        }
        if (!response.ok) throw new Error();
        documentInfo.value = await response.json();
    } catch {
        error.value = 'تعذر التحقق من الكتاب. حاول مجددًا.';
    }
});

async function checkFile(event) {
    const file = event.target.files[0];
    match.value = null;
    if (!file) return;
    if (file.size > 20 * 1024 * 1024) {
        match.value = 'too_large';
        return;
    }
    hashing.value = true;
    try {
        const digest = new Uint8Array(await crypto.subtle.digest('SHA-256', await file.arrayBuffer()));
        const hash = Array.from(digest, byte => byte.toString(16).padStart(2, '0')).join('');
        previousMatch.value = documentInfo.value.previous_versions?.find(version => version.sha256 === hash) ?? null;
        match.value = hash === documentInfo.value.sha256 ? true : previousMatch.value ? 'historical' : false;
    } catch {
        match.value = 'unavailable';
    } finally {
        hashing.value = false;
    }
}
</script>

<template>
    <div class="flex min-h-screen flex-col">
    <BrandHeader title="التحقق من وثيقة">
        <a v-if="siteUrl" :href="siteUrl" class="secondary hidden sm:inline-block" rel="noopener">الموقع الرسمي</a>
    </BrandHeader>
    <main class="w-full flex-1 px-[clamp(1rem,2vw,1.75rem)] py-8">
        <section class="panel overflow-hidden">
            <p v-if="error" role="alert" class="verify-state verify-state--bad">{{ error }}</p>
            <p v-else-if="!documentInfo" role="status" class="p-5 sm:p-7">جارٍ التحقق…</p>
            <template v-else>
                <div :class="['verify-state', documentInfo.superseded ? 'verify-state--warn' : 'verify-state--ok']">
                    <span aria-hidden="true">{{ documentInfo.superseded ? '!' : '✓' }}</span>
                    <div>
                        <p class="text-sm opacity-80">{{ typeLabel }} عن المنظمة</p>
                        <p class="text-lg font-bold">{{ documentInfo.superseded ? 'حل إصدار أحدث محل هذه الوثيقة' : 'وثيقة صحيحة ومسجلة في سجلات الاتحاد الرسمية' }}</p>
                    </div>
                </div>
                <div class="space-y-5 p-5 sm:p-7">
                    <!-- Outgoing letter or circular: told apart by label and colour (amber for circulars, as in the archive). -->
                    <p class="inline-flex items-center gap-2 rounded-full px-3 py-1 text-sm font-bold ring-1 ring-inset"
                        :class="isCircular ? 'bg-amber-50 text-amber-800 ring-amber-200' : 'bg-blue-50 text-royal ring-blue-200'">
                        <span class="size-2 rounded-full" :class="isCircular ? 'bg-amber-500' : 'bg-royal'"></span>
                        {{ isCircular ? 'تعميم' : 'كتاب صادر' }} رقم {{ documentInfo.registration_number }}/{{ documentInfo.document_date.slice(0, 4) }}
                    </p>
                    <dl class="verify-facts">
                        <div class="sm:col-span-2"><dt>{{ documentInfo.record_type === 'circular' ? 'عنوان التعميم' : 'عنوان الكتاب' }}</dt><dd>{{ documentInfo.subject }}</dd></div>
                        <div><dt>{{ isCircular ? 'رقم التعميم' : 'رقم الكتاب' }}</dt><dd dir="ltr">{{ documentInfo.registration_number }}/{{ documentInfo.document_date.slice(0, 4) }}</dd></div>
                        <div><dt>{{ isCircular ? 'تاريخ التعميم' : 'تاريخ الكتاب' }}</dt><dd dir="ltr">{{ documentInfo.document_date }}</dd></div>
                        <div><dt>الموقع</dt><dd>{{ documentInfo.signer_name }}</dd></div>
                        <div><dt>صفة الموقع</dt><dd>{{ documentInfo.signer_title }}</dd></div>
                    </dl>
                    <div class="rounded-[var(--acf-radius-small)] bg-[var(--acf-surface)] p-4">
                        <label class="block font-semibold">مطابقة ملف PDF <input type="file" accept="application/pdf,.pdf" :disabled="hashing" @change="checkFile"></label>
                        <p class="mt-1 text-sm text-[var(--acf-text-muted)]">تُحسب بصمة الملف على جهازك، ولا يُرفع الملف إلى أي خادم.</p>
                        <p v-if="hashing" role="status" class="mt-2">جارٍ حساب البصمة…</p>
                        <p v-else-if="match !== null" role="status" :class="['mt-2 font-semibold', match === true ? 'text-green-700' : 'text-[var(--acf-red)]']">{{ matchMessage }}</p>
                    </div>
                </div>
            </template>
        </section>
    </main>
    <footer class="app-footer">
        © {{ new Date().getFullYear() }} جميع الحقوق محفوظة ·
        <a v-if="siteUrl" :href="siteUrl" target="_blank" rel="noopener">المنظمة</a>
        <span v-else>المنظمة</span>
    </footer>
    </div>
</template>
