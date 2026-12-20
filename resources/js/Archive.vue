<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { SidebarInset, SidebarProvider, SidebarTrigger } from '@/components/ui/sidebar';
import { Separator } from '@/components/ui/separator';
import { ChevronDown, LogOut } from '@lucide/vue';
import AppSidebar from '@/components/AppSidebar.vue';
import HomePage from '@/pages/HomePage.vue';
import CertificatesPage from '@/pages/CertificatesPage.vue';
import DecisionsPage from '@/pages/DecisionsPage.vue';
import TwoFactorSetup from '@/components/TwoFactorSetup.vue';
import LoginPage from '@/pages/LoginPage.vue';
import { appendRecordFilters } from '@/list-preferences';
import RecordList from '@/pages/RecordList.vue';
import RecordDetail from '@/pages/RecordDetail.vue';
import IncomingForm from '@/pages/IncomingForm.vue';
import SignersPage from '@/pages/SignersPage.vue';
import DeadlinesPage from '@/pages/DeadlinesPage.vue';
import AlertsPage from '@/pages/AlertsPage.vue';
import SystemSettingsPage from '@/pages/SystemSettingsPage.vue';
import StatsPage from '@/pages/StatsPage.vue';
import UsersPage from '@/pages/UsersPage.vue';
import TokensPage from '@/pages/TokensPage.vue';
import DocumentDraft from './DocumentDraft.vue';
import OrganizationDirectory from './OrganizationDirectory.vue';
import { recordPayload, request, upload } from '@/api';
import { labels, recordUrl } from '@/archive-labels';

const props = defineProps({ authenticated: Boolean, siteUrl: { type: String, default: '' } });

// null until the first loadScreen() settles, so a deep link never flashes the home page first.
const screen = ref(null); // null | home | list | record | incoming | draft | organizations | signers | deadlines | alerts | stats | users | tokens
const type = ref('incoming');
const filterKeys = ['q', 'sort', 'date_from', 'date_to', 'organization_id', 'status', 'received_via', 'year', 'number', 'tag_id', 'record_tag_id', 'has_attachments', 'follow_up', 'organization_tag_ids', 'record_tag_ids'];
const multiFilters = ['organization_tag_ids', 'record_tag_ids'];
const emptyFilters = () => Object.fromEntries(filterKeys.map(key => [key, multiFilters.includes(key) ? [] : '']));
const filters = ref(emptyFilters());
const tags = ref([]);
const recordTags = ref([]);
const records = ref(null);
const activeRecord = ref(null);
const documentDraft = ref(null);
const organizations = ref([]);
const signers = ref([]);
const deadlines = ref([]);
const error = ref('');
const busy = ref(false);
const me = ref(null);
const alertCount = ref(0);
const tokenUser = ref(null);
const certificateEventId = ref(null);
const certificateId = ref(null);
const decisionId = ref(null);
const decisionEditing = ref(false);
const userMenu = ref(false);
const roleNames = { admin: 'مدير النظام', approver: 'معتمد', clerk: 'مدخل بيانات', viewer: 'اطلاع' };
const roleText = computed(() => (me.value?.roles ?? []).map(role => roleNames[role] ?? role).join('، '));
let pendingLocation = null;

const current = computed(() => ({
    list: type.value, record: type.value, incoming: 'incoming', draft: type.value,
}[screen.value] ?? screen.value ?? ''));

const titles = { home: 'الرئيسية', organizations: 'الجهات والوسوم', signers: 'الموقعين', deadlines: 'المواعيد', alerts: 'التنبيهات', stats: 'الإحصائيات', users: 'المستخدمون', tokens: 'رموز الوصول', 'system-settings': 'إعدادات النظام', certificates: 'البطولات والفعاليات', decisions: 'قرارات المكتب التنفيذي' };
const crumb = computed(() => {
    if (screen.value === null) return [];
    if (titles[screen.value]) return [titles[screen.value]];
    const section = labels[type.value];
    if (screen.value === 'record') return [section, activeRecord.value?.record.registration_number ?? activeRecord.value?.record.incoming_number ?? 'تفاصيل'];
    if (screen.value === 'incoming') return [section, 'وارد جديد'];
    if (screen.value === 'draft') return [section, documentDraft.value?.record ? 'تعديل المسودة' : (type.value === 'circular' ? 'تعميم جديد' : 'صادر جديد')];
    return [section];
});

let queue = Promise.resolve();

