<script setup>
import { computed, defineAsyncComponent, onMounted, reactive, ref, watch } from 'vue';
import { Award, ArrowLeft, ArrowRight, ArrowUpDown, ChevronDown, ChevronUp, FilterX, Ban, CalendarDays, CheckCircle2, Download, Eye, FileSpreadsheet, MapPin, PenLine, Plus, RotateCcw, Search, Settings2, ShieldCheck, Trash2, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { request, upload } from '@/api';
import { normalizeSearchText } from '@/search-text';

const PdfPreview = defineAsyncComponent(() => import('@/components/PdfPreview.vue'));
const props = defineProps({ me: Object, certificateId: String, eventId: { type: String, default: null } });
const emit = defineEmits(['navigate']);
const types = { participation: 'مشاركة', follow_up: 'متابعة', merit: 'استحقاق' };
/** Each certificate type keeps one colour everywhere: the share bar, its legend, the issue cards and the list. */
const typeMeta = {
    participation: { color: 'var(--acf-royal)', hint: 'للمتسابقين والمدربين والحكام، مع صفة كل مشارك.' },
    follow_up: { color: 'var(--acf-sky)', hint: 'لمن تابع الفعالية عن بعد عبر وسائل التواصل.' },
    merit: { color: 'var(--acf-navy)', hint: 'للفائزين، مع السباق والمركز المحقق.' },
};
const issuers = { federation: 'المنظمة', center: 'المركز المنظّم' };
const defaultLocation = 'الشارقة - الإمارات';
const defaultRoles = { participation: 'مشارك', follow_up: 'متابع عن طريق وسائل التواصل' };
const countryNames = new Intl.DisplayNames(['ar'], { type: 'region' });
const countries = 'AE AF AL DZ AD AO AR AM AU AT AZ BH BD BY BE BJ BT BO BA BW BR BN BG BF BI KH CM CA CV CF TD CL CN CO KM CG CD CR CI HR CU CY CZ DK DJ DO EC EG SV GQ ER EE ET FI FR GA GM GE DE GH GR GT GN GW GY HT HN HK HU IS IN ID IR IQ IE IT JM JP JO KZ KE KP KR KW KG LA LV LB LS LR LY LI LT LU MG MW MY MV ML MT MR MU MX MD MC MN ME MA MZ MM NA NP NL NZ NI NE NG MK NO OM PK PS PA PG PY PE PH PL PT PR QA RO RU RW SA SN RS SC SL SG SK SI SO ZA SS ES LK SD SR SE CH SY TW TJ TZ TH TL TG TT TN TR TM UG UA GB US UY UZ VE VN XK YE ZM ZW'.split(' ')
    .map(code => ({ code, name: countryNames.of(code) }))
    .sort((a, b) => a.name.localeCompare(b.name, 'ar'));
const events = ref([]);
const active = ref(null);
const certificates = ref([]);
const creating = ref(false);
const duration = ref('single');
const editing = ref(false);
const issuing = ref('');
const mode = ref('manual');
const busy = ref(false);
const error = ref('');
const success = ref('');
const file = ref(null);
const country = ref('');
const filterType = ref('');
const search = ref('');
const certificateSearch = ref('');
const filterStatus = ref('');
const sortKey = ref('id');
const sortDirection = ref('desc');
const pageSize = 50;
const shownCount = ref(pageSize);
const eventYear = ref('');
const eventIssuer = ref('');
const batch = ref('');
const blankEvent = () => ({ name: '', location: '', starts_on: '', ends_on: '', issuer: 'federation', certificate_types: ['participation'], issue_location: defaultLocation, issue_date: '' });
const form = reactive(blankEvent());
const defaults = reactive({ certificate_types: [], issue_location: defaultLocation, issue_date: '' });
/** The podium of one race; any place may stay empty. */
const podium = () => ['الأول', 'الثاني', 'الثالث'].map(placement => ({ placement, recipient: '', country: '' }));
const issue = reactive({ country: '', recipients: '', participation_role: '', discipline: '', placement: '', winners: podium(), issue_location: '', issue_date: '' });
const filledWinners = computed(() => issue.winners.filter(winner => winner.recipient.trim()));
const abilities = computed(() => props.me?.abilities ?? {});
const endpoint = computed(() => 'certificate-events/' + active.value?.id);
const total = computed(() => events.value.reduce((sum, event) => sum + Number(event.total), 0));
const activeCounts = computed(() => events.value.find(event => event.id === active.value?.id));
const represented = computed(() => [...new Set(certificates.value.map(item => item.country))]
    .sort((a, b) => countryNames.of(a).localeCompare(countryNames.of(b), 'ar')));
/** A certificate code such as SY-00042, SY42 or 00042 (the letters are optional), with Arabic-Indic digits folded. */
function parseCode(text) {
    const match = normalizeSearchText(text).match(/^\s*([A-Za-z]{2})?\s*-?\s*(\d{1,9})\s*$/);
    return match ? { country: match[1]?.toUpperCase() ?? null, id: Number(match[2]) } : null;
}

function matchesSearch(item) {
    const query = certificateSearch.value.trim();
    if (!query) return true;
    const code = parseCode(query);
    if (code) return code.id === Number(item.id) && (!code.country || code.country === item.country);
    return normalizeSearchText(item.recipient).toLowerCase().includes(normalizeSearchText(query).toLowerCase());
}

const filtered = computed(() => certificates.value.filter(item =>
    (!country.value || item.country === country.value) && (!filterType.value || item.type === filterType.value) && matchesSearch(item)
    && (!filterStatus.value || (filterStatus.value === 'revoked') === Boolean(item.revoked_at))));
const registerColumns = [
    { key: 'id', label: 'رقم الشهادة' }, { key: 'recipient', label: 'الاسم' }, { key: 'country', label: 'البلد' },
    { key: 'type', label: 'الشهادة' }, { key: 'issue_date', label: 'تاريخ الإصدار' },
];
const sortValues = {
    id: item => Number(item.id),
    recipient: item => normalizeSearchText(item.recipient),
    country: item => countryNames.of(item.country),
    type: item => types[item.type] + (rankOf(item.placement) ?? 99),
    issue_date: item => item.issue_date,
};
const sorted = computed(() => {
    const value = sortValues[sortKey.value];
    const direction = sortDirection.value === 'asc' ? 1 : -1;
    return [...filtered.value].sort((a, b) => {
        const [left, right] = [value(a), value(b)];
        const order = typeof left === 'number' ? left - right : String(left).localeCompare(String(right), 'ar', { numeric: true });
        return order * direction || Number(b.id) - Number(a.id);
    });
});
const shown = computed(() => sorted.value.slice(0, shownCount.value));
const hasFilters = computed(() => Boolean(certificateSearch.value.trim() || country.value || filterType.value || filterStatus.value));
watch([certificateSearch, country, filterType, filterStatus], () => { shownCount.value = pageSize; });

/** The place as a number (1 for "الأول", "1" or "المركز الأول"), for the podium badge; null when it is not a top-ten place. */
function rankOf(placement) {
    const text = normalizeSearchText(placement);
    const digits = text.match(/\d+/);
    if (digits) return Number(digits[0]);
    const index = ['الاول', 'الثاني', 'الثالث', 'الرابع', 'الخامس', 'السادس', 'السابع', 'الثامن', 'التاسع', 'العاشر'].findIndex(word => text.includes(word));
    return index === -1 ? null : index + 1;
}

function sortBy(key) {
    sortDirection.value = sortKey.value === key && sortDirection.value === 'asc' ? 'desc' : 'asc';
    sortKey.value = key;
}

function clearFilters() {
    certificateSearch.value = '';
    country.value = '';
    filterType.value = '';
    filterStatus.value = '';
}
/** On the event list, a full code (with its country letters) opens that certificate wherever it is. */
const searchedCode = computed(() => {
    const code = parseCode(search.value);
    return code?.country ? code : null;
});

function openCode() {
    return run(async () => {
        const found = await request('certificates/lookup?code=' + encodeURIComponent(searchedCode.value.country + '-' + searchedCode.value.id));
        emit('navigate', eventUrl(found.event_id) + '/' + found.id);
    });
}
const years = computed(() => [...new Set(events.value.map(event => event.starts_on.slice(0, 4)))].sort().reverse());
const visibleEvents = computed(() => events.value.filter(event =>
    (!eventYear.value || event.starts_on.startsWith(eventYear.value))
    && (!eventIssuer.value || event.issuer === eventIssuer.value)
    && [event.name, event.location].some(text => text.toLowerCase().includes(search.value.trim().toLowerCase()))));
const valid = computed(() => certificates.value.filter(item => !item.revoked_at));
const recipientCount = computed(() => issue.recipients.split(/\r?\n/).filter(line => line.trim()).length);
const validCountries = computed(() => new Set(valid.value.map(item => item.country)).size);

/** Matches the downloaded file name: the country code and the certificate's number, e.g. SY-00042. */
const fileCode = item => item.country + '-' + String(item.id).padStart(5, '0');
const eventUrl = id => '/certificates/' + id;
const previewUrl = id => eventUrl(props.eventId) + '/' + id;
const selected = computed(() => certificates.value.find(item => String(item.id) === props.certificateId));
const pdfUrl = computed(() => '/api/' + endpoint.value + '/certificates/' + props.certificateId + '/pdf');
const batchUrl = computed(() => {
    const params = new URLSearchParams();
    if (country.value) params.set('country', country.value);
    if (filterType.value) params.set('type', filterType.value);
    return '/api/' + endpoint.value + '/download?' + params;
});

function json(method, data) {
    return { method, body: JSON.stringify(data) };
}

async function run(action) {
    busy.value = true;
    error.value = '';
    try {
        await action();
    } catch (problem) {
        error.value = problem.message;
    } finally {
        busy.value = false;
    }
}

async function loadEvents() {
    events.value = await request('certificate-events');
}

async function loadEvent(id) {
    const result = await request('certificate-events/' + id);
    active.value = result.event;
    certificates.value = result.certificates;
}

function createEvent() {
    return run(async () => {
        const result = await request('certificate-events', json('POST', {
            ...form, ends_on: duration.value === 'single' ? form.starts_on : form.ends_on, issue_date: form.issue_date || null,
        }));
        emit('navigate', eventUrl(result.id));
    });
}

function displayedTypes(event) {
    return Object.keys(types).filter(key => event.certificate_types.includes(key) || Number(event[key]) > 0);
}

/** Valid certificates of an event split by type, for the share bar. */
function shares(event) {
    const counts = displayedTypes(event).map(key => ({ key, count: Number(event[key] ?? 0) }));
    const valid = counts.reduce((sum, item) => sum + item.count, 0);
    return counts.map(item => ({ ...item, percent: valid ? (item.count / valid) * 100 : 0 }));
}

function period(event) {
    return event.starts_on === event.ends_on ? event.starts_on : event.starts_on + ' — ' + event.ends_on;
}

function openDefaults() {
    Object.assign(defaults, {
        certificate_types: [...active.value.certificate_types],
        issue_location: active.value.issue_location, issue_date: active.value.issue_date ?? '',
    });
    editing.value = !editing.value;
}

function saveDefaults() {
    return run(async () => {
        active.value = await request(endpoint.value, json('PATCH', defaults));
        editing.value = false;
        if (!active.value.certificate_types.includes(issuing.value)) issuing.value = '';
        if (activeCounts.value) Object.assign(activeCounts.value, active.value);
        success.value = 'تم حفظ إعدادات الفعالية.';
    });
}

function startIssue(type) {
    issuing.value = type;
    mode.value = 'manual';
    file.value = null;
    success.value = '';
    batch.value = '';
    Object.assign(issue, {
        country: '', recipients: '', participation_role: defaultRoles[type] ?? '', discipline: '', placement: '', winners: podium(),
        issue_location: active.value.issue_location, issue_date: active.value.issue_date ?? '',
    });
}

function switchMode(value) {
    mode.value = value;
    file.value = null;
}

function submit() {
    return run(async () => {
        let result;
        if (mode.value === 'excel') {
            const data = new FormData();
            data.append('workbook', file.value);
            data.append('type', issuing.value);
            data.append('issue_location', issue.issue_location);
            data.append('issue_date', issue.issue_date);
            result = await upload(endpoint.value + '/import', data);
        } else if (issuing.value === 'merit') {
            result = await request(endpoint.value + '/certificates', json('POST', {
                type: 'merit', discipline: issue.discipline, issue_location: issue.issue_location, issue_date: issue.issue_date,
                winners: filledWinners.value.map(winner => ({ ...winner, recipient: winner.recipient.trim() })),
            }));
        } else {
            result = await request(endpoint.value + '/certificates', json('POST', {
                ...issue, type: issuing.value, recipients: issue.recipients.split(/\r?\n/).map(name => name.trim()).filter(Boolean),
            }));
        }
        const imported = mode.value === 'excel';
        batch.value = '/api/' + endpoint.value + '/download?batch_id=' + result.batch_id;
        success.value = 'تم إصدار ' + result.count + ' شهادة.';
        issuing.value = '';
        await Promise.all([loadEvents(), loadEvent(active.value.id)]);
        if (imported) {
            const link = document.createElement('a');
            link.href = batch.value;
            link.download = '';
            document.body.append(link);
            link.click();
            link.remove();
        }
    });
}

function removeCertificate(item) {
    if (!window.confirm('حذف شهادة ' + item.recipient + ' من السجل وإيقاف التحقق منها؟')) return;
    return run(async () => {
        await request(endpoint.value + '/certificates/' + item.id + '/remove', { method: 'DELETE' });
        batch.value = '';
        await Promise.all([loadEvents(), loadEvent(active.value.id)]);
        success.value = 'تم حذف الشهادة.';
    });
}

function changeStatus(item) {
    const restore = Boolean(item.revoked_at);
    const action = restore ? 'إعادة تفعيل' : 'إلغاء';
    if (!window.confirm(action + ' شهادة ' + item.recipient + '؟')) return;
    return run(async () => {
        const path = endpoint.value + '/certificates/' + item.id;
        await request(restore ? path + '/reactivate' : path, { method: restore ? 'POST' : 'DELETE' });
        await Promise.all([loadEvents(), loadEvent(active.value.id)]);
        success.value = 'تم ' + action + ' الشهادة وتحديث صفحة التحقق.';
    });
}

onMounted(() => run(async () => {
    await Promise.all([loadEvents(), props.eventId ? loadEvent(props.eventId) : null]);
}));
</script>

<template>
    <div class="space-y-6">
        <!-- Event list -->
        <template v-if="!eventId">
            <header class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-sm text-muted-foreground">
                    <strong class="text-base text-navy tabular-nums">{{ events.length }}</strong> فعالية، فيها
                    <strong class="text-base text-navy tabular-nums">{{ total }}</strong> شهادة مسجلة
                </p>
                <Button v-if="abilities.write" :aria-expanded="creating" :disabled="busy" @click="creating = !creating">
                    <component :is="creating ? X : Plus" class="size-4" /> {{ creating ? 'إغلاق النموذج' : 'فعالية جديدة' }}
                </Button>
            </header>

            <p v-if="error" role="alert" class="alert">{{ error }}</p>

            <form v-if="creating" class="panel space-y-6 p-5 md:p-6" @submit.prevent="createEvent">
                <h2 class="text-lg font-bold">فعالية جديدة</h2>
                <div class="fields">
                    <label class="sm:col-span-2">اسم الفعالية<input v-model.trim="form.name" required maxlength="180"></label>
                    <label>المكان<input v-model.trim="form.location" required maxlength="140" placeholder="المدينة - البلد"></label>
                    <label>المدة<select v-model="duration"><option value="single">يوم واحد</option><option value="range">عدة أيام</option></select></label>
                    <label>{{ duration === 'single' ? 'التاريخ' : 'تاريخ البداية' }}<input v-model="form.starts_on" required type="date"></label>
                    <label v-if="duration === 'range'">تاريخ النهاية<input v-model="form.ends_on" :min="form.starts_on" required type="date"></label>
                    <label>جهة الإصدار<select v-model="form.issuer"><option v-for="(label, key) in issuers" :key="key" :value="key">{{ label }}</option></select></label>
                    <label>مكان إصدار الشهادات<input v-model.trim="form.issue_location" maxlength="120"></label>
                    <label>تاريخ الإصدار<input v-model="form.issue_date" type="date"><span class="text-xs font-normal text-muted-foreground">اتركه فارغًا ليُستخدم يوم إصدار كل دفعة</span></label>
                </div>
                <fieldset>
                    <legend class="mb-2 text-sm font-semibold">الشهادات المتاحة</legend>
                    <div class="flex flex-wrap gap-2">
                        <label v-for="(label, key) in types" :key="key" class="type-toggle">
                            <input v-model="form.certificate_types" type="checkbox" :value="key">
                            <span class="size-2.5 rounded-full" :style="{ background: typeMeta[key].color }" /> {{ label }}
                        </label>
                    </div>
                </fieldset>
                <div class="flex justify-end border-t pt-5">
                    <Button type="submit" size="lg" :disabled="busy || !form.certificate_types.length">حفظ الفعالية</Button>
                </div>
            </form>

            <section class="panel">
                <div class="flex flex-wrap gap-2 border-b p-4">
                    <div class="relative min-w-56 flex-1">
                        <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input v-model="search" type="search" aria-label="بحث في الفعاليات" placeholder="ابحث باسم الفعالية أو المكان، أو برقم شهادة" class="h-10 ps-9!" />
                    </div>
                    <select v-model="eventYear" aria-label="السنة" class="mt-0! w-auto!">
                        <option value="">كل السنوات</option>
                        <option v-for="year in years" :key="year" :value="year">{{ year }}</option>
                    </select>
                    <select v-model="eventIssuer" aria-label="جهة الإصدار" class="mt-0! w-auto!">
                        <option value="">كل جهات الإصدار</option>
                        <option v-for="(label, key) in issuers" :key="key" :value="key">{{ label }}</option>
                    </select>
                </div>
                <button v-if="searchedCode" type="button" class="flex w-full items-center gap-3 border-b bg-accent/60 px-5 py-3 text-start text-sm hover:bg-accent" :disabled="busy" @click="openCode">
                    <ShieldCheck class="size-4 shrink-0 text-royal" />
                    <span class="flex-1">فتح الشهادة رقم <bdi class="font-bold tabular-nums">{{ searchedCode.country }}-{{ String(searchedCode.id).padStart(5, '0') }}</bdi></span>
                    <ArrowLeft class="size-4 shrink-0 text-muted-foreground" />
                </button>
                <ul v-if="visibleEvents.length" class="divide-y">
                    <li v-for="event in visibleEvents" :key="event.id">
                        <a :href="eventUrl(event.id)" class="event-row" @click.left.exact.prevent="emit('navigate', eventUrl(event.id))">
                            <span class="date-block" aria-hidden="true">
                                <strong>{{ Number(event.starts_on.slice(8, 10)) }}</strong>
                                <span>{{ new Date(event.starts_on + 'T00:00').toLocaleDateString('ar', { month: 'short' }) }} {{ event.starts_on.slice(0, 4) }}</span>
                            </span>
                            <span class="min-w-0 flex-1">
                                <strong class="block text-navy">{{ event.name }}</strong>
                                <span class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground">
                                    <span class="inline-flex items-center gap-1"><MapPin class="size-3.5" />{{ event.location }}</span>
                                    <span class="inline-flex items-center gap-1"><CalendarDays class="size-3.5" /><bdi>{{ period(event) }}</bdi></span>
                                    <span>{{ issuers[event.issuer] }}</span>
                                </span>
                            </span>
                            <span class="hidden w-56 shrink-0 md:block">
                                <span class="flex items-baseline justify-between text-xs text-muted-foreground">
                                    <span><strong class="text-sm text-navy tabular-nums">{{ event.total }}</strong> شهادة</span>
                                    <span v-if="Number(event.revoked)" class="text-destructive">{{ event.revoked }} ملغاة</span>
                                </span>
                                <span class="share-bar mt-1.5" role="img" :aria-label="shares(event).map(item => types[item.key] + ' ' + item.count).join('، ')">
                                    <span v-for="item in shares(event)" :key="item.key" :style="{ width: item.percent + '%', background: typeMeta[item.key].color }" />
                                </span>
                            </span>
                            <ArrowLeft class="size-4 shrink-0 text-muted-foreground" />
                        </a>
                    </li>
                </ul>
                <div v-else class="px-5 py-14 text-center">
                    <Award class="mx-auto size-8 text-muted-foreground/60" />
                    <p class="mt-3 text-sm text-muted-foreground">{{ busy ? 'جارٍ تحميل الفعاليات…' : events.length ? 'لا توجد فعاليات مطابقة للبحث.' : 'أضف أول فعالية لتبدأ بإصدار الشهادات.' }}</p>
                </div>
            </section>
        </template>

        <!-- One certificate -->
        <template v-else-if="certificateId">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <Button as="a" :href="eventUrl(eventId)" variant="outline" @click.left.exact.prevent="emit('navigate', eventUrl(eventId))"><ArrowRight class="size-4" /> {{ active?.name ?? 'العودة للفعالية' }}</Button>
                <div v-if="selected && !selected.revoked_at" class="flex gap-2">
                    <Button as="a" variant="outline" :href="'/c/' + selected.verification_code" target="_blank" rel="noopener"><ShieldCheck class="size-4" /> صفحة التحقق</Button>
                    <Button as="a" :href="pdfUrl" download><Download class="size-4" /> تنزيل PDF</Button>
                </div>
            </div>
            <section class="panel">
                <template v-if="selected && !selected.revoked_at">
                    <div class="border-b p-4 md:px-6">
                        <h1 class="text-lg font-bold text-navy">{{ selected.recipient }}</h1>
                        <p class="text-sm text-muted-foreground">شهادة {{ types[selected.type] }}، {{ countryNames.of(selected.country) }}<template v-if="selected.discipline">، {{ selected.discipline }} ({{ selected.placement }})</template></p>
                    </div>
                    <PdfPreview :key="pdfUrl" :src="pdfUrl" :label="selected.recipient" />
                </template>
                <p v-else class="p-6 text-sm text-muted-foreground">{{ busy ? 'جارٍ فتح الشهادة…' : selected ? 'هذه الشهادة ملغاة، ولا يمكن عرضها أو تنزيلها.' : 'تعذّر العثور على الشهادة.' }}</p>
            </section>
        </template>

        <!-- One event -->
        <template v-else>
            <Button as="a" href="/certificates" variant="ghost" class="-ms-2 text-muted-foreground" @click.left.exact.prevent="emit('navigate', '/certificates')"><ArrowRight class="size-4" /> كل الفعاليات</Button>
            <p v-if="error" role="alert" class="alert">{{ error }}</p>
            <p v-if="!active && busy" class="text-sm text-muted-foreground">جارٍ تحميل الفعالية…</p>

            <template v-if="active">
                <header class="event-hero">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="min-w-0">
                            <h1 class="text-2xl font-bold leading-snug md:text-3xl">{{ active.name }}</h1>
                            <p class="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-sm text-white/80">
                                <span class="inline-flex items-center gap-1.5"><MapPin class="size-4" />{{ active.location }}</span>
                                <span class="inline-flex items-center gap-1.5"><CalendarDays class="size-4" /><bdi>{{ period(active) }}</bdi></span>
                                <span class="inline-flex items-center gap-1.5"><Award class="size-4" />{{ issuers[active.issuer] }}</span>
                            </p>
                        </div>
                        <button v-if="abilities.write" type="button" class="hero-button" :aria-expanded="editing" :disabled="busy" @click="openDefaults"><Settings2 class="size-4" /> {{ editing ? 'إغلاق الإعدادات' : 'إعدادات الفعالية' }}</button>
                    </div>
                    <dl class="figures">
                        <div><dt>الشهادات الصالحة</dt><dd>{{ valid.length }}</dd></div>
                        <div><dt>الدول</dt><dd>{{ validCountries }}</dd></div>
                        <div><dt>ملغاة</dt><dd>{{ activeCounts?.revoked ?? 0 }}</dd></div>
                    </dl>
                    <div v-if="valid.length">
                        <div class="share-bar h-2! bg-white/15!">
                            <span v-for="item in shares(activeCounts ?? active)" :key="item.key" :style="{ width: item.percent + '%', background: item.key === 'merit' ? 'white' : typeMeta[item.key].color }" />
                        </div>
                        <ul class="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-xs text-white/80">
                            <li v-for="item in shares(activeCounts ?? active)" :key="item.key" class="inline-flex items-center gap-1.5">
                                <span class="size-2 rounded-full" :style="{ background: item.key === 'merit' ? 'white' : typeMeta[item.key].color }" />{{ types[item.key] }} <bdi class="tabular-nums">{{ item.count }}</bdi>
                            </li>
                        </ul>
                    </div>
                </header>

                <div v-if="success" role="status" class="flex flex-wrap items-center gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-900">
                    <CheckCircle2 class="size-4 shrink-0" /> {{ success }}
                    <a v-if="batch" :href="batch" class="ms-auto inline-flex items-center gap-1 font-bold underline"><Download class="size-4" /> تنزيل الدفعة</a>
                </div>

                <form v-if="editing" class="panel space-y-5 p-5 md:p-6" @submit.prevent="saveDefaults">
                    <h2 class="text-lg font-bold">إعدادات الفعالية</h2>
                    <div class="fields">
                        <label>مكان الإصدار<input v-model.trim="defaults.issue_location" required maxlength="120"></label>
                        <label>تاريخ الإصدار<input v-model="defaults.issue_date" type="date"></label>
                    </div>
                    <fieldset>
                        <legend class="mb-2 text-sm font-semibold">الشهادات المتاحة للإصدار</legend>
                        <div class="flex flex-wrap gap-2">
                            <label v-for="(label, key) in types" :key="key" class="type-toggle">
                                <input v-model="defaults.certificate_types" type="checkbox" :value="key">
                                <span class="size-2.5 rounded-full" :style="{ background: typeMeta[key].color }" /> {{ label }}
                            </label>
                        </div>
                    </fieldset>
                    <div class="flex justify-end border-t pt-5">
                        <Button type="submit" :disabled="busy || !defaults.certificate_types.length">حفظ الإعدادات</Button>
                    </div>
                </form>

                <section v-if="abilities.approve" aria-labelledby="issue-title" class="space-y-3">
                    <h2 id="issue-title" class="text-lg font-bold">إصدار شهادات</h2>
                    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <button v-for="key in active.certificate_types" :key="key" type="button" class="issue-card" :aria-pressed="issuing === key" :disabled="busy" @click="issuing === key ? issuing = '' : startIssue(key)">
                            <span class="block h-1 w-10 rounded-full" :style="{ background: typeMeta[key].color }" />
                            <strong class="mt-3 block text-navy">شهادة {{ types[key] }}</strong>
                            <span class="mt-1 block text-xs text-muted-foreground">{{ typeMeta[key].hint }}</span>
                        </button>
                    </div>

                    <form v-if="issuing" class="panel space-y-5 p-5 md:p-6" @submit.prevent="submit">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <h3 class="font-bold text-navy">شهادات {{ types[issuing] }} جديدة</h3>
                            <div class="segmented" role="group" aria-label="طريقة الإدخال">
                                <button type="button" :aria-pressed="mode === 'manual'" :disabled="busy" @click="switchMode('manual')"><PenLine class="size-4" /> كتابة الأسماء</button>
                                <button type="button" :aria-pressed="mode === 'excel'" :disabled="busy" @click="switchMode('excel')"><FileSpreadsheet class="size-4" /> ملف Excel</button>
                            </div>
                        </div>

                        <div v-if="mode === 'manual' && issuing === 'merit'" class="space-y-4">
                            <label class="grid max-w-md gap-1 text-sm font-medium">السباق<input v-model.trim="issue.discipline" required maxlength="120" placeholder="مثلًا ضد الساعة فردي - رجال"></label>
                            <fieldset class="overflow-hidden rounded-xl border">
                                <legend class="sr-only">الفائزون</legend>
                                <div v-for="(winner, index) in issue.winners" :key="winner.placement" class="grid items-center gap-3 border-b p-3 last:border-0 sm:grid-cols-[7rem_minmax(0,1fr)_14rem]">
                                    <span class="inline-flex items-center gap-2 text-sm font-bold text-navy"><span class="place" :data-place="index + 1">{{ index + 1 }}</span>{{ winner.placement }}</span>
                                    <input v-model="winner.recipient" maxlength="160" class="mt-0!" :aria-label="'اسم صاحب المركز ' + winner.placement" placeholder="اسم الفائز، أو اتركه فارغًا">
                                    <select v-model="winner.country" class="mt-0!" :required="Boolean(winner.recipient.trim())" :aria-label="'بلد صاحب المركز ' + winner.placement"><option value="">البلد</option><option v-for="item in countries" :key="item.code" :value="item.code">{{ item.name }}</option></select>
                                </div>
                            </fieldset>
                            <p class="text-xs text-muted-foreground">اكتب المراكز التي تريد إصدار شهاداتها فقط، وتُترك البقية فارغة.</p>
                        </div>
                        <div v-else-if="mode === 'manual'" class="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,18rem)]">
                            <label class="grid gap-1 text-sm font-medium">الأسماء
                                <textarea v-model="issue.recipients" required rows="7" placeholder="اسم كل شخص في سطر.&#10;لصفة خاصة اكتب: الاسم - الصفة"></textarea>
                                <span class="text-xs font-normal text-muted-foreground">{{ recipientCount }} اسم، حتى 100 في الدفعة</span>
                            </label>
                            <div class="grid content-start gap-4">
                                <label class="grid gap-1 text-sm font-medium">البلد<select v-model="issue.country" required><option value="">اختر البلد</option><option v-for="item in countries" :key="item.code" :value="item.code">{{ item.name }}</option></select></label>
                                <label class="grid gap-1 text-sm font-medium">الصفة المشتركة<input v-model.trim="issue.participation_role" maxlength="100" placeholder="متسابق، مدرب، حكم…"></label>
                            </div>
                        </div>
                        <div v-else class="space-y-3 rounded-xl border border-dashed bg-muted/40 p-4">
                            <a :href="'/api/' + endpoint + '/templates/' + issuing" class="secondary"><Download class="size-4" /> تنزيل نموذج Excel</a>
                            <label class="grid gap-1 text-sm font-medium">النموذج بعد تعبئته<input type="file" accept=".xlsx" required @change="file = $event.target.files[0] ?? null"></label>
                            <p class="text-xs text-muted-foreground">اكتب رمز البلد من حرفين، مثل <bdi>SY</bdi> لسوريا. يُقرأ أول جدول فقط، وحتى 500 اسم في الملف.<template v-if="issuing !== 'merit'"> إذا تركت الصفة فارغة تُكتب «{{ defaultRoles[issuing] }}».</template></p>
                        </div>

                        <details class="text-sm">
                            <summary class="cursor-pointer font-medium text-muted-foreground">مكان وتاريخ الإصدار: {{ issue.issue_location }}، {{ issue.issue_date || 'يوم الإصدار' }}</summary>
                            <div class="fields mt-3">
                                <label>مكان الإصدار<input v-model.trim="issue.issue_location" required maxlength="120"></label>
                                <label>تاريخ الإصدار<input v-model="issue.issue_date" type="date"></label>
                            </div>
                        </details>
                        <div class="flex flex-wrap justify-end gap-2 border-t pt-5">
                            <Button type="button" variant="ghost" :disabled="busy" @click="issuing = ''">إلغاء</Button>
                            <Button type="submit" size="lg" :disabled="busy || (mode === 'excel' && !file) || (mode === 'manual' && issuing === 'merit' && !filledWinners.length)">{{ mode === 'excel' ? 'إصدار الدفعة وتنزيلها' : 'إصدار الشهادات' }}</Button>
                        </div>
                    </form>
                </section>

                <section class="panel" aria-labelledby="register-title">
                    <div class="flex flex-wrap items-center justify-between gap-3 px-5 pt-5">
                        <div>
                            <h2 id="register-title" class="no-rule text-lg font-bold">سجل الشهادات</h2>
                            <p class="text-xs text-muted-foreground">
                                <template v-if="hasFilters">{{ filtered.length }} من {{ certificates.length }} شهادة مطابقة للتصفية</template>
                                <template v-else>{{ certificates.length }} شهادة، منها {{ certificates.length - valid.length }} ملغاة</template>
                            </p>
                        </div>
                        <Button v-if="filtered.some(item => !item.revoked_at)" as="a" :href="batchUrl" variant="outline"><Download class="size-4" /> تنزيل {{ hasFilters ? 'النتائج' : 'الكل' }} ZIP</Button>
                    </div>

                    <div class="register-toolbar">
                        <div class="relative min-w-60 flex-1">
                            <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input v-model="certificateSearch" type="search" aria-label="بحث في الشهادات" placeholder="ابحث بالاسم أو رقم الشهادة، مثل SY-00042" class="h-10 ps-9!" />
                        </div>
                        <select v-model="country" aria-label="البلد" class="mt-0! w-auto!"><option value="">كل البلدان</option><option v-for="code in represented" :key="code" :value="code">{{ countryNames.of(code) }}</option></select>
                        <select v-model="filterType" aria-label="نوع الشهادة" class="mt-0! w-auto!"><option value="">كل الأنواع</option><option v-for="key in displayedTypes(activeCounts ?? active)" :key="key" :value="key">{{ types[key] }}</option></select>
                        <div class="segmented" role="group" aria-label="حالة الشهادة">
                            <button v-for="[value, label] in [['', 'الكل'], ['valid', 'صالحة'], ['revoked', 'ملغاة']]" :key="value" type="button" :aria-pressed="filterStatus === value" @click="filterStatus = value">{{ label }}</button>
                        </div>
                        <Button v-if="hasFilters" variant="ghost" size="sm" @click="clearFilters"><FilterX class="size-4" /> مسح التصفية</Button>
                    </div>

                    <div v-if="filtered.length" class="max-h-[70vh] overflow-auto border-t">
                        <table class="register w-full min-w-[56rem] text-sm">
                            <thead>
                                <tr>
                                    <th v-for="column in registerColumns" :key="column.key" :aria-sort="sortKey === column.key ? (sortDirection === 'asc' ? 'ascending' : 'descending') : 'none'">
                                        <button type="button" class="sort-button" @click="sortBy(column.key)">
                                            {{ column.label }}
                                            <ChevronUp v-if="sortKey === column.key && sortDirection === 'asc'" class="size-3.5" />
                                            <ChevronDown v-else-if="sortKey === column.key" class="size-3.5" />
                                            <ArrowUpDown v-else class="size-3.5 opacity-40" />
                                        </button>
                                    </th>
                                    <th>الحالة</th>
                                    <th><span class="sr-only">الإجراءات</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in shown" :key="item.id" :class="{ revoked: item.revoked_at }">
                                    <td><bdi class="code">{{ fileCode(item) }}</bdi></td>
                                    <td class="max-w-72">
                                        <a v-if="!item.revoked_at" :href="previewUrl(item.id)" class="font-semibold text-navy hover:underline" @click.left.exact.prevent="emit('navigate', previewUrl(item.id))">{{ item.recipient }}</a>
                                        <span v-else class="font-semibold text-muted-foreground">{{ item.recipient }}</span>
                                        <span class="block truncate text-xs text-muted-foreground">{{ item.type === 'merit' ? item.discipline : item.participation_role }}</span>
                                    </td>
                                    <td class="whitespace-nowrap">{{ countryNames.of(item.country) }}</td>
                                    <td class="whitespace-nowrap">
                                        <span class="type-pill" :style="{ '--type': typeMeta[item.type].color }">{{ types[item.type] }}</span>
                                        <span v-if="item.type === 'merit'" class="ms-1.5 inline-flex items-center gap-1 text-xs text-muted-foreground">
                                            <span v-if="rankOf(item.placement)" class="place size-4! text-[0.6rem]!" :data-place="rankOf(item.placement)">{{ rankOf(item.placement) }}</span>{{ item.placement }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap"><bdi class="tabular-nums">{{ item.issue_date }}</bdi></td>
                                    <td><span class="status" :class="item.revoked_at ? 'status-revoked' : 'status-valid'">{{ item.revoked_at ? 'ملغاة' : 'صالحة' }}</span></td>
                                    <td>
                                        <div class="flex justify-end gap-0.5">
                                            <Button v-if="!item.revoked_at" as="a" :href="previewUrl(item.id)" variant="ghost" size="icon-sm" :aria-label="'عرض شهادة ' + item.recipient" title="عرض" @click.left.exact.prevent="emit('navigate', previewUrl(item.id))"><Eye /></Button>
                                            <Button v-if="!item.revoked_at" as="a" :href="'/api/' + endpoint + '/certificates/' + item.id + '/pdf'" download variant="ghost" size="icon-sm" :aria-label="'تنزيل شهادة ' + item.recipient" title="تنزيل PDF"><Download /></Button>
                                            <Button as="a" :href="'/c/' + item.verification_code" target="_blank" rel="noopener noreferrer" variant="ghost" size="icon-sm" :aria-label="'التحقق من شهادة ' + item.recipient" title="صفحة التحقق"><ShieldCheck /></Button>
                                            <template v-if="abilities.manage_users">
                                                <span class="mx-1 w-px self-stretch bg-border" aria-hidden="true" />
                                                <Button variant="ghost" size="icon-sm" :class="item.revoked_at ? 'text-emerald-700' : 'text-amber-700'" :disabled="busy" :aria-label="(item.revoked_at ? 'إعادة تفعيل شهادة ' : 'إلغاء شهادة ') + item.recipient" :title="item.revoked_at ? 'إعادة تفعيل' : 'إلغاء'" @click="changeStatus(item)"><RotateCcw v-if="item.revoked_at" /><Ban v-else /></Button>
                                                <Button variant="ghost" size="icon-sm" class="text-destructive" :disabled="busy" :aria-label="'حذف شهادة ' + item.recipient" title="حذف" @click="removeCertificate(item)"><Trash2 /></Button>
                                            </template>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <div v-if="sorted.length > shown.length" class="flex items-center justify-between gap-3 border-t px-5 py-3 text-xs text-muted-foreground">
                        <span>عرض {{ shown.length }} من {{ sorted.length }}</span>
                        <Button variant="outline" size="sm" @click="shownCount += pageSize">عرض {{ Math.min(pageSize, sorted.length - shown.length) }} أخرى</Button>
                    </div>
                    <div v-if="!filtered.length" class="border-t px-5 py-12 text-center">
                        <Award class="mx-auto size-8 text-muted-foreground/60" />
                        <p class="mt-3 text-sm text-muted-foreground">{{ certificates.length ? 'لا توجد شهادات مطابقة للتصفية.' : 'لم تُصدر شهادات لهذه الفعالية بعد.' }}</p>
                        <Button v-if="hasFilters" variant="link" size="sm" class="mt-1" @click="clearFilters">مسح التصفية</Button>
                    </div>
                </section>
            </template>
        </template>
    </div>
</template>

<style scoped>
@reference "../../css/app.css";
.fields { @apply grid gap-4 sm:grid-cols-2 lg:grid-cols-3; }
.fields label { @apply grid gap-1 text-sm font-medium; }
.type-toggle { @apply inline-flex cursor-pointer items-center gap-2 rounded-full border bg-card px-3.5 py-1.5 text-sm; }
.type-toggle:has(input:checked) { @apply border-navy bg-accent font-semibold; }
.event-row { @apply flex items-center gap-4 px-4 py-3.5 transition-colors hover:bg-accent/60 md:px-5; }
.date-block { @apply grid w-16 shrink-0 place-items-center rounded-lg border bg-card py-1.5 text-center leading-tight text-navy; }
.date-block strong { @apply text-xl tabular-nums; }
.date-block span { @apply text-[0.65rem] text-muted-foreground; }
.share-bar { @apply flex h-1.5 w-full gap-0.5 overflow-hidden rounded-full bg-muted; }
.share-bar > span { @apply h-full; }
.event-hero { @apply space-y-6 rounded-2xl bg-navy p-6 text-white md:p-8; background-image: radial-gradient(circle at 0% 0%, rgb(27 114 204 / 0.45), transparent 55%); }
.hero-button { @apply inline-flex items-center gap-2 rounded-lg border border-white/25 px-3 py-2 text-sm font-semibold hover:bg-white/10 disabled:opacity-50; }
.figures { @apply grid grid-cols-3 gap-px overflow-hidden rounded-xl bg-white/15; }
.figures > div { @apply bg-navy px-4 py-3; }
.figures dt { @apply text-xs text-white/70; }
.figures dd { @apply text-3xl font-bold tabular-nums; }
.issue-card { @apply rounded-xl border bg-card p-4 text-start transition-colors hover:border-royal disabled:opacity-50; }
.issue-card[aria-pressed="true"] { @apply border-royal bg-accent ring-1 ring-royal; }
.place { @apply grid size-6 place-items-center rounded-full bg-muted text-xs tabular-nums; }
.place[data-place="1"] { @apply bg-[#c9a227] text-white; }
.place[data-place="2"] { @apply bg-[#9aa5b5] text-white; }
.place[data-place="3"] { @apply bg-[#b06a3b] text-white; }
.register-toolbar { @apply flex flex-wrap items-center gap-2 px-5 pt-4 pb-4; }
.register thead th { @apply sticky top-0 z-10 border-b bg-muted px-4 py-2.5 text-xs font-medium whitespace-nowrap text-muted-foreground; }
.register tbody td { @apply border-b px-4 py-2.5 align-middle; }
.register tbody tr:last-child td { @apply border-b-0; }
.register tbody tr:hover { @apply bg-accent/50; }
.register tbody tr.revoked { @apply bg-red-50/30; }
.sort-button { @apply inline-flex items-center gap-1 rounded hover:text-navy; }
.code { @apply rounded-md bg-muted px-1.5 py-0.5 text-xs font-semibold tabular-nums tracking-wide text-navy; }
.type-pill { @apply inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-xs font-medium; }
.type-pill::before { content: ""; @apply size-1.5 rounded-full; background: var(--type); }
.status { @apply inline-flex items-center gap-1.5 text-xs font-medium; }
.status::before { content: ""; @apply size-1.5 rounded-full; }
.status-valid { @apply text-emerald-700; }
.status-valid::before { @apply bg-emerald-500; }
.status-revoked { @apply text-red-700; }
.status-revoked::before { @apply bg-red-500; }
.segmented { @apply inline-flex rounded-lg border bg-card p-1; }
.segmented button { @apply inline-flex items-center gap-2 rounded-md px-3 py-1.5 text-sm font-medium text-muted-foreground; }
.segmented button[aria-pressed="true"] { @apply bg-royal text-white; }
</style>
