<script setup>
import { defineAsyncComponent, computed, reactive, ref, watch } from 'vue';
import { Building2, CalendarDays, FileText, Hash, Inbox, Link2, Mail, Megaphone, Paperclip, Send, Tag, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import AttachmentUploader from '@/components/AttachmentUploader.vue';
import RecordLinkPicker from '@/components/RecordLinkPicker.vue';
import RecordTagPicker from '@/components/RecordTagPicker.vue';
const RichEditor = defineAsyncComponent(() => import('@/components/RichEditor.vue'));
import OrganizationSelect from '@/OrganizationSelect.vue';

defineProps({
    organizations: { type: Array, required: true },
    tags: { type: Array, required: true },
    createOrganization: { type: Function, required: true },
    busy: Boolean,
    /** All record tags, for the tag picker. */
    recordTags: { type: Array, default: () => [] },
});
const emit = defineEmits(['save', 'cancel', 'tag-created']);

const today = new Date();
const date = [today.getFullYear(), String(today.getMonth() + 1).padStart(2, '0'), String(today.getDate()).padStart(2, '0')].join('-');
const incoming = reactive({
    subject: '', received_on: date, received_via: '',
    source_document_number: '', source_document_date: date, body: '', organization_id: '',
});
const files = ref([]);
const replyTo = ref([]);
const tagIds = ref([]);
const channels = [
    { value: 'بريد إلكتروني', icon: Mail },
    { value: 'بريد ورقي', icon: Inbox },
    { value: 'تسليم يدوي', icon: FileText },
    { value: 'أخرى', icon: Hash },
];

const main = computed(() => files.value.find(item => item.role === 'main' && item.status === 'ready'));
const invalid = computed(() => files.value.some(item => item.status === 'invalid'));

// Suggest the subject from the main file's name while the subject is still empty.
watch(main, item => {
    if (item && !incoming.subject.trim()) incoming.subject = item.file.name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' ').trim();
});

function submit() {
    emit('save', { ...incoming, files: files.value, record_tag_ids: tagIds.value, ...(replyTo.value.length ? { reply_to_ids: replyTo.value.map(item => item.id) } : {}) });
}
</script>

