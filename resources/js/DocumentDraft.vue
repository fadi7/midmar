<script setup>
import { defineAsyncComponent, computed, onUnmounted, reactive, ref } from 'vue';
import { CalendarClock, Eye, FileText, Inbox, Link2, PenLine, Plus, Send, Tag, Upload, UserRound, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import OrganizationSelect from './OrganizationSelect.vue';
import SignerForm from './SignerForm.vue';
import RecordLinkPicker from '@/components/RecordLinkPicker.vue';
import RecordTagPicker from '@/components/RecordTagPicker.vue';
const RichEditor = defineAsyncComponent(() => import('@/components/RichEditor.vue'));
import { fileSize } from '@/api';

const props = defineProps({
    record: { type: Object, default: null },
    type: { type: String, required: true },
    organizations: { type: Array, required: true },
    tags: { type: Array, required: true },
    signers: { type: Array, required: true },
    createOrganization: { type: Function, required: true },
    busy: Boolean,
    /** All record tags, and the draft's current ones when editing. */
    recordTags: { type: Array, default: () => [] },
    initialTagIds: { type: Array, default: () => [] },
});
const emit = defineEmits(['save', 'cancel', 'signer', 'tag-created']);
const isOutgoing = computed(() => props.type === 'outgoing');
const word = computed(() => isOutgoing.value ? 'صادر' : 'تعميم');
const addingSigner = ref(false);

const draft = reactive(Object.fromEntries([
    'organization_id', 'subject', 'body', 'addressee_name', 'addressee_title',
    'signer_id', 'draft_document_date', 'original_due_on', 'deadline_description',
].map(field => [field, props.record?.[field] ?? ''])));
draft.pdf = null;

if (!props.record) draft.signer_id = props.signers[0]?.id ?? '';
if (!draft.draft_document_date && isOutgoing.value) {
    const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Dubai', year: 'numeric', month: '2-digit', day: '2-digit' }).formatToParts(new Date());
    const date = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
    draft.draft_document_date = [date.year, date.month, date.day].join('-');
}
const hasDeadline = ref(Boolean(draft.original_due_on));
const requiresReply = ref(props.record?.requires_reply !== false && props.record?.requires_reply !== 0);
const replyTo = ref([]);
const tagIds = ref([...props.initialTagIds]);

const dragging = ref(false);
const fileError = ref('');
const previewUrl = ref('');
function setFile(file) {
    fileError.value = '';
    if (previewUrl.value) URL.revokeObjectURL(previewUrl.value);
    previewUrl.value = '';
    draft.pdf = null;
    if (!file) return;
    if (file.type !== 'application/pdf' && !file.name.toLowerCase().endsWith('.pdf')) {
        fileError.value = 'الملف يجب أن يكون PDF.';
        return;
    }
    draft.pdf = file;
    previewUrl.value = URL.createObjectURL(file);
    if (!draft.subject.trim()) draft.subject = file.name.replace(/\.pdf$/i, '').replace(/[_-]+/g, ' ').trim();
}
onUnmounted(() => previewUrl.value && URL.revokeObjectURL(previewUrl.value));

function saveSigner(body) {
    emit('signer', body, id => {
        draft.signer_id = id;
        addingSigner.value = false;
    });
}

function submit() {
    const data = { ...draft, record_tag_ids: tagIds.value };
    if (!isOutgoing.value) data.requires_reply = requiresReply.value ? 1 : 0;
    if (!hasDeadline.value || (!isOutgoing.value && !requiresReply.value)) Object.assign(data, { original_due_on: '', deadline_description: '' });
    if (!data.pdf) delete data.pdf;
    if (!props.record && replyTo.value.length) data.reply_to_ids = replyTo.value.map(item => item.id);
    emit('save', data);
}
</script>

<template>
    <form class="space-y-5" @submit.prevent="submit">
        <div>
            <h2 class="no-rule text-2xl font-bold">{{ record ? 'تعديل مسودة ' + word : word + ' جديد' }}</h2>
            <p class="mt-1 text-sm text-muted-foreground">الرقم والتاريخ ورمز التحقق تُضاف تلقائيًا عند الاعتماد والإصدار.</p>
        </div>

        <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_24rem]">
            <div class="space-y-5">
                <section class="panel space-y-4 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><FileText class="size-5 text-royal" /> بيانات {{ isOutgoing ? 'الكتاب' : 'التعميم' }}</h3>
                    <label class="block">العنوان <span v-if="isOutgoing" class="text-brand-red">*</span>
                        <input v-model="draft.subject" :required="isOutgoing" maxlength="512" :placeholder="isOutgoing ? 'موضوع الكتاب' : 'يُستخدم اسم الملف إن تُرك الحقل فارغًا'">
                    </label>
                    <div>
                        <p class="mb-1.5 text-sm font-medium">التفاصيل</p>
                        <RichEditor v-model="draft.body" direction="rtl" label="التفاصيل"
                            :placeholder="isOutgoing ? 'نص الكتاب أو ملخصه' : 'نص التعميم أو ملخصه'" min-height="18rem" :disabled="busy" />
                    </div>
                </section>

                <section v-if="isOutgoing" class="panel space-y-4 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><Send class="size-5 text-royal" /> المرسل إليه</h3>
                    <OrganizationSelect v-model="draft.organization_id" label="الجهة المستلمة" required
                        :organizations="organizations" :tags="tags" :create-organization="createOrganization" :busy="busy" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label>اسم المخاطَب <input v-model="draft.addressee_name" maxlength="180" placeholder="اختياري"></label>
                        <label>صفة المخاطَب <input v-model="draft.addressee_title" maxlength="180" placeholder="مثال: رئيس الاتحاد"></label>
                    </div>
                </section>

                <section v-if="isOutgoing && !record" class="panel space-y-3 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><Link2 class="size-5 text-royal" /> رد على وارد</h3>
                    <p class="text-xs text-muted-foreground">اختياري — إذا كان هذا الكتاب ردًا على كتاب وارد (أو أكثر)، اربطه هنا.</p>
                    <ul v-if="replyTo.length" class="space-y-2">
                        <li v-for="item in replyTo" :key="item.id" class="flex items-center gap-2 rounded-lg border border-royal/30 bg-blue-50/50 p-2.5">
                            <Inbox class="size-4 shrink-0 text-royal" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-medium">{{ item.subject }}</span>
                                <span class="text-xs text-muted-foreground">وارد <b class="tabular-nums">{{ item.registration_number }}</b><template v-if="item.organization"> · {{ item.organization }}</template></span>
                            </span>
                            <Button type="button" variant="ghost" size="icon" class="size-7" aria-label="إزالة" @click="replyTo = replyTo.filter(row => row.id !== item.id)"><X class="size-3.5" /></Button>
                        </li>
                    </ul>
                    <RecordLinkPicker :types="['incoming']" :exclude="replyTo.map(item => item.id)" :busy="busy" action-label="اختيار"
                        placeholder="ابحث في الوارد بالرقم أو الموضوع أو الجهة" @pick="item => replyTo = [...replyTo, item]" />
                </section>

                <section v-if="!record" class="panel space-y-3 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><Upload class="size-5 text-royal" /> ملف {{ isOutgoing ? 'الكتاب' : 'التعميم' }} (PDF) <span v-if="!isOutgoing" class="text-brand-red">*</span></h3>
                    <div v-if="draft.pdf" class="flex items-center gap-3 rounded-lg border bg-muted/40 p-3">
                        <span class="grid size-10 shrink-0 place-items-center rounded-md bg-red-50 text-xs font-bold text-red-700">PDF</span>
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium" dir="auto">{{ draft.pdf.name }}</p>
                            <p class="text-xs text-muted-foreground">{{ fileSize(draft.pdf.size) }}</p>
                        </div>
                        <Button as="a" :href="previewUrl" target="_blank" rel="noopener" variant="ghost" size="icon" aria-label="معاينة"><Eye class="size-4" /></Button>
                        <Button type="button" variant="ghost" size="icon" aria-label="إزالة" @click="setFile(null)"><X class="size-4" /></Button>
                    </div>
                    <label v-else
                        :class="['!mt-0 flex cursor-pointer flex-col items-center gap-1.5 rounded-xl border-2 border-dashed px-4 py-8 text-center transition',
                            dragging ? 'border-royal bg-blue-50' : 'hover:border-royal/60 hover:bg-muted/50']"
                        @dragover.prevent="dragging = true" @dragleave="dragging = false" @drop.prevent="dragging = false; setFile($event.dataTransfer.files[0] ?? null)">
                        <span class="grid size-11 place-items-center rounded-full bg-blue-50 text-royal"><Upload class="size-5" /></span>
                        <span class="text-sm font-semibold">اسحب ملف PDF هنا أو <span class="text-royal underline underline-offset-4">اختر من جهازك</span></span>
                        <span class="text-xs text-muted-foreground">{{ isOutgoing ? 'يمكن إضافته لاحقًا قبل الاعتماد' : 'مطلوب لإنشاء التعميم' }}</span>
                        <input type="file" accept=".pdf,application/pdf" class="sr-only" :required="!isOutgoing && !draft.pdf" @change="setFile($event.target.files[0] ?? null)">
                    </label>
                    <p v-if="fileError" class="text-sm text-red-700">{{ fileError }}</p>
                    <iframe v-if="previewUrl" :src="previewUrl" title="معاينة الملف" class="hidden h-96 w-full rounded-lg border lg:block"></iframe>
                </section>
            </div>

            <div class="space-y-5">
                <section class="panel space-y-3 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><Tag class="size-5 text-royal" /> الوسوم</h3>
                    <p class="text-xs text-muted-foreground">اختياري — مثلًا «بطولة سوريا 2026» لتجميع كل ما يخص موضوعًا واحدًا والبحث به لاحقًا.</p>
                    <RecordTagPicker v-model="tagIds" :tags="recordTags" :disabled="busy" @created="tag => emit('tag-created', tag)" />
                </section>
                <section class="panel space-y-3 p-5 sm:p-6">
                    <div class="flex items-center justify-between">
                        <h3 class="flex items-center gap-2 font-bold"><PenLine class="size-5 text-royal" /> الموقع <span class="text-brand-red">*</span></h3>
                        <Button type="button" variant="ghost" size="sm" :disabled="busy" @click="addingSigner = !addingSigner">
                            <component :is="addingSigner ? X : Plus" class="size-3.5" /> {{ addingSigner ? 'إغلاق' : 'جديد' }}</Button>
                    </div>
                    <SignerForm v-if="addingSigner" :busy="busy" @save="saveSigner" />
                    <p v-if="!signers.length" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">أضف موقعًا مفعلًا قبل حفظ المسودة.</p>
                    <div class="space-y-2">
                        <label v-for="item in signers" :key="item.id"
                            :class="['!mt-0 flex cursor-pointer items-center gap-3 rounded-lg border p-3 transition',
                                Number(draft.signer_id) === item.id ? 'border-royal bg-blue-50' : 'hover:bg-muted']">
                            <input v-model="draft.signer_id" type="radio" name="signer" :value="item.id" required class="sr-only">
                            <span :class="['grid size-9 shrink-0 place-items-center rounded-full', Number(draft.signer_id) === item.id ? 'bg-royal text-white' : 'bg-secondary text-royal']"><UserRound class="size-4" /></span>
                            <span class="min-w-0">
                                <span class="block truncate text-sm font-semibold">{{ item.name }}</span>
                                <span class="block truncate text-xs text-muted-foreground">{{ item.title }}</span>
                            </span>
                        </label>
                    </div>
                </section>

                <section class="panel space-y-4 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><CalendarClock class="size-5 text-royal" /> التاريخ والمهلة</h3>
                    <label class="block">تاريخ {{ isOutgoing ? 'الكتاب' : 'التعميم' }} <span v-if="isOutgoing" class="text-brand-red">*</span>
                        <input v-model="draft.draft_document_date" type="date" :required="isOutgoing"></label>
                    <label v-if="!isOutgoing" class="block">نوع التعميم
                        <select v-model="requiresReply">
                            <option :value="true">يتطلب ردًا</option>
                            <option :value="false">للإحاطة</option>
                        </select>
                    </label>
                    <label v-if="isOutgoing || requiresReply" class="!mt-0 flex items-center gap-2 text-sm font-medium">
                        <input v-model="hasDeadline" type="checkbox" class="!m-0 !w-auto"> يتطلب ردًا قبل مهلة محددة
                    </label>
                    <template v-if="hasDeadline && (isOutgoing || requiresReply)">
                        <label class="block">آخر مهلة <input v-model="draft.original_due_on" type="date" required></label>
                        <label class="block">المطلوب قبل انتهاء المهلة <input v-model="draft.deadline_description" maxlength="500" placeholder="مثال: إرسال قوائم المشاركين"></label>
                    </template>
                </section>
            </div>
        </div>

        <div class="panel sticky bottom-3 z-20 flex flex-wrap items-center justify-end gap-3 bg-white/95 px-5 py-3 backdrop-blur">
            <Button type="button" variant="outline" :disabled="busy" @click="emit('cancel')">إلغاء</Button>
            <Button type="submit" class="min-w-32" :disabled="busy || !signers.length">{{ busy ? 'جارٍ الحفظ…' : 'حفظ المسودة' }}</Button>
        </div>
    </form>
</template>