/**
 * Runs an action with busy/error handling. A page that loads its own data calls this while it is being
 * opened, i.e. while the navigation that opens it is still running: such a call waits its turn instead
 * of being dropped (buttons are disabled while busy, so this does not allow double submits).
 */
async function run(action) {
    const turn = queue.then(() => runNow(action));
    queue = turn;
    return turn;
}

async function runNow(action) {
    busy.value = true;
    error.value = '';
    try {
        await action();
    } catch (failure) {
        error.value = failure.message;
    } finally {
        busy.value = false;
        if (pendingLocation) {
            const location = pendingLocation;
            pendingLocation = null;
            restoreLocation(location);
        }
    }
}

function listUrl(page = 1) {
    const params = new URLSearchParams();
    appendRecordFilters(params, filters.value);
    if (page > 1) params.set('page', page);
    const query = params.toString();
    return '/records/' + type.value + (query ? '?' + query : '');
}

function updateLocation(path, mode = 'push') {
    if (pendingLocation || path === window.location.pathname + window.location.search) return;
    window.history[mode === 'replace' ? 'replaceState' : 'pushState'](null, '', path);
}

async function showRecord(id, recordType = null) {
    const detail = await request('records/' + id);
    if (!detail) return;
    if (recordType && detail.record.record_type !== recordType) throw new Error('المعاملة لا تنتمي إلى هذا القسم.');
    type.value = detail.record.record_type;
    if (detail.record.record_type === 'circular' || !organizations.value.length) organizations.value = await request('organizations') ?? [];
    activeRecord.value = detail;
    screen.value = 'record';
}

async function loadScreen(url) {
    const path = url.pathname;
    const record = path.match(/^\/records\/(?:(incoming|outgoing|circular)\/)?(\d+)(\/edit)?$/);
    const newRecord = path.match(/^\/records\/(incoming|outgoing|circular)\/new$/);

    if (record && !record[3]) {
        await showRecord(record[2], record[1]);
    } else if (record || newRecord) {
        const [directory, people, detail] = await Promise.all([
            request('organizations'),
            newRecord?.[1] === 'incoming' ? [] : request('outgoing/signers'),
            record ? request('records/' + record[2]) : null,
        ]);
        if (record && (!detail || !['outgoing', 'circular'].includes(detail.record.record_type)
            || (record[1] && detail.record.record_type !== record[1]))) {
            throw new Error('لا يمكن تعديل هذه المعاملة.');
        }
        if (detail?.record.record_type === 'outgoing') {
            const user = me.value ?? await request('me');
            if (!user?.abilities?.edit_record_content) throw new Error('تعديل الصادر من صلاحية مدير النظام فقط.');
            if (detail.record.issued_at || detail.record.registration_number || detail.record.approval_status !== 'draft') {
                throw new Error('افتح تفاصيل الصادر لتعديل بياناته.');
            }
        }
        organizations.value = directory ?? [];
        signers.value = people ?? [];
        type.value = detail?.record.record_type ?? newRecord[1];
        if (type.value === 'incoming') {
            screen.value = 'incoming';
        } else {
            documentDraft.value = { type: type.value, record: detail?.record ?? null, tagIds: (detail?.tags ?? []).map(tag => tag.id) };
            screen.value = 'draft';
        }
    } else if (path === '/organizations') {
        await loadDirectory();
        screen.value = 'organizations';
    } else if (path === '/signers') {
        screen.value = 'signers';
    } else if (/^\/decisions(?:\/(?:\d+(?:\/edit)?|new))?$/.test(path)) {
        decisionId.value = path.split('/')[2] ?? null;
        decisionEditing.value = path.endsWith('/edit');
        screen.value = 'decisions';
    } else if (/^\/certificates(?:\/\d+){0,2}$/.test(path)) {
        certificateEventId.value = path.split('/')[2] ?? null;
        certificateId.value = path.split('/')[3] ?? null;
        screen.value = 'certificates';
    } else if (['/alerts', '/stats', '/users', '/tokens', '/system-settings'].includes(path)) {
        tokenUser.value = url.searchParams.get('user');
        screen.value = path.slice(1);
    } else if (path === '/deadlines') {
        await loadDeadlines();
        screen.value = 'deadlines';
    } else if (path.startsWith('/records')) {
        const listType = path.split('/').pop();
        type.value = Object.hasOwn(labels, listType) ? listType : 'incoming';
        filters.value = Object.fromEntries(filterKeys.map(key => [key, multiFilters.includes(key) ? url.searchParams.getAll(key + '[]') : url.searchParams.get(key) ?? '']));
        const page = Number(url.searchParams.get('page'));
        const params = new URLSearchParams({ type: type.value, page: Number.isSafeInteger(page) && page > 0 ? page : 1 });
        appendRecordFilters(params, filters.value);
        const [list, directory] = await Promise.all([
            request('records?' + params),
            organizations.value.length ? organizations.value : request('organizations'),
        ]);
        records.value = list;
        organizations.value = directory ?? [];
        screen.value = 'list';
    } else {
        screen.value = 'home';
    }
}

