<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { ChevronLeft, ChevronRight, Download, Eye, FileSpreadsheet, Paperclip, Plus, Search, SlidersHorizontal, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { appendRecordFilters, preferenceKey, readPreference } from '@/list-preferences';
import { request } from '@/api';
import OrganizationCombobox from '@/components/OrganizationCombobox.vue';
import StatusBadge from '@/components/StatusBadge.vue';
import { labels, recordUrl, statuses } from '@/archive-labels';

const props = defineProps({
    type: { type: String, required: true },
    records: { type: Object, default: null },
    tags: { type: Array, required: true },
    recordTags: { type: Array, default: () => [] },
    organizations: { type: Array, default: () => [] },
    busy: Boolean,
    userId: { type: [Number, String], default: null },
});
/** All search fields; empty strings mean "not set". */
const filters = defineModel('filters', { type: Object, required: true });
const emit = defineEmits(['search', 'open', 'create']);

const createLabels = { incoming: 'وارد جديد', outgoing: 'صادر جديد', circular: 'تعميم جديد' };
const statusOptions = computed(() => props.type === 'incoming' ? ['pending_archive', 'archived'] : ['draft', 'submitted', 'issued', 'sent']);
const advancedKeys = ['date_from', 'date_to', 'organization_id', 'status', 'received_via', 'year', 'number', 'tag_id', 'record_tag_id', 'has_attachments', 'follow_up', 'organization_tag_ids', 'record_tag_ids'];
const activeCount = computed(() => advancedKeys.filter(key => Array.isArray(filters.value[key]) ? filters.value[key].length > 0 : filters.value[key] !== '' && filters.value[key] != null).length);
const showAdvanced = ref(activeCount.value > 0);
const knownYears = ref([]);
const years = computed(() => [...new Set([...knownYears.value, new Date().getFullYear(), Number(filters.value.year)].filter(Boolean))].sort((a, b) => b - a));
onMounted(() => request('records/years').then(result => { knownYears.value = result ?? []; }).catch(() => {}));

const exportUrl = computed(() => {
    const params = new URLSearchParams({ type: props.type });
    appendRecordFilters(params, filters.value);
    return '/api/records/export?' + params;
});

const savedKey = computed(() => preferenceKey(props.userId, 'searches:' + props.type));
const savedSearches = ref([]);
const searchName = ref('');
const selectedSearch = ref('');
watch(savedKey, key => {
    savedSearches.value = readPreference(key);
    selectedSearch.value = '';
    searchName.value = '';
}, { immediate: true });

function saveSearch() {
    const name = searchName.value.trim();
    if (!name) return;
    savedSearches.value = [...savedSearches.value.filter(item => item.name !== name), {
        name, filters: JSON.parse(JSON.stringify(filters.value)),
    }].slice(-30);
    localStorage.setItem(savedKey.value, JSON.stringify(savedSearches.value));
    selectedSearch.value = name;
    searchName.value = '';
}

function loadSearch() {
    const saved = savedSearches.value.find(item => item.name === selectedSearch.value);
    if (!saved) return;
    Object.assign(filters.value, JSON.parse(JSON.stringify(saved.filters)));
    emit('search', 1);
}

function removeSearch() {
    savedSearches.value = savedSearches.value.filter(item => item.name !== selectedSearch.value);
    localStorage.setItem(savedKey.value, JSON.stringify(savedSearches.value));
    selectedSearch.value = '';
}

function clearFilters() {
    for (const key of advancedKeys) filters.value[key] = Array.isArray(filters.value[key]) ? [] : '';
    filters.value.q = '';
    emit('search', 1);
}

/** The main document of a row: the issued PDF when there is one, else the main attachment. */
function mainFile(record, inline) {
    const suffix = inline ? '?inline=1' : '';
    if (record.issued_at && record.record_type !== 'incoming') return '/api/records/' + record.record_type + '/' + record.id + '/pdf' + suffix;
    if (record.main_attachment_id) return '/api/records/' + record.id + '/attachments/' + record.main_attachment_id + suffix;
    return null;
}
const canView = record => Boolean(mainFile(record)) && (record.issued_at || ['application/pdf', 'image/png', 'image/jpeg'].includes(record.main_attachment_type));
</script>

<template>
    <div class="space-y-5">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="no-rule text-2xl font-bold">{{ labels[type] }}</h2>
                <p class="mt-1 text-sm text-muted-foreground">{{ records ? records.total + ' معاملة' : '…' }}<template v-if="activeCount"> · {{ activeCount }} فلتر مفعل</template></p>
            </div>
            <div class="flex gap-2">
                <Button as="a" :href="exportUrl" variant="outline"><FileSpreadsheet class="size-4" /> تصدير Excel</Button>
                <Button :disabled="busy" @click="emit('create', type)"><Plus class="size-4" /> {{ createLabels[type] }}</Button>
            </div>
        </div>

        <section class="panel">
            <form class="space-y-4 p-4 sm:p-5" @submit.prevent="emit('search', 1)">
                <div class="flex flex-wrap gap-2">
                    <div class="relative min-w-64 flex-1">
                        <Search class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input v-model="filters.q" aria-label="البحث" placeholder="ابحث في الموضوع والنص والرقم والجهة…" class="h-10 bg-white pr-9" />
                    </div>
                    <select v-model="filters.year" aria-label="السنة" class="!mt-0 h-10 w-32" @change="emit('search', 1)">
                        <option value="">كل السنوات</option>
                        <option v-for="year in years" :key="year" :value="String(year)">{{ year }}</option>
                    </select>
                    <select v-model="filters.sort" aria-label="الترتيب" class="!mt-0 h-10 w-48">
                        <option value="">{{ type === 'incoming' ? 'غير المؤرشف ثم الرقم' : 'المسودات ثم غير المعالج' }}</option>
                        <option value="newest">الأحدث إدخالًا</option>
                        <option value="oldest">الأقدم أولًا</option>
                        <option value="subject">حسب الموضوع</option>
                    </select>
                    <Button type="button" variant="outline" class="h-10" :aria-expanded="showAdvanced" @click="showAdvanced = !showAdvanced">
                        <SlidersHorizontal class="size-4" /> البحث المتقدم
                        <span v-if="activeCount" class="rounded-full bg-royal px-1.5 text-xs text-white">{{ activeCount }}</span>
                    </Button>
                    <Button type="submit" class="h-10 px-6" :disabled="busy">بحث</Button>
                </div>

                <div v-if="showAdvanced" class="grid gap-3 rounded-xl border bg-muted/30 p-4 sm:grid-cols-2 lg:grid-cols-4">
                    <label>من تاريخ <input v-model="filters.date_from" type="date"></label>
                    <label>إلى تاريخ <input v-model="filters.date_to" type="date"></label>
                    <label>الرقم <input v-model="filters.number" type="number" min="1" inputmode="numeric" placeholder="رقم القيد أو الكتاب"></label>
                    <OrganizationCombobox v-if="type !== 'circular'" v-model="filters.organization_id" class="lg:col-span-2"
                        label="الجهة" placeholder="كل الجهات، اكتب للبحث" :organizations="organizations" :disabled="busy" />
                    <label>الحالة
                        <select v-model="filters.status">
                            <option value="">كل الحالات</option>
                            <option v-for="value in statusOptions" :key="value" :value="value">{{ statuses[value] }}</option>
                        </select>
                    </label>
                    <label v-if="type === 'incoming'">طريقة الوصول
                        <select v-model="filters.received_via">
                            <option value="">الكل</option>
                            <option>بريد إلكتروني</option><option>بريد ورقي</option><option>تسليم يدوي</option><option>أخرى</option>
                        </select>
                    </label>
                    <label v-if="type !== 'circular'">وسم الجهة
                        <select v-model="filters.tag_id">
                            <option value="">كل الوسوم</option>
                            <option v-for="tag in tags" :key="tag.id" :value="tag.id">{{ tag.name }}</option>
                        </select>
                    </label>
                    <label v-if="recordTags.length">وسم المعاملة
                        <select v-model="filters.record_tag_id">
                            <option value="">كل الوسوم</option>
                            <option v-for="tag in recordTags" :key="tag.id" :value="tag.id">{{ tag.name }}</option>
                        </select>
                    </label>
                    <label v-if="type !== 'circular' && tags.length">وسوم الجهة المتعددة
                        <select v-model="filters.organization_tag_ids" multiple size="4">
                            <option v-for="item in tags" :key="item.id" :value="String(item.id)">{{ item.name }}</option>
                        </select>
                    </label>
                    <label v-if="recordTags.length">وسوم المعاملة المتعددة
                        <select v-model="filters.record_tag_ids" multiple size="4">
                            <option v-for="item in recordTags" :key="item.id" :value="String(item.id)">{{ item.name }}</option>
                        </select>
                    </label>
                    <label>المتابعة
                        <select v-model="filters.follow_up">
                            <option value="">الكل</option>
                            <option value="no_reply">لم يصل رد</option>
                            <option value="needs_action">تحتاج متابعة</option>
                        </select>
                    </label>
                    <label>المرفقات
                        <select v-model="filters.has_attachments">
                            <option value="">الكل</option>
                            <option value="1">فيها مرفقات</option>
                            <option value="0">بدون مرفقات</option>
                        </select>
                    </label>
                    <div class="flex items-end gap-2 sm:col-span-2 lg:col-span-4 lg:justify-end">
                        <Button type="button" variant="ghost" :disabled="busy" @click="clearFilters"><X class="size-4" /> مسح الكل</Button>
                        <Button type="submit" :disabled="busy">تطبيق</Button>
                    </div>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <Input v-model="searchName" aria-label="اسم البحث المحفوظ" maxlength="60" placeholder="اسم البحث لحفظه" class="max-w-52" />
                    <Button type="button" variant="outline" :disabled="!searchName.trim()" @click="saveSearch">حفظ البحث</Button>
                    <template v-if="savedSearches.length">
                        <select v-model="selectedSearch" aria-label="البحوث المحفوظة" class="!mt-0 max-w-56" @change="loadSearch">
                            <option value="">البحوث المحفوظة</option>
                            <option v-for="item in savedSearches" :key="item.name" :value="item.name">{{ item.name }}</option>
                        </select>
                        <Button v-if="selectedSearch" type="button" variant="ghost" @click="removeSearch">حذف البحث</Button>
                    </template>
                </div>
            </form>

            <div :aria-busy="busy" class="border-t">
                <Table :key="type" :aria-label="labels[type]" class="min-w-[46rem]">
                    <TableHeader class="bg-muted/60">
                        <TableRow>
                            <TableHead class="w-28 text-start">{{ type === 'incoming' ? 'رقم القيد' : 'الرقم' }}</TableHead>
                            <TableHead class="text-start">الموضوع</TableHead>
                            <TableHead v-if="type !== 'circular'" class="text-start">{{ type === 'incoming' ? 'الجهة المرسلة' : 'الجهة المستلمة' }}</TableHead>
                            <TableHead class="w-28 text-start">التاريخ</TableHead>
                            <TableHead class="w-32 text-start">الحالة</TableHead>
                            <TableHead class="w-28 text-center">الملف</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        <TableRow v-for="record in records?.data" :key="record.id" class="group cursor-pointer" @click="emit('open', record.id, record.record_type)">
                            <TableCell class="whitespace-nowrap font-bold tabular-nums" dir="ltr">
                                <template v-if="record.registration_number">{{ record.registration_number }}<span class="font-normal text-muted-foreground">/{{ record.number_year }}</span></template>
                                <template v-else>—</template>
                            </TableCell>
                            <TableCell class="max-w-[28rem] whitespace-normal">
                                <a :href="recordUrl(record.record_type, record.id)" class="font-medium group-hover:text-royal hover:underline underline-offset-4"
                                    @click.left.exact.prevent.stop="emit('open', record.id, record.record_type)">{{ record.subject }}</a>
                                <span v-if="record.reply_count" class="mt-1 me-1 inline-flex items-center rounded-full bg-emerald-50 px-2 text-[11px] text-emerald-800">{{ record.reply_count === 1 ? 'رد واحد' : record.reply_count + ' ردود' }}</span>
                                <span v-if="record.tags?.length" class="mt-1 flex flex-wrap gap-1">
                                    <span v-for="tag in record.tags" :key="tag.id" class="rounded-full border px-1.5 text-[11px] text-muted-foreground"># {{ tag.name }}</span>
                                </span>
                            </TableCell>
                            <TableCell v-if="type !== 'circular'" class="whitespace-normal text-muted-foreground">
                                <span class="flex items-center gap-2">
                                    <img v-if="record.organization_logo_url" :src="record.organization_logo_url" alt="" class="size-6 shrink-0 rounded object-contain">
                                    {{ record.organization ?? '—' }}
                                </span>
                            </TableCell>
                            <TableCell class="tabular-nums text-muted-foreground">{{ record.received_on ?? record.document_date ?? record.draft_document_date ?? '—' }}</TableCell>
                            <TableCell><StatusBadge :record="record" /></TableCell>
                            <TableCell class="text-center" @click.stop>
                                <span v-if="mainFile(record)" class="inline-flex items-center gap-0.5">
                                    <Button v-if="canView(record)" as="a" :href="mainFile(record, true)" target="_blank" rel="noopener" variant="ghost" size="icon" class="size-8" title="عرض الملف الرئيسي"><Eye class="size-4" /></Button>
                                    <Button as="a" :href="mainFile(record)" variant="ghost" size="icon" class="size-8" title="تنزيل"><Download class="size-4" /></Button>
                                    <span v-if="record.attachments_count > 1" class="inline-flex items-center text-xs text-muted-foreground" :title="record.attachments_count + ' مرفقات'"><Paperclip class="size-3" />{{ record.attachments_count }}</span>
                                </span>
                                <span v-else class="text-xs text-muted-foreground">—</span>
                            </TableCell>
                        </TableRow>
                        <TableRow v-if="!records?.data.length">
                            <TableCell :colspan="type === 'circular' ? 5 : 6" class="py-14 text-center text-muted-foreground">
                                {{ busy ? 'جارٍ التحميل…' : records ? 'لا توجد نتائج مطابقة.' : 'النتائج غير متاحة.' }}
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </div>

            <div v-if="records && records.last_page > 1" class="flex items-center justify-between gap-3 border-t p-4">
                <Button variant="outline" size="sm" :disabled="busy || records.current_page <= 1" @click="emit('search', records.current_page - 1)"><ChevronRight class="size-4" /> السابق</Button>
                <span class="text-sm text-muted-foreground">صفحة {{ records.current_page }} من {{ records.last_page }}</span>
                <Button variant="outline" size="sm" :disabled="busy || records.current_page >= records.last_page" @click="emit('search', records.current_page + 1)">التالي <ChevronLeft class="size-4" /></Button>
            </div>
        </section>
    </div>
</template>