<template>
    <form class="space-y-5" @submit.prevent="submit">
        <div>
            <h2 class="no-rule text-2xl font-bold">وارد جديد</h2>
            <p class="mt-1 text-sm text-muted-foreground">رقم قيد الوارد يُولد تلقائيًا عند الحفظ، وتُسمى الملفات باسم «وارد رقم-سنة».</p>
        </div>

        <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_24rem]">
            <div class="space-y-5">
                <section class="panel space-y-4 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><FileText class="size-5 text-royal" /> بيانات الكتاب</h3>
                    <label class="block">الموضوع <span class="text-brand-red">*</span>
                        <input v-model="incoming.subject" required maxlength="512" placeholder="عنوان الكتاب الوارد">
                    </label>
                    <div class="grid gap-4 sm:grid-cols-2">
                        <label>رقم كتاب الجهة <input v-model="incoming.source_document_number" maxlength="120" placeholder="مثال: 125/ج/2026" dir="auto"></label>
                        <label>تاريخ كتاب الجهة <input v-model="incoming.source_document_date" type="date"></label>
                    </div>
                    <div>
                        <p class="mb-1.5 text-sm font-medium">التفاصيل</p>
                        <RichEditor v-model="incoming.body" direction="rtl" label="التفاصيل"
                            placeholder="نص الكتاب الوارد أو ملخصه" :disabled="busy" />
                    </div>
                </section>

                <section class="panel space-y-4 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><Paperclip class="size-5 text-royal" /> الملفات</h3>
                    <AttachmentUploader v-model="files" :busy="busy" />
                    <p class="text-xs text-muted-foreground">الملف الرئيسي (PDF) يُحفظ مع الوارد، وباقي الملفات تُرفع كمرفقات إضافية مباشرة بعد الحفظ.</p>
                </section>
            </div>

            <div class="space-y-5">
                <section class="panel space-y-3 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><Tag class="size-5 text-royal" /> الوسوم</h3>
                    <p class="text-xs text-muted-foreground">اختياري — مثلًا «بطولة سوريا 2026» لتجميع كل ما يخص موضوعًا واحدًا والبحث به لاحقًا.</p>
                    <RecordTagPicker v-model="tagIds" :tags="recordTags" :disabled="busy" @created="tag => emit('tag-created', tag)" />
                </section>
                <section class="panel space-y-4 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><Building2 class="size-5 text-royal" /> الجهة المرسلة</h3>
                    <OrganizationSelect v-model="incoming.organization_id" label="الجهة"
                        :organizations="organizations" :tags="tags" :create-organization="createOrganization" :busy="busy" />
                </section>

                <section class="panel space-y-3 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><Link2 class="size-5 text-royal" /> رد على صادر أو تعميم</h3>
                    <p class="text-xs text-muted-foreground">اختياري — اربط هذا الوارد بكتاب صادر أو تعميم معتمد إذا كان ردًا عليه. يمكن اختيار أكثر من واحد.</p>
                    <ul v-if="replyTo.length" class="space-y-2">
                        <li v-for="item in replyTo" :key="item.id" class="flex items-center gap-2 rounded-lg border border-royal/30 bg-blue-50/50 p-2.5">
                            <component :is="item.record_type === 'circular' ? Megaphone : Send" class="size-4 shrink-0 text-royal" />
                            <span class="min-w-0 flex-1">
                                <span class="block truncate text-sm font-medium">{{ item.subject }}</span>
                                <span class="text-xs text-muted-foreground">{{ item.record_type === 'circular' ? 'تعميم' : 'صادر' }} <b class="tabular-nums">{{ item.registration_number }}</b></span>
                            </span>
                            <Button type="button" variant="ghost" size="icon" class="size-7" aria-label="إزالة" @click="replyTo = replyTo.filter(row => row.id !== item.id)"><X class="size-3.5" /></Button>
                        </li>
                    </ul>
                    <RecordLinkPicker :types="['outgoing', 'circular']" issued :exclude="replyTo.map(item => item.id)" :busy="busy" action-label="اختيار"
                        placeholder="ابحث في الصادر والتعاميم المعتمدة" @pick="item => replyTo = [...replyTo, item]" />
                </section>

                <section class="panel space-y-4 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><CalendarDays class="size-5 text-royal" /> الاستلام</h3>
                    <label class="block">تاريخ الوصول <span class="text-brand-red">*</span> <input v-model="incoming.received_on" type="date" required></label>
                    <fieldset>
                        <legend class="mb-2 text-sm font-medium">طريقة الوصول <span class="text-brand-red">*</span></legend>
                        <div class="grid grid-cols-2 gap-2">
                            <label v-for="channel in channels" :key="channel.value"
                                :class="['!mt-0 flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-2.5 text-sm transition',
                                    incoming.received_via === channel.value ? 'border-royal bg-blue-50 font-semibold text-royal' : 'hover:bg-muted']">
                                <input v-model="incoming.received_via" type="radio" name="received_via" :value="channel.value" required class="sr-only">
                                <component :is="channel.icon" class="size-4" /> {{ channel.value }}
                            </label>
                        </div>
                    </fieldset>
                </section>
            </div>
        </div>

        <div class="panel sticky bottom-3 z-20 flex flex-wrap items-center justify-between gap-3 bg-white/95 px-5 py-3 backdrop-blur">
            <span class="text-sm text-muted-foreground">
                <template v-if="invalid">أزل الملفات غير الصالحة قبل الحفظ.</template>
                <template v-else-if="files.length">{{ files.length }} ملف · {{ main ? 'الرئيسي: ' + main.file.name : 'بدون ملف رئيسي' }}</template>
                <template v-else>لم تُرفق ملفات بعد.</template>
            </span>
            <span class="flex gap-3">
                <Button type="button" variant="outline" :disabled="busy" @click="emit('cancel')">إلغاء</Button>
                <Button type="submit" :disabled="busy || invalid" class="min-w-32">{{ busy ? 'جارٍ الحفظ…' : 'حفظ الوارد' }}</Button>
            </span>
        </div>
    </form>
</template>