function navigate(path) {
    return run(async () => {
        await loadScreen(new URL(path, window.location.origin));
        updateLocation(path);
        document.querySelector('[data-slot=sidebar-inset]')?.scrollTo?.({ top: 0 });
        window.scrollTo({ top: 0 });
    });
}

function restoreLocation(location = window.location.href) {
    if (!props.authenticated) return;
    if (busy.value) {
        pendingLocation = location;
        return;
    }
    return run(() => loadScreen(new URL(location)));
}

const restoreHistory = () => restoreLocation();
const search = (page = 1) => navigate(listUrl(page));
const showList = () => search(records.value?.data?.[0]?.record_type === type.value ? records.value.current_page : 1);
const openRecord = (id, recordType) => navigate(recordUrl(recordType, id));
const startCreate = recordType => navigate('/records/' + recordType + '/new');
const editDocument = record => navigate(recordUrl(record.record_type, record.id) + '/edit');

function cancelDocument() {
    const record = documentDraft.value.record;
    return record ? openRecord(record.id, documentDraft.value.type) : search();
}

async function loadDeadlines() {
    deadlines.value = await request('deadlines') ?? [];
}

async function loadDirectory() {
    [organizations.value, tags.value] = await Promise.all([request('organizations'), request('organization-tags')]);
}

async function createOrganization(name, tagIds) {
    const created = await request('organizations', { method: 'POST', body: JSON.stringify({ name, tag_ids: tagIds }) });
    if (created) {
        organizations.value = [...organizations.value, { id: created.id, name, tags: tags.value.filter(tag => tagIds.includes(tag.id)) }]
            .sort((left, right) => left.name.localeCompare(right.name, 'ar'));
    }
    return created;
}

function saveRecord(path, method, { record_tag_ids: tagIds, ...data }, recordType, extras = []) {
    return run(async () => {
        const result = await request(path, { method, body: recordPayload(data) });
        if (!result) return;
        if (Array.isArray(tagIds)) {
            await request('records/' + result.id + '/tags', { method: 'PUT', body: JSON.stringify({ tag_ids: tagIds }) });
        }
        const failed = [];
        for (const item of extras) {
            const body = new FormData();
            body.append('file', item.file);
            body.append('attachment_role', item.role);
            await upload('records/' + result.id + '/attachments', body).catch(() => failed.push(item.file.name));
        }
        await showRecord(result.id);
        updateLocation(recordUrl(recordType, result.id), 'replace');
        if (failed.length) error.value = 'حُفظ الوارد، لكن تعذر رفع: ' + failed.join('، ');
    });
}

/** The first main PDF goes with the record itself; every other file is uploaded right after. */
function saveIncoming({ files = [], ...data }) {
    const ready = files.filter(item => item.status === 'ready');
    const main = ready.find(item => item.role === 'main' && item.type === 'application/pdf');
    return saveRecord('records/incoming', 'POST', { ...data, pdf: main?.file ?? null }, 'incoming', ready.filter(item => item !== main));
}

function recordDeleted(recordType) {
    activeRecord.value = null;
    type.value = recordType;
    return search();
}

function saveDocument(data) {
    const { type: recordType, record } = documentDraft.value;
    return saveRecord('records/' + recordType + (record ? '/' + record.id : ''), record ? 'PUT' : 'POST', data, recordType);
}

function saveSigner(body, done) {
    return run(async () => {
        const result = await request('outgoing/signers', { method: 'POST', body });
        if (!result) return;
        signers.value = await request('outgoing/signers') ?? [];
        done(result.id);
    });
}

function saveOrganization({ id, name, tag_ids, is_arab_federation }, reset) {
    return run(async () => {
        await request('organizations' + (id ? '/' + id : ''), { method: id ? 'PATCH' : 'POST', body: JSON.stringify({ name, tag_ids, is_arab_federation }) });
        reset();
        await loadDirectory();
    });
}

function saveTag(name, reset) {
    return run(async () => {
        await request('organization-tags', { method: 'POST', body: JSON.stringify({ name }) });
        reset();
        tags.value = await request('organization-tags');
    });
}

const twoFactor = ref(false);
function login(credentials) {
    return run(async () => {
        const result = await request('login', { method: 'POST', body: JSON.stringify(credentials) });
        if (result?.two_factor) {
            twoFactor.value = true;
            return;
        }
        window.location.reload();
    });
}
function loginWithCode(code) {
    return run(async () => {
        // An expired sign-in answers 419, which reloads the page back to the password step.
        await request('login/two-factor', { method: 'POST', body: JSON.stringify({ code }) });
        window.location.reload();
    });
}

function logout() {
    return run(async () => {
        await request('logout', { method: 'POST' });
        window.location.reload();
    });
}

onMounted(() => {
    if (!props.authenticated) return;
    window.addEventListener('popstate', restoreHistory);
    run(async () => {
        const [, availableTags, availableRecordTags, user] = await Promise.all([loadScreen(new URL(window.location.href)),
            request('organization-tags'), request('record-tags').catch(() => []), request('me').catch(() => null)]);
        me.value = user;
        refreshAlerts();
        tags.value = availableTags ?? [];
        recordTags.value = availableRecordTags ?? [];
    }).then(() => {
        // run() swallows failures into `error`; never leave the user on the loading skeleton.
        if (screen.value === null) screen.value = 'home';
    });
});

function addRecordTag(tag) {
    recordTags.value = [...recordTags.value, tag].sort((left, right) => left.name.localeCompare(right.name, 'ar'));
}

/** The sidebar badge: open deadlines that are overdue or due soon. */
function refreshAlerts() {
    request('alerts').then(summary => { alertCount.value = summary?.counts?.total ?? 0; }).catch(() => {});
}

onUnmounted(() => window.removeEventListener('popstate', restoreHistory));
</script>

<template>
    <LoginPage v-if="!authenticated" :busy="busy" :error="error" :site-url="siteUrl" :two-factor="twoFactor"
        @login="login" @two-factor="loginWithCode" @cancel-two-factor="twoFactor = false; error = ''" />

    <SidebarProvider v-else>
        <AppSidebar :current="current" :me="me" :alert-count="alertCount" @navigate="navigate" />
        <SidebarInset class="min-w-0 bg-transparent">
            <header class="topbar">
                <SidebarTrigger class="-ms-1" aria-label="إظهار القائمة" />
                <Separator orientation="vertical" class="mx-1 !h-5" />
                <nav aria-label="مسار الصفحة" class="topbar__crumb">
                    <template v-for="(part, index) in crumb" :key="index">
                        <span v-if="index" aria-hidden="true">/</span>
                        <a v-if="index === 0 && crumb.length > 1" :href="'/records/' + type" @click.left.exact.prevent="search()">{{ part }}</a>
                        <span v-else :class="{ 'topbar__title': index === crumb.length - 1 }">{{ part }}</span>
                    </template>
                </nav>
                <span v-if="busy" class="ms-auto size-2 animate-pulse rounded-full bg-royal" aria-label="جارٍ التحميل"></span>
                <div class="relative" :class="{ 'ms-auto': !busy }">
                    <button type="button" class="flex items-center gap-2 rounded-full border bg-white py-1 ps-1 pe-3 text-start transition hover:bg-muted/50"
                        :aria-expanded="userMenu" aria-haspopup="menu" @click="userMenu = !userMenu">
                        <span class="grid size-8 place-items-center rounded-full bg-navy text-sm font-bold text-white">{{ me?.name?.charAt(0) ?? '…' }}</span>
                        <span class="hidden leading-tight sm:block">
                            <b class="block max-w-40 truncate text-sm">{{ me?.name ?? '' }}</b>
                            <small class="block max-w-40 truncate text-xs text-muted-foreground">{{ roleText }}</small>
                        </span>
                        <ChevronDown class="size-4 text-muted-foreground" />
                    </button>
                    <div v-if="userMenu" class="fixed inset-0 z-30" @click="userMenu = false"></div>
                    <div v-if="userMenu" role="menu" class="absolute end-0 top-full z-40 mt-2 w-56 rounded-xl border bg-white p-1.5 shadow-lg">
                        <div class="border-b px-3 py-2 text-sm">
                            <b class="block truncate">{{ me?.name }}</b>
                            <span class="block truncate text-xs text-muted-foreground" dir="ltr">{{ me?.email }}</span>
                        </div>
                        <button type="button" role="menuitem" class="mt-1 flex w-full items-center gap-2 rounded-lg px-3 py-2 text-sm text-red-700 hover:bg-red-50"
                            :disabled="busy" @click="userMenu = false; logout()">
                            <LogOut class="size-4" /> تسجيل الخروج
                        </button>
                    </div>
                </div>
            </header>

            <main class="page">
                <TwoFactorSetup v-if="me?.needs_two_factor_setup" :run="run" />
                <p v-if="error" role="alert" class="alert mb-5">{{ error }}</p>

                <div v-if="screen === null" class="space-y-4" aria-busy="true" aria-label="جارٍ التحميل">
                    <div class="panel h-20 animate-pulse bg-muted/50"></div>
                    <div class="panel h-40 animate-pulse bg-muted/50"></div>
                    <div class="panel h-40 animate-pulse bg-muted/50"></div>
                </div>
                <HomePage v-else-if="screen === 'home'" :me="me" @navigate="navigate" />
                <RecordList v-else-if="screen === 'list'" :user-id="me?.id" v-model:filters="filters" :record-tags="recordTags" :organizations="organizations"
                    :type="type" :records="records" :tags="tags" :busy="busy"
                    @search="search" @open="openRecord" @create="startCreate" />
                <RecordDetail v-else-if="screen === 'record' && activeRecord" :key="activeRecord.record.id"
                    :detail="activeRecord" :organizations="organizations" :busy="busy" :run="run" :me="me"
                    :record-tags="recordTags" @tag-created="addRecordTag"
                    @update="detail => activeRecord = detail" @open="openRecord" @edit="editDocument" @back="showList" @deleted="recordDeleted" />
                <IncomingForm v-else-if="screen === 'incoming'" :organizations="organizations" :tags="tags"
                    :record-tags="recordTags" @tag-created="addRecordTag"
                    :create-organization="createOrganization" :busy="busy" @save="saveIncoming" @cancel="search()" />
                <DocumentDraft v-else-if="screen === 'draft' && documentDraft" :key="documentDraft.record?.id ?? documentDraft.type"
                    :type="documentDraft.type" :record="documentDraft.record" :organizations="organizations" :signers="signers" :busy="busy"
                    :record-tags="recordTags" :initial-tag-ids="documentDraft.tagIds" @tag-created="addRecordTag"
                    :tags="tags" :create-organization="createOrganization" @save="saveDocument" @cancel="cancelDocument" @signer="saveSigner" />
                <OrganizationDirectory v-else-if="screen === 'organizations'" :items="organizations" :tags="tags" :busy="busy" :run="run" :reload="loadDirectory"
                    @save="saveOrganization" @tag="saveTag" @close="navigate('/')" />
                <SignersPage v-else-if="screen === 'signers'" :busy="busy" :run="run" />
                <AlertsPage v-else-if="screen === 'alerts'" :busy="busy" :run="run" @open="openRecord" />
                <SystemSettingsPage v-else-if="screen === 'system-settings' && me?.abilities?.manage_users" :busy="busy" :run="run" />
                <DecisionsPage v-else-if="screen === 'decisions'" :key="(decisionId ?? 'decisions') + (decisionEditing ? '-edit' : '')" :me="me" :decision-id="decisionId" :editing="decisionEditing" @navigate="navigate" />
                <CertificatesPage v-else-if="screen === 'certificates'" :key="certificateEventId ?? 'events'" :me="me" :event-id="certificateEventId" :certificate-id="certificateId" @navigate="navigate" />
                <StatsPage v-else-if="screen === 'stats'" :busy="busy" :run="run" @navigate="navigate" />
                <UsersPage v-else-if="screen === 'users'" :busy="busy" :run="run" :me="me" @navigate="navigate" />
                <TokensPage v-else-if="screen === 'tokens'" :key="tokenUser ?? 'tokens'" :busy="busy" :run="run" :me="me" :initial-user="tokenUser" />
                <DeadlinesPage v-else-if="screen === 'deadlines'" :deadlines="deadlines" :busy="busy" :run="run" :reload="loadDeadlines" @open="openRecord" />
            </main>
            <footer class="app-footer">
                © {{ new Date().getFullYear() }} جميع الحقوق محفوظة ·
                <a v-if="siteUrl" :href="siteUrl" target="_blank" rel="noopener">المنظمة</a>
                <span v-else>المنظمة</span>
            </footer>
        </SidebarInset>
    </SidebarProvider>
</template>
