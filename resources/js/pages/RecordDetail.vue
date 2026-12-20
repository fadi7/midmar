<script setup>
import { defineAsyncComponent, computed, ref, watch } from 'vue';
import { ArrowRight, Bot, Building2, CalendarClock, CheckCircle2, Circle, Download, ExternalLink, Eye, Link2, X, FileText, Hash, Inbox, Undo2, Clock3, Megaphone, MessageSquareReply, Paperclip, PenLine, Send, ShieldCheck, StickyNote, Tag, Trash2 } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import StatusBadge from '@/components/StatusBadge.vue';
import DeadlinePanel from '@/DeadlinePanel.vue';
import { fileSize, request, upload } from '@/api';
import AttachmentUploader from '@/components/AttachmentUploader.vue';
import RecordLinkPicker from '@/components/RecordLinkPicker.vue';
import RecordTagPicker from '@/components/RecordTagPicker.vue';
const PdfPreview = defineAsyncComponent(() => import('@/components/PdfPreview.vue'));
const RichEditor = defineAsyncComponent(() => import('@/components/RichEditor.vue'));
import { preferenceKey, readPreference } from '@/list-preferences';
import OrganizationCombobox from '@/components/OrganizationCombobox.vue';
import { plainText, renderRich } from '@/rich-text';
import { eventLabels, fieldLabels, labels, recordUrl, statusAction, statuses } from '@/archive-labels';

const props = defineProps({
    detail: { type: Object, required: true },
    organizations: { type: Array, default: () => [] },
    busy: Boolean,
    /** Runs an async action with the shell's busy/error handling. */
    run: { type: Function, required: true },
    /** The signed-in user (/api/me): decides which actions are offered. */
    me: { type: Object, default: null },
    /** All record tags, for the tag picker. */
    recordTags: { type: Array, default: () => [] },
});
const emit = defineEmits(['update', 'open', 'edit', 'back', 'deleted', 'tag-created']);

const record = computed(() => props.detail.record);
const favoritesKey = computed(() => preferenceKey(props.me?.id, 'favorites'));
const favorites = ref([]);
watch(favoritesKey, key => { favorites.value = readPreference(key); }, { immediate: true });
const isFavorite = computed(() => favorites.value.some(item => item.id === record.value.id));
function toggleFavorite() {
    const next = favorites.value.filter(item => item.id !== record.value.id);
    if (!isFavorite.value) next.unshift({ id: record.value.id, type: record.value.record_type, subject: record.value.subject });
    favorites.value = next.slice(0, 30);
    localStorage.setItem(favoritesKey.value, JSON.stringify(favorites.value));
}
const action = computed(() => statusAction(record.value));
const missingDocumentPdf = computed(() => record.value.record_type !== 'incoming'
    && !props.detail.attachments?.some(file => file.attachment_role === 'main' && file.media_type === 'application/pdf'));

const note = ref('');
const contentDraft = ref(null);

function editContent() {
    contentDraft.value = { subject: record.value.subject, body: record.value.body ?? '' };
    if (record.value.record_type !== 'circular') {
        contentDraft.value.organization_id = record.value.organization_id ?? null;
    }
}
const saveContent = () => act(async () => {
    await request('records/' + record.value.id + '/content', {
        method: 'PATCH', body: JSON.stringify(contentDraft.value),
    });
    contentDraft.value = null;
});
const issueConfirmation = ref(false);
const stampLanguage = ref('ar');
const omitStamp = ref(false);

// What the signed-in user may do (the server checks again).
const can = computed(() => props.me?.abilities ?? {});
const approval = computed(() => record.value.approval_status ?? 'draft');
const editAsOutgoingDraft = computed(() => record.value.record_type === 'outgoing'
    && approval.value === 'draft' && !record.value.registration_number && !record.value.issued_at);
function editRecord() {
    if (editAsOutgoingDraft.value) emit('edit', record.value);
    else editContent();
}
const chosenNumber = ref('');
const returning = ref(false);
const returnNote = ref('');
const renumbering = ref(false);
const renumberError = ref('');

const typeIcons = { incoming: Inbox, outgoing: Send, circular: Megaphone };
const typeWords = { incoming: 'وارد', outgoing: 'صادر', circular: 'تعميم' };
const viewableTypes = ['application/pdf', 'image/png', 'image/jpeg', 'image/gif', 'image/webp'];
const number = computed(() => {
    const value = record.value.registration_number ?? record.value.incoming_number;
    const year = record.value.incoming_year ?? record.value.archive_year;
    return value ? value + (year ? '/' + year : '') : null;
});
const pdfRevision = ref('');
const previewQuery = inline => inline ? '?inline=1' + (pdfRevision.value ? '&v=' + pdfRevision.value : '') : '';
const fileUrl = (file, inline = false) => '/api/records/' + record.value.id + '/attachments/' + file.id + previewQuery(inline);
const issuedUrl = (inline = false) => '/api/records/' + record.value.record_type + '/' + record.value.id + '/pdf' + previewQuery(inline);
const isViewable = file => viewableTypes.includes(file.media_type);

/** Documents the inline viewer can show: the issued PDF first, then viewable attachments (main first). */
const documents = computed(() => [
    ...(record.value.issued_at ? [{ key: 'issued', attachmentId: record.value.final_attachment_id, label: 'النسخة المعتمدة', view: issuedUrl(true), download: issuedUrl(), media_type: 'application/pdf' }] : []),
    ...(props.detail.attachments ?? []).filter(isViewable)
        .sort((a, b) => (a.attachment_role === 'main' ? 0 : 1) - (b.attachment_role === 'main' ? 0 : 1))
        .map(file => ({ key: file.id, attachmentId: file.id, label: file.download_name ?? file.original_name, view: fileUrl(file, true), download: fileUrl(file), media_type: file.media_type })),
]);
const selectedKey = ref(null);

const eventStyles = {
    incoming_registered: [Inbox, 'bg-blue-50 text-royal'],
    incoming_draft_saved: [Inbox, 'bg-blue-50 text-royal'],
    draft_created: [PenLine, 'bg-slate-100 text-slate-700'],
    draft_updated: [PenLine, 'bg-slate-100 text-slate-700'],
    issue_number_reserved: [Hash, 'bg-amber-50 text-amber-700'],
    document_issued: [ShieldCheck, 'bg-emerald-50 text-emerald-700'],
    number_changed: [Hash, 'bg-amber-50 text-amber-700'],
    status_changed: [CheckCircle2, 'bg-emerald-50 text-emerald-700'],
    note_added: [StickyNote, 'bg-yellow-50 text-yellow-700'],
    reply_added: [MessageSquareReply, 'bg-indigo-50 text-indigo-700'],
    attachment_added: [Paperclip, 'bg-sky-50 text-sky-700'],
    attachment_deleted: [Trash2, 'bg-red-50 text-red-700'],
    deadline_extended: [CalendarClock, 'bg-orange-50 text-orange-700'],
    tags_changed: [Tag, 'bg-slate-100 text-slate-700'],
    reply_linked: [Link2, 'bg-indigo-50 text-indigo-700'],
    reply_unlinked: [Link2, 'bg-slate-100 text-slate-500'],
    deadline_closed: [CheckCircle2, 'bg-emerald-50 text-emerald-700'],
    submitted_for_approval: [Send, 'bg-amber-50 text-amber-700'],
    approval_returned: [ArrowRight, 'bg-orange-50 text-orange-700'],
    note_deleted: [Trash2, 'bg-red-50 text-red-700'],
    reply_deleted: [Trash2, 'bg-red-50 text-red-700'],
};
function eventStyle(event) {
    const [icon, tone] = eventStyles[event.event_type] ?? [Circle, 'bg-muted text-muted-foreground'];
    return { icon, tone };
}
const attachmentsById = computed(() => new Map((props.detail.attachments ?? []).map(file => [String(file.id), file])));
const eventAttachment = event => event.event_type === 'attachment_added'
    ? attachmentsById.value.get(String(event.new_values?.attachment_id))
    : undefined;
const eventTimestamp = value => {
    const text = String(value ?? '');
    return text ? text.slice(0, 10) + ' · ' + text.slice(11, 16) : '';
};

const eventGroups = computed(() => {
    const day = offset => new Date(Date.now() - offset * 86400000).toLocaleDateString('en-CA');
    const named = { [day(0)]: 'اليوم', [day(1)]: 'أمس' };
    const groups = [];
    for (const event of props.detail.events ?? []) {
        const key = String(event.recorded_at).slice(0, 10);
        if (groups.at(-1)?.day !== key) {
            groups.push({ day: key, events: [],
                label: named[key] ?? new Date(key + 'T12:00').toLocaleDateString('ar', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' }) });
        }
        groups.at(-1).events.push(event);
    }
    return groups;
});
const viewing = computed(() => documents.value.find(item => item.key === selectedKey.value) ?? documents.value[0] ?? null);

async function reload() {
    emit('update', await request('records/' + record.value.id));
}

function act(action) {
    return props.run(async () => {
        await action();
        await reload();
    });
}

const updateStatus = status => act(() => request('records/' + record.value.id + '/status', { method: 'PATCH', body: JSON.stringify({ status }) }));
const circularRecipients = computed(() => props.detail.circular_recipients ?? []);
const arabFederationCount = computed(() => props.organizations.filter(item => item.is_arab_federation).length);
const activeRecipients = computed(() => circularRecipients.value.filter(recipient => !recipient.exempt));
const pendingRecipients = computed(() => activeRecipients.value.filter(recipient => !recipient.replied));
const lateRecipients = computed(() => pendingRecipients.value.filter(recipient => recipient.overdue));
const recipientEditor = ref(null);

function editRecipient(recipient, mode) {
    const draft = { id: recipient.organization_id, mode };
    if (mode === 'reply') Object.assign(draft, {
        manual_reply_on: recipient.manual_reply_on ?? '',
        reply_method: recipient.reply_method ?? '',
        reply_reference: recipient.reply_reference ?? '',
        reply_note: recipient.reply_note ?? '',
    });
    if (mode === 'exempt') draft.exemption_reason = recipient.exemption_reason ?? '';
    if (mode === 'extend') Object.assign(draft, { new_due_on: '', extension_reason: '' });
    recipientEditor.value = draft;
}

const saveRecipient = (id, data) => act(async () => {
    await request('records/' + record.value.id + '/circular-recipients/' + id, {
        method: 'PATCH',
        body: JSON.stringify(data),
    });
    recipientEditor.value = null;
});

function submitRecipient() {
    const { id, mode, ...fields } = recipientEditor.value;
    if (mode === 'reply') {
        for (const key of Object.keys(fields)) fields[key] ||= null;
        if (!fields.manual_reply_on) delete fields.manual_reply_on;
        fields.replied = true;
    }
    if (mode === 'exempt') fields.exempt = true;
    return saveRecipient(id, fields);
}

function toggleRecipient(recipient, event) {
    event.target.checked = Boolean(recipient.replied);
    return saveRecipient(recipient.organization_id, { replied: !recipient.replied });
}

// Tags (e.g. "بطولة سوريا"): saved as soon as one is added or removed.
const tagIds = computed(() => (props.detail.tags ?? []).map(tag => tag.id));
const saveTags = ids => props.run(async () => {
    const result = await request('records/' + record.value.id + '/tags', { method: 'PUT', body: JSON.stringify({ tag_ids: ids }) });
    emit('update', { ...props.detail, tags: result.tags });
});

const documentPath = action => 'records/' + record.value.record_type + '/' + record.value.id + '/' + action;

const submitForApproval = () => act(() => request(documentPath('submit'), { method: 'POST' }));

const issueDocument = () => act(async () => {
    const number = String(chosenNumber.value).trim();
    const payload = number ? { registration_number: Number(number) } : {};
    if (record.value.record_type === 'outgoing') payload.stamp_mode = omitStamp.value ? 'none' : stampLanguage.value;
    await request(documentPath('issue'), { method: 'POST', body: JSON.stringify(payload) });
    issueConfirmation.value = false;
    chosenNumber.value = '';
});

const returnDocument = () => act(async () => {
    await request(documentPath('return'), { method: 'POST', body: JSON.stringify({ note: returnNote.value }) });
    returning.value = false;
    returnNote.value = '';
});

function renumber(event) {
    renumberError.value = '';
    const body = new FormData(event.currentTarget);
    return props.run(async () => {
        try {
            await request(documentPath('renumber'), { method: 'POST', body });
        } catch (failure) {
            renumberError.value = failure.message;
            return;
        }
        renumbering.value = false;
        await reload();
    });
}

function attachOriginalPdf(event) {
    const body = new FormData(event.currentTarget);
    return act(() => request('records/' + record.value.record_type + '/' + record.value.id + '/original-pdf', { method: 'POST', body }));
}

const replacingPdf = ref(false);
function replaceOutgoingPdf(event) {
    const body = new FormData(event.currentTarget);
    return act(async () => {
        await request(documentPath('replace-pdf'), { method: 'POST', body });
        pdfRevision.value = String(Date.now());
        replacingPdf.value = false;
    });
}

const uploadQueue = ref([]);
const hasMain = computed(() => props.detail.attachments?.some(item => item.attachment_role === 'main'));
function uploadOne(file, role, onProgress) {
    const body = new FormData();
    body.append('file', file);
    body.append('attachment_role', role);
    return upload('records/' + record.value.id + '/attachments', body, onProgress);
}
const afterUpload = () => props.run(reload);

// Replies are links between records: what replies to this record, and what this record replies to.
const linking = ref(null); // 'replies' | 'replyTo' | null
const unlinking = ref(null);
const repliesReceived = computed(() => props.detail.replies_received ?? []);
const inReplyTo = computed(() => props.detail.in_reply_to ?? []);
const type = computed(() => record.value.record_type);
/** Incoming can be answered by an outgoing letter; issued outgoing letters and circulars by incoming. */
const replyTypes = computed(() => type.value === 'incoming' ? ['outgoing'] : record.value.issued_at ? ['incoming'] : []);
/** Incoming answers issued outgoing letters or circulars; an outgoing letter answers incoming. Circulars answer nothing. */
const replyToTypes = computed(() => ({ incoming: ['outgoing', 'circular'], outgoing: ['incoming'] })[type.value] ?? []);
const linkReply = other => act(() => request('records/' + record.value.id + '/reply-links', { method: 'POST', body: JSON.stringify({ reply_id: other.id }) }));
const linkReplyTo = other => act(() => request('records/' + record.value.id + '/reply-links', { method: 'POST', body: JSON.stringify({ reply_to_id: other.id }) }));
const unlink = otherId => act(async () => {
    await request('records/' + record.value.id + '/reply-links/' + otherId, { method: 'DELETE' });
    unlinking.value = null;
});
const linkedFileUrl = item => item.record_type !== 'incoming' && item.issued_at
    ? '/api/records/' + item.record_type + '/' + item.id + '/pdf?inline=1'
    : item.main_attachment_id ? '/api/records/' + item.id + '/attachments/' + item.main_attachment_id + '?inline=1' : null;
const linkedNumber = item => item.number ? item.number + (item.year ? '/' + item.year : '') : 'مسودة';

/** Files of a record that is not approved or issued can be removed. */
/** The super admin (with two-factor sign-in) may delete anything, files included. */
const deleteAny = computed(() => Boolean(can.value.delete_any));
const filesDeletable = computed(() => deleteAny.value || (can.value.delete !== false && !record.value.issued_at
    && record.value.approval_status !== 'approved' && !(record.value.record_type !== 'incoming' && record.value.registration_number)));
/** Not approved and holding no registration number (a numbered incoming record stays, so numbering has no gaps). */
const deletable = computed(() => deleteAny.value || (filesDeletable.value && !record.value.registration_number && !record.value.incoming_number));
const confirmDelete = ref(false);
const deleteRecord = () => props.run(async () => {
    await request('records/' + record.value.id, { method: 'DELETE' });
    emit('deleted', record.value.record_type);
});
/** System admins remove a history entry; a note's entry removes the note itself. */
const deletingVersion = ref(null);
const deleteVersion = version => act(async () => {
    await request('records/' + record.value.id + '/versions/' + version.id, { method: 'DELETE' });
    deletingVersion.value = null;
});

const deletingEvent = ref(null);
const deleteEvent = event => act(async () => {
    const path = event.note_id ? '/notes/' + event.note_id : '/events/' + event.id;
    await request('records/' + record.value.id + path, { method: 'DELETE' });
    deletingEvent.value = null;
});
const deletingFile = ref(null);
const deleteFile = file => act(async () => {
    await request('records/' + record.value.id + '/attachments/' + file.id, { method: 'DELETE' });
    deletingFile.value = null;
});

const extendDeadline = (data, reset) => act(async () => {
    await request('records/' + record.value.id + '/deadline-extensions', { method: 'POST', body: JSON.stringify(data) });
    reset();
});

const saveNote = () => act(async () => {
    await request('records/' + record.value.id + '/notes', { method: 'POST', body: JSON.stringify({ body: note.value }) });
    note.value = '';
});


function eventReply(event) {
    return props.detail.replies?.find(item => item.id === event.new_values?.reply_id);
}

function eventTitle(event) {
    if (event.event_type === 'reply_added') {
        const item = eventReply(event) ?? event.new_values;
        if (item?.channel === 'outgoing') return 'سُجل رد بكتاب صادر';
        if (item?.channel === 'email') return 'سُجل رد بالبريد الإلكتروني';
    }
    if (event.event_type === 'status_changed') {
        if (event.new_values?.status === 'sent') return 'تم تسجيل إرسال الكتاب';
        if (event.new_values?.status === 'archived') return 'تمت أرشفة الوارد';
    }
    return eventLabels[event.event_type] ?? event.event_type;
}

function eventDetails(event) {
    const data = event.new_values;
    if (event.event_type === 'number_changed') {
        return 'من ' + (event.old_values?.registration_number ?? '') + ' إلى ' + (data?.registration_number ?? '');
    }
    if (event.note_text) return event.note_text;
    switch (event.event_type) {
    case 'reply_added': {
        const item = eventReply(event) ?? data;
        if (!item) return '';
        const number = item.outgoing_number && [item.outgoing_year, item.outgoing_number].filter(Boolean).join('/');
        const recipient = item.respondent_name || item.respondent_organization;
        return [number && 'رقم الصادر ' + number, item.replied_on, recipient, item.email_reference, plainText(item.summary)].filter(Boolean).join(' · ');
    }
    case 'circular_recipients_captured':
        return 'عدد الاتحادات ' + data?.recipient_count;
    case 'circular_recipient_exemption_changed':
        return [data?.organization_name, data?.exemption_reason ?? 'أُلغي الإعفاء'].filter(Boolean).join(' · ');
    case 'circular_recipient_deadline_extended':
        return [data?.organization_name, event.old_values?.due_on, data?.new_due_on, data?.reason].filter(Boolean).join(' · ');
    case 'circular_recipient_reply_changed':
        return [data?.organization_name, data?.manual_reply_on ?? 'أُزيل تأشير الرد اليدوي'].filter(Boolean).join(' · ');
    case 'status_changed':
        return [statuses[event.old_values?.status], statuses[data?.status]].filter(Boolean).join(' ← ');
    case 'record_content_updated':
        return [data?.subject && 'العنوان ' + data.subject,
            Object.hasOwn(data ?? {}, 'body') && 'عُدّلت التفاصيل',
            Object.hasOwn(data ?? {}, 'organization_id') && 'عُدّلت الجهة'].filter(Boolean).join(' · ');
    case 'draft_updated':
        return Object.keys(data ?? {}).map(field => fieldLabels[field] ?? field).join('، ');
    case 'attachment_added':
        return data?.original_name ?? eventAttachment(event)?.original_name ?? '';
    case 'deadline_extended':
        return [event.old_values?.due_on, data?.due_on, data?.reason].filter(Boolean).join(' · ');
    case 'issue_number_reserved':
    case 'document_issued': {
        const number = data?.registration_number ?? record.value.registration_number;
        return [number && 'رقم الكتاب ' + number, data?.document_date ?? record.value.document_date].filter(Boolean).join(' · ');
    }
    case 'incoming_draft_saved':
    case 'incoming_registered':
        return data?.incoming_number ? 'رقم القيد ' + data.incoming_number : '';
    default:
        return data?.subject ?? '';
    }
}

const facts = computed(() => {
    const r = record.value;
    return [
        r.record_type !== 'circular' && r.organization && ['الجهة', r.organization],
        r.received_on && ['تاريخ الوصول', r.received_on],
        r.received_via && ['طريقة الوصول', r.received_via],
        r.source_document_number && ['رقم كتاب الجهة', r.source_document_number],
        r.source_document_date && ['تاريخ كتاب الجهة', r.source_document_date],
        (r.document_date || r.draft_document_date) && ['تاريخ الكتاب', r.document_date || r.draft_document_date],
        r.record_type === 'outgoing' && r.addressee_name && ['المخاطَب', [r.addressee_name, r.addressee_title].filter(Boolean).join(' ')],
        r.record_type === 'incoming' && r.addressee_name && ['الجهة الأصلية', r.addressee_name],
        (props.detail.deadline_status?.due_on ?? r.due_on) && ['آخر مهلة', props.detail.deadline_status?.due_on ?? r.due_on],
    ].filter(Boolean);
});
</script>


<template>
    <div class="space-y-5">
        <!-- Header -->
        <section class="panel overflow-hidden">
            <div class="flex flex-wrap items-start justify-between gap-4 p-5 sm:p-6">
                <div class="flex min-w-0 gap-4">
                    <span class="grid size-12 shrink-0 place-items-center rounded-xl bg-navy text-white"><component :is="typeIcons[record.record_type]" class="size-6" /></span>
                    <div class="min-w-0 space-y-1.5">
                        <div class="flex flex-wrap items-center gap-2 text-sm">
                            <span class="font-semibold text-royal">{{ typeWords[record.record_type] }}</span>
                            <span v-if="number" class="rounded-md bg-muted px-2 py-0.5 font-bold tabular-nums" dir="ltr">{{ number }}</span>
                            <StatusBadge :record="record" />
                            <span v-for="tag in detail.tags ?? []" :key="tag.id" class="rounded-full border px-2 py-0.5 text-xs text-muted-foreground"># {{ tag.name }}</span>
                        </div>
                        <h2 class="no-rule text-xl font-bold leading-relaxed sm:text-2xl">{{ record.subject }}</h2>
                        <p v-if="record.organization && record.record_type !== 'circular'" class="flex items-center gap-1.5 text-sm text-muted-foreground">
                            <img v-if="record.organization_logo_url" :src="record.organization_logo_url" alt="" class="size-5 rounded object-contain">
                            <Building2 v-else class="size-4" /> {{ record.organization }}
                        </p>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button type="button" variant="outline" size="sm" :aria-pressed="isFavorite" @click="toggleFavorite">
                        {{ isFavorite ? 'إلغاء التثبيت' : 'تثبيت بالمفضلة' }}
                    </Button>
                    <Button v-if="action" :disabled="busy" @click="updateStatus(action.status)">{{ action.label }}</Button>
                    <Button v-if="can.edit_record_content && !contentDraft" type="button" variant="outline" :disabled="busy" @click="editRecord">
                        <PenLine class="size-4" /> {{ record.record_type === 'outgoing' ? 'تعديل صادر' : 'تعديل بيانات المعاملة' }}
                    </Button>
                    <Button v-if="deletable && !confirmDelete" variant="outline" class="text-red-700 hover:bg-red-50 hover:text-red-800" :disabled="busy" @click="confirmDelete = true">حذف</Button>
                    <Button variant="outline" :disabled="busy" @click="emit('back')"><ArrowRight class="size-4" /> العودة</Button>
                </div>
            </div>
            <p v-if="type === 'circular' && action?.status === 'sent'" class="border-t px-5 py-3 text-sm text-muted-foreground sm:px-6">
                <template v-if="arabFederationCount">عند تسجيل الإرسال سيتابع النظام ردود {{ arabFederationCount }} من الاتحادات العربية.</template>
                <template v-else>ما في جهات محددة كاتحاد عربي. حدد الاتحادات من <a href="/organizations" class="underline">الجهات والوسوم</a> قبل تسجيل الإرسال لإضافتها للمتابعة.</template>
            </p>
            <div v-if="confirmDelete" class="flex flex-wrap items-center justify-between gap-3 border-t bg-red-50 px-5 py-3 text-sm text-red-900 sm:px-6">
                <span>سيُحذف {{ typeWords[record.record_type] }} وكل مرفقاته وملاحظاته نهائيًا من النظام، ولا يمكن التراجع.<template v-if="record.issued_at || record.registration_number || record.incoming_number">
                    <b class="block">تنبيه: هذا {{ record.issued_at ? 'كتاب صادر؛ سيتوقف رمز التحقق المطبوع عليه عن العمل' : 'سجل مرقم؛ سيترك حذفه فراغًا في تسلسل الأرقام' }}.</b></template></span>
                <span class="flex gap-2">
                    <Button size="sm" variant="destructive" :disabled="busy" @click="deleteRecord">تأكيد الحذف النهائي</Button>
                    <Button size="sm" variant="outline" :disabled="busy" @click="confirmDelete = false">إلغاء</Button>
                </span>
            </div>
            <dl v-if="facts.length" class="grid gap-x-6 gap-y-4 border-t bg-muted/30 px-5 py-4 sm:grid-cols-2 sm:px-6 lg:grid-cols-4">
                <div v-for="[term, value] in facts" :key="term">
                    <dt class="text-xs text-muted-foreground">{{ term }}</dt>
                    <dd class="mt-0.5 font-semibold">{{ value }}</dd>
                </div>
            </dl>
        </section>

        <div class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_23rem]">
            <!-- Main column -->
            <div class="min-w-0 space-y-5">
                <section class="panel overflow-hidden">
                    <div class="flex flex-wrap items-center gap-2 border-b px-4 py-2.5">
                        <FileText class="size-4 text-royal" />
                        <template v-if="documents.length > 1">
                            <button v-for="item in documents" :key="item.key" type="button"
                                :class="['max-w-56 truncate rounded-md px-2.5 py-1 text-sm', viewing?.key === item.key ? 'bg-royal text-white' : 'hover:bg-muted']"
                                :title="item.label" @click="selectedKey = item.key">{{ item.label }}</button>
                        </template>
                        <span v-else class="truncate text-sm font-medium">{{ viewing?.label ?? 'المستند' }}</span>
                        <span v-if="viewing" class="ms-auto flex gap-1">
                            <Button as="a" :href="viewing.view" target="_blank" rel="noopener" variant="ghost" size="sm"><ExternalLink class="size-4" /> تبويب جديد</Button>
                            <Button as="a" :href="viewing.download" variant="ghost" size="sm"><Download class="size-4" /> تنزيل</Button>
                        </span>
                    </div>
                    <PdfPreview v-if="viewing?.media_type === 'application/pdf'" :key="viewing.view" :src="viewing.view" :label="viewing.label" />
                    <div v-else-if="viewing" class="grid max-h-[75vh] place-items-center overflow-auto bg-muted p-4"><img :src="viewing.view" :alt="viewing.label" class="max-w-full rounded shadow"></div>
                    <div v-else class="grid place-items-center gap-2 px-6 py-16 text-center text-muted-foreground">
                        <FileText class="size-10 opacity-40" />
                        <p>لا يوجد ملف للعرض بعد.</p>
                    </div>
                </section>

                <form v-if="contentDraft && can.edit_record_content" class="panel space-y-4 p-5 sm:p-6" @submit.prevent="saveContent">
                    <label class="block">العنوان <input v-model="contentDraft.subject" required maxlength="512" :disabled="busy"></label>
                    <OrganizationCombobox v-if="Object.hasOwn(contentDraft, 'organization_id')" v-model="contentDraft.organization_id"
                        :label="type === 'outgoing' ? 'الجهة المستلمة' : 'الجهة المرسلة'"
                        :organizations="organizations" :required="type === 'outgoing'" :disabled="busy" />
                    <div>
                        <p class="mb-1.5 text-sm font-medium">التفاصيل</p>
                        <RichEditor v-model="contentDraft.body" direction="rtl" label="التفاصيل" :disabled="busy" />
                    </div>
                    <div class="flex gap-2">
                        <Button type="submit" :disabled="busy || !contentDraft.subject.trim()">حفظ التعديلات</Button>
                        <Button type="button" variant="outline" :disabled="busy" @click="contentDraft = null">إلغاء</Button>
                    </div>
                </form>
                <section v-else-if="record.body" class="panel p-5 sm:p-6">
                    <h3 class="mb-3 font-bold">التفاصيل</h3>
                    <div class="rich-text" v-html="renderRich(record.body)"></div>
                </section>

                <section v-if="replyTypes.length || repliesReceived.length" class="panel space-y-4 p-5 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="flex items-center gap-2 font-bold"><MessageSquareReply class="size-5 text-royal" /> الردود
                            <span class="rounded-full bg-muted px-2 text-xs font-medium">{{ repliesReceived.length }}</span></h3>
                        <span v-if="type === 'circular' && !record.tracks_circular_replies && detail.reply_coverage" class="rounded-full bg-emerald-50 px-3 py-0.5 text-sm text-emerald-800">
                            ردت {{ detail.reply_coverage.replied_organizations }} جهة</span>
                        <Button v-if="replyTypes.length" variant="outline" size="sm" :disabled="busy" @click="linking = linking === 'replies' ? null : 'replies'">
                            <Link2 class="size-4" /> {{ linking === 'replies' ? 'إغلاق' : type === 'incoming' ? 'ربط صادر كرد' : 'ربط وارد كرد' }}</Button>
                    </div>
                    <RecordLinkPicker v-if="linking === 'replies'" :types="replyTypes" :exclude="[record.id, ...repliesReceived.map(item => item.id)]" :busy="busy"
                        :placeholder="type === 'incoming' ? 'ابحث في الصادر بالرقم أو الموضوع' : 'ابحث في الوارد بالرقم أو الموضوع أو الجهة'" @pick="linkReply" />
                    <p v-if="!repliesReceived.length && linking !== 'replies'" class="text-sm text-muted-foreground">
                        {{ type === 'incoming' ? 'لم يُربط كتاب صادر كرد على هذا الوارد بعد.' : 'لم يُربط أي وارد كرد بعد.' }}</p>
                    <ul v-if="repliesReceived.length" class="divide-y rounded-lg border">
                        <li v-for="item in repliesReceived" :key="item.id" class="flex flex-wrap items-center gap-3 px-4 py-3">
                            <img v-if="item.organization_logo_url" :src="item.organization_logo_url" alt="" class="size-9 shrink-0 rounded-md border bg-white object-contain p-0.5">
                            <span v-else class="grid size-9 shrink-0 place-items-center rounded-md bg-secondary text-royal"><component :is="typeIcons[item.record_type]" class="size-4" /></span>
                            <div class="min-w-0 flex-1">
                                <a :href="recordUrl(item.record_type, item.id)" class="font-medium hover:text-royal hover:underline underline-offset-4"
                                    @click.left.exact.prevent="emit('open', item.id, item.record_type)">{{ item.subject }}</a>
                                <p class="text-xs text-muted-foreground">
                                    {{ typeWords[item.record_type] }} <b class="tabular-nums">{{ linkedNumber(item) }}</b>
                                    <template v-if="item.organization"> · {{ item.organization }}</template>
                                    <template v-if="item.date"> · <span class="tabular-nums">{{ item.date }}</span></template></p>
                            </div>
                            <Button v-if="linkedFileUrl(item)" as="a" :href="linkedFileUrl(item)" target="_blank" rel="noopener" variant="ghost" size="icon" class="size-8" title="عرض الملف"><Eye class="size-4" /></Button>
                            <Button v-if="unlinking !== item.id" variant="ghost" size="sm" class="h-8 text-muted-foreground" :disabled="busy" @click="unlinking = item.id">إلغاء الربط</Button>
                            <span v-else class="flex gap-1">
                                <Button size="sm" variant="destructive" class="h-8" :disabled="busy" @click="unlink(item.id)">تأكيد</Button>
                                <Button size="sm" variant="ghost" class="h-8" @click="unlinking = null">لا</Button>
                            </span>
                        </li>
                    </ul>
                </section>

                <section class="panel space-y-5 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><StickyNote class="size-5 text-royal" /> سجل الأحداث والملاحظات</h3>
                    <form v-if="can.write" class="flex flex-col gap-2 sm:flex-row sm:items-end" @submit.prevent="saveNote">
                        <div class="flex-1"><RichEditor v-model="note" variant="basic" label="ملاحظة جديدة" placeholder="اكتب ملاحظة تُحفظ في سجل المعاملة" :disabled="busy" /></div>
                        <Button type="submit" :disabled="busy || !plainText(note).trim()">إضافة</Button>
                    </form>
                    <p v-if="!detail.events.length" class="text-sm text-muted-foreground">لا توجد أحداث مسجلة.</p>
                    <div v-else class="space-y-6">
                    <div v-for="group in eventGroups" :key="group.day">
                    <p class="mb-3 text-xs font-semibold text-muted-foreground">{{ group.label }}</p>
                    <ol class="relative space-y-4 border-s-2 ps-6">
                        <li v-for="event in group.events" :key="event.id" class="relative">
                            <span :class="['absolute top-0 -start-[2.3rem] grid size-7 place-items-center rounded-full ring-4 ring-white', eventStyle(event).tone]">
                                <component :is="eventStyle(event).icon" class="size-3.5" /></span>
                            <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                                <p class="font-semibold">{{ eventTitle(event) }}</p>
                                <time dir="ltr" class="text-xs tabular-nums text-muted-foreground" :datetime="event.recorded_at">{{ eventTimestamp(event.recorded_at) }}</time>
                            </div>
                            <p class="mt-1 flex flex-wrap items-center gap-2 text-sm">
                                <span :class="['grid size-5 place-items-center rounded-full text-[10px] font-bold', event.via_agent ? 'bg-violet-100 text-violet-700' : 'bg-navy text-white']">
                                    <Bot v-if="event.via_agent" class="size-3" /><template v-else>{{ (event.actor_name ?? 'النظام').charAt(0) }}</template>
                                </span>
                                <span class="font-medium">{{ event.actor_name ?? 'النظام' }}</span>
                                <span v-if="event.via_agent" class="rounded-full bg-violet-50 px-2 text-xs text-violet-700">عبر وكيل ذكي<template v-if="event.access_token_name"> · {{ event.access_token_name }}</template></span>
                            </p>
                            <a v-if="eventAttachment(event)" :href="fileUrl(eventAttachment(event), true)" target="_blank" rel="noopener"
                                class="mt-2 inline-flex items-center gap-1.5 text-sm font-medium text-royal underline underline-offset-4">
                                <Paperclip class="size-4 shrink-0" /> {{ eventDetails(event) || 'فتح المرفق' }}
                            </a>
                            <p v-else-if="eventDetails(event) && eventDetails(event) !== event.note_text" class="mt-1 whitespace-pre-wrap text-sm text-muted-foreground">{{ eventDetails(event) }}</p>
                            <div v-if="event.note_text" class="rich-text mt-2 rounded-lg bg-yellow-50/60 p-3 text-sm" v-html="renderRich(event.note_text)"></div>
                            <div v-if="event.note_id ? can.delete_record_history : deleteAny" class="mt-1 flex items-center gap-2 text-xs">
                                <template v-if="deletingEvent === event.id">
                                    <span class="text-red-800">{{ event.note_id ? 'حذف الملاحظة نهائيًا؟' : 'حذف هذا الحدث من السجل نهائيًا؟' }}</span>
                                    <button type="button" class="font-medium text-red-700 hover:underline" :disabled="busy" @click="deleteEvent(event)">تأكيد</button>
                                    <button type="button" class="text-muted-foreground hover:underline" @click="deletingEvent = null">إلغاء</button>
                                </template>
                                <button v-else type="button" class="text-muted-foreground hover:text-red-700 hover:underline" @click="deletingEvent = event.id">حذف</button>
                            </div>
                        </li>
                    </ol>
                    </div>
                    </div>
                </section>
            </div>

            <!-- Side column -->
            <aside class="space-y-5">
                <section class="panel space-y-3 p-5">
                    <h3 class="flex items-center gap-2 font-bold"><Tag class="size-5 text-royal" /> الوسوم</h3>
                    <RecordTagPicker v-if="can.write !== false" :model-value="tagIds" :tags="recordTags" :disabled="busy"
                        @update:model-value="saveTags" @created="tag => emit('tag-created', tag)" />
                    <div v-else class="flex flex-wrap gap-1.5">
                        <span v-for="tag in detail.tags ?? []" :key="tag.id" class="rounded-full bg-blue-50 px-2.5 py-0.5 text-sm text-royal">{{ tag.name }}</span>
                        <span v-if="!detail.tags?.length" class="text-sm text-muted-foreground">لا توجد وسوم.</span>
                    </div>
                </section>

                <section v-if="record.record_type !== 'incoming'" class="panel space-y-3 p-5">
                    <template v-if="record.issued_at">
                        <h3 class="flex items-center gap-2 font-bold"><ShieldCheck class="size-5 text-emerald-600" /> معتمد ومختوم</h3>
                        <p v-if="record.approval_decided_by_name" class="text-sm text-muted-foreground">اعتمده {{ record.approval_decided_by_name }}</p>
                        <div class="grid gap-2">
                            <Button as="a" :href="issuedUrl(true)" target="_blank" rel="noopener"><Eye class="size-4" /> عرض النسخة المعتمدة</Button>
                            <Button as="a" :href="issuedUrl()" variant="outline"><Download class="size-4" /> تنزيل PDF</Button>
                            <Button v-if="record.verification_url" as="a" variant="ghost" :href="record.verification_url" target="_blank" rel="noopener"><ExternalLink class="size-4" /> صفحة التحقق</Button>
                            <Button v-if="can.renumber && !renumbering" variant="ghost" class="text-muted-foreground" :disabled="busy" @click="renumbering = true; renumberError = ''">
                                <Hash class="size-4" /> تغيير الرقم
                            </Button>
                        </div>
                        <form v-if="renumbering" class="space-y-3 rounded-lg border border-amber-200 bg-amber-50/50 p-3" @submit.prevent="renumber">
                            <p class="text-sm text-amber-900">الرقم مختوم على الملف، لذا ارفع نسخة PDF الأصلية <b>غير المختومة</b> ليُختم عليها الرقم الجديد. يبقى رابط التحقق كما هو.</p>
                            <p v-if="renumberError" role="alert" class="alert">{{ renumberError }}</p>
                            <label class="block space-y-1 text-sm font-medium">الرقم الجديد
                                <Input name="registration_number" type="number" min="1" required :placeholder="String(record.registration_number)" />
                            </label>
                            <label class="block space-y-1 text-sm font-medium">سبب التغيير
                                <Textarea name="reason" required maxlength="1000" rows="2" />
                            </label>
                            <label class="block space-y-1 text-sm font-medium">ملف PDF غير المختوم
                                <input name="pdf" type="file" accept=".pdf,application/pdf" required class="block w-full text-sm">
                            </label>
                            <div class="flex gap-2">
                                <Button type="submit" class="flex-1" :disabled="busy">حفظ الرقم</Button>
                                <Button type="button" variant="outline" :disabled="busy" @click="renumbering = false">إلغاء</Button>
                            </div>
                        </form>
                    </template>

                    <template v-else>
                        <h3 class="flex items-center gap-2 font-bold">
                            <template v-if="approval === 'submitted'"><Clock3 class="size-5 text-orange-600" /> بانتظار الاعتماد</template>
                            <template v-else><FileText class="size-5 text-royal" /> مسودة</template>
                        </h3>

                        <!-- Approval steps -->
                        <ol class="grid grid-cols-3 gap-1 text-center text-xs">
                            <li v-for="(step, index) in ['مسودة', 'بانتظار الاعتماد', 'معتمد']" :key="step" class="space-y-1">
                                <span class="block h-1.5 rounded-full" :class="index <= (approval === 'submitted' ? 1 : 0) ? 'bg-royal' : 'bg-muted'"></span>
                                <span :class="index === (approval === 'submitted' ? 1 : 0) ? 'font-bold text-foreground' : 'text-muted-foreground'">{{ step }}</span>
                            </li>
                        </ol>

                        <div v-if="approval === 'draft' && record.approval_return_note" class="rounded-lg border border-orange-200 bg-orange-50 p-3 text-sm text-orange-900">
                            <p class="mb-1 flex items-center gap-1.5 font-bold"><Undo2 class="size-4" /> أُعيد للتعديل<template v-if="record.approval_decided_by_name"> من {{ record.approval_decided_by_name }}</template></p>
                            <p class="whitespace-pre-line">{{ record.approval_return_note }}</p>
                        </div>
                        <p v-if="approval === 'submitted' && record.approval_submitted_by_name" class="text-sm text-muted-foreground">
                            أرسله {{ record.approval_submitted_by_name }}<template v-if="record.approval_submitted_at"> · {{ String(record.approval_submitted_at).slice(0, 10) }}</template>
                        </p>

                        <form v-if="missingDocumentPdf && approval === 'draft'" class="space-y-2" @submit.prevent="attachOriginalPdf">
                            <label class="block text-sm font-medium">ملف الكتاب (PDF) <input name="pdf" type="file" accept=".pdf,application/pdf" required class="mt-1 block w-full text-sm"></label>
                            <Button type="submit" variant="secondary" class="w-full" :disabled="busy">حفظ الملف</Button>
                        </form>

                        <!-- Draft: edit, then send for approval -->
                        <div v-if="approval === 'draft'" class="grid gap-2">
                            <Button v-if="can.write !== false" :disabled="busy || missingDocumentPdf" @click="submitForApproval"><Send class="size-4" /> إرسال للاعتماد</Button>
                            <Button v-if="type === 'circular' && !record.registration_number && can.write !== false" variant="outline" :disabled="busy" @click="emit('edit', record)"><PenLine class="size-4" /> تعديل المسودة</Button>
                        </div>

                        <!-- Submitted: the approver issues it or returns it with a note -->
                        <template v-else-if="can.approve">
                            <p v-if="issueConfirmation" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{{ record.record_type === 'circular'
                                ? 'سيضيف النظام رمز التحقق إلى ملف التعميم.'
                                : 'سيضيف النظام الرقم والتاريخ ورمز التحقق إلى ملف الإصدار.' }}</p>
                            <div v-if="issueConfirmation && type === 'outgoing'" class="space-y-3 rounded-lg border p-3">
                                <label class="block text-sm font-medium">لغة الكتاب
                                    <select v-model="stampLanguage" :disabled="busy || omitStamp">
                                        <option value="ar">العربية · الختم على اليمين</option>
                                        <option value="en">English · الرقم والتاريخ على اليسار</option>
                                    </select>
                                </label>
                                <label class="flex items-center gap-2 text-sm">
                                    <input v-model="omitStamp" type="checkbox" class="!m-0 !w-auto" :disabled="busy">
                                    إصدار الملف بدون طباعة الرقم والتاريخ ورمز QR
                                </label>
                                <p v-if="omitStamp" class="text-xs text-muted-foreground">يُسجّل الرقم والتاريخ في الأرشيف، ويُحفظ ملف PDF كما رُفع.</p>
                            </div>
                            <label v-if="issueConfirmation && can.renumber" class="block space-y-1 text-sm font-medium">
                                رقم مخصص <small class="font-normal text-muted-foreground">(اختياري؛ يُترك فارغًا للرقم التالي)</small>
                                <Input v-model="chosenNumber" type="number" min="1" placeholder="تلقائي" />
                            </label>
                            <div v-if="!returning" class="grid gap-2">
                                <template v-if="!issueConfirmation">
                                    <Button :disabled="busy || missingDocumentPdf" @click="issueConfirmation = true"><ShieldCheck class="size-4" /> اعتماد وإصدار</Button>
                                    <Button variant="outline" :disabled="busy" @click="returning = true"><Undo2 class="size-4" /> إعادة للتعديل</Button>
                                </template>
                                <template v-else>
                                    <Button :disabled="busy || missingDocumentPdf" @click="issueDocument">تأكيد الاعتماد</Button>
                                    <Button variant="outline" :disabled="busy" @click="issueConfirmation = false">إلغاء</Button>
                                </template>
                            </div>
                            <form v-else class="space-y-2" @submit.prevent="returnDocument">
                                <label class="block space-y-1 text-sm font-medium">ملاحظة لكاتب المسودة
                                    <Textarea v-model="returnNote" required maxlength="5000" rows="3" placeholder="ما الذي يحتاج إلى تعديل؟" />
                                </label>
                                <div class="flex gap-2">
                                    <Button type="submit" class="flex-1" :disabled="busy || !returnNote.trim()">إعادة</Button>
                                    <Button type="button" variant="outline" :disabled="busy" @click="returning = false">إلغاء</Button>
                                </div>
                            </form>
                        </template>
                        <p v-else class="rounded-lg bg-muted/60 p-3 text-sm text-muted-foreground">بانتظار قرار المعتمد.</p>
                    </template>
                </section>

                <section v-if="replyToTypes.length" class="panel space-y-3 p-5">
                    <div class="flex items-center justify-between">
                        <h3 class="flex items-center gap-2 font-bold"><Link2 class="size-5 text-royal" /> رد على</h3>
                        <Button variant="ghost" size="sm" :disabled="busy" @click="linking = linking === 'replyTo' ? null : 'replyTo'">{{ linking === 'replyTo' ? 'إغلاق' : '+ ربط' }}</Button>
                    </div>
                    <RecordLinkPicker v-if="linking === 'replyTo'" :types="replyToTypes" :issued="type === 'incoming'" :exclude="[record.id, ...inReplyTo.map(item => item.id)]" :busy="busy"
                        :placeholder="type === 'incoming' ? 'ابحث في الصادر والتعاميم المعتمدة' : 'ابحث في الوارد'" @pick="linkReplyTo" />
                    <p v-if="!inReplyTo.length && linking !== 'replyTo'" class="text-sm text-muted-foreground">
                        {{ type === 'incoming' ? 'هذا الوارد ليس ردًا على صادر أو تعميم.' : 'هذا الكتاب ليس ردًا على وارد.' }}</p>
                    <ul v-if="inReplyTo.length" class="space-y-2">
                        <li v-for="item in inReplyTo" :key="item.id" class="flex items-center gap-2 rounded-lg border p-2.5">
                            <component :is="typeIcons[item.record_type]" class="size-4 shrink-0 text-royal" />
                            <a :href="recordUrl(item.record_type, item.id)" class="min-w-0 flex-1 text-sm hover:text-royal"
                                @click.left.exact.prevent="emit('open', item.id, item.record_type)">
                                <span class="block truncate font-medium">{{ item.subject }}</span>
                                <span class="text-xs text-muted-foreground">{{ typeWords[item.record_type] }} <b class="tabular-nums">{{ linkedNumber(item) }}</b><template v-if="item.organization"> · {{ item.organization }}</template></span>
                            </a>
                            <Button v-if="linkedFileUrl(item)" as="a" :href="linkedFileUrl(item)" target="_blank" rel="noopener" variant="ghost" size="icon" class="size-7" title="عرض الملف"><Eye class="size-3.5" /></Button>
                            <Button v-if="unlinking !== item.id" variant="ghost" size="icon" class="size-7" title="إلغاء الربط" :disabled="busy" @click="unlinking = item.id"><X class="size-3.5" /></Button>
                            <Button v-else size="sm" variant="destructive" class="h-7 px-2" :disabled="busy" @click="unlink(item.id)">تأكيد</Button>
                        </li>
                    </ul>
                </section>

                <section class="panel space-y-3 p-5">
                    <h3 class="flex items-center gap-2 font-bold"><Paperclip class="size-5 text-royal" /> المرفقات
                        <span class="rounded-full bg-muted px-2 text-xs font-medium">{{ detail.attachments?.length ?? 0 }}</span></h3>
                    <ul v-if="detail.attachments?.length" class="space-y-2">
                        <li v-for="file in detail.attachments" :key="file.id" class="rounded-lg border p-3">
                            <div class="flex items-center gap-3">
                                <span :class="['grid size-9 shrink-0 place-items-center rounded-md text-[10px] font-bold', file.media_type === 'application/pdf' ? 'bg-red-50 text-red-700' : 'bg-blue-50 text-royal']">
                                    {{ file.media_type === 'application/pdf' ? 'PDF' : 'IMG' }}</span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-sm font-medium" :title="file.original_name">{{ file.download_name ?? file.original_name }}</p>
                                    <p class="text-xs text-muted-foreground">{{ file.attachment_role === 'main' ? 'رئيسي' : 'إضافي' }}<template v-if="file.byte_size"> · {{ fileSize(file.byte_size) }}</template></p>
                                </div>
                            </div>
                            <div class="mt-2 flex gap-1">
                                <Button v-if="isViewable(file)" as="a" :href="fileUrl(file, true)" target="_blank" rel="noopener" variant="ghost" size="sm" class="h-7 px-2"><Eye class="size-3.5" /> عرض</Button>
                                <Button as="a" :href="fileUrl(file)" variant="ghost" size="sm" class="h-7 px-2"><Download class="size-3.5" /> تنزيل</Button>
                                <template v-if="filesDeletable && file.id !== record.final_attachment_id">
                                    <Button v-if="deletingFile !== file.id" variant="ghost" size="sm" class="ms-auto h-7 px-2 text-red-700 hover:bg-red-50" :disabled="busy" @click="deletingFile = file.id">حذف</Button>
                                    <span v-else class="ms-auto flex gap-1">
                                        <Button size="sm" variant="destructive" class="h-7 px-2" :disabled="busy" @click="deleteFile(file)">تأكيد</Button>
                                        <Button size="sm" variant="ghost" class="h-7 px-2" @click="deletingFile = null">إلغاء</Button>
                                    </span>
                                </template>
                            </div>
                        </li>
                    </ul>
                    <p v-else class="text-sm text-muted-foreground">لا توجد مرفقات.</p>
                    <div v-if="type === 'outgoing' && can.edit_record_content && hasMain" class="border-t pt-3">
                        <Button v-if="!replacingPdf" type="button" variant="outline" size="sm" :disabled="busy" @click="replacingPdf = true">استبدال ملف الصادر الرئيسي</Button>
                        <form v-else class="space-y-2" @submit.prevent="replaceOutgoingPdf">
                            <label class="block">ملف PDF الجديد <input name="pdf" type="file" accept="application/pdf,.pdf" required></label>
                            <label class="block">سبب الاستبدال <input name="reason" maxlength="1000" required></label>
                            <div class="flex gap-2">
                                <Button type="submit" size="sm" :disabled="busy">استبدال</Button>
                                <Button type="button" variant="ghost" size="sm" :disabled="busy" @click="replacingPdf = false">إلغاء</Button>
                            </div>
                        </form>
                    </div>
                    <AttachmentUploader :key="record.id" v-model="uploadQueue" compact
                        :has-main="hasMain || type !== 'incoming' || !can.write" :busy="busy" :uploader="uploadOne" @done="afterUpload" />
                </section>

                <section v-if="type === 'circular' && record.sent_at" class="panel space-y-3 p-5 sm:p-6">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h3 class="flex items-center gap-2 font-bold"><Building2 class="size-5 text-royal" /> متابعة الاتحادات العربية</h3>
                        <span v-if="circularRecipients.length" class="text-sm text-muted-foreground">
                            رد {{ activeRecipients.length - pendingRecipients.length }} من {{ activeRecipients.length }} · بانتظار {{ pendingRecipients.length }} · متأخر {{ lateRecipients.length }} · معفى {{ circularRecipients.length - activeRecipients.length }}
                        </span>
                    </div>
                    <p v-if="record.requires_reply === false || record.requires_reply === 0" class="text-sm text-muted-foreground">تعميم للإحاطة</p>
                    <p v-else-if="!record.tracks_circular_replies" class="text-sm text-muted-foreground">لا توجد قائمة اتحادات مسجلة لهذا التعميم.</p>
                    <p v-else-if="!circularRecipients.length" class="text-sm text-muted-foreground">لم تكن أي جهة محددة كاتحاد عربي عند تسجيل الإرسال.</p>
                    <ul v-else class="divide-y rounded-lg border">
                        <li v-for="recipient in circularRecipients" :key="recipient.organization_id" class="min-w-0 space-y-2 px-3 py-3">
                            <label class="flex items-center gap-2 font-medium">
                                <input type="checkbox" :checked="Boolean(recipient.replied)" :disabled="busy || !can.write || recipient.exempt || Boolean(recipient.linked_reply_on)"
                                    class="!m-0 !size-4 accent-royal" @change="toggleRecipient(recipient, $event)">
                                {{ recipient.organization_name }}
                            </label>
                            <p :class="['text-sm break-words', recipient.exempt ? 'text-muted-foreground' : recipient.replied ? 'text-emerald-800' : recipient.overdue ? 'text-red-700' : 'text-muted-foreground']">
                                {{ recipient.exempt ? 'معفى · ' + recipient.exemption_reason
                                    : recipient.linked_reply_on ? ['رد بوارد مرتبط', recipient.linked_reply_reference, recipient.linked_reply_method, recipient.linked_reply_on].filter(Boolean).join(' · ')
                                    : recipient.manual_reply_on ? ['رد', recipient.manual_reply_on, recipient.reply_method, recipient.reply_reference].filter(Boolean).join(' · ')
                                    : recipient.overdue ? 'متأخر' : 'بانتظار الرد' }}
                            </p>
                            <p v-if="recipient.reply_note" class="whitespace-pre-wrap break-words text-sm">{{ recipient.reply_note }}</p>
                            <p v-if="recipient.due_on" class="text-xs text-muted-foreground">آخر مهلة <bdi>{{ recipient.due_on }}</bdi></p>
                            <details v-if="recipient.deadline_extensions?.length" class="text-xs text-muted-foreground">
                                <summary class="cursor-pointer">سجل التمديد</summary>
                                <ul class="mt-2 space-y-1">
                                    <li v-for="extension in recipient.deadline_extensions" :key="extension.id">
                                        <bdi>{{ extension.previous_due_on ?? '—' }}</bdi> ← <bdi>{{ extension.new_due_on }}</bdi> · {{ extension.reason }}
                                    </li>
                                </ul>
                            </details>
                            <div v-if="can.write" class="flex flex-wrap gap-1">
                                <Button v-if="!recipient.exempt" type="button" variant="ghost" size="sm" :disabled="busy" @click="editRecipient(recipient, 'reply')">تفاصيل الرد</Button>
                                <Button v-if="!recipient.exempt && !recipient.replied && !record.deadline_closed_at" type="button" variant="ghost" size="sm" :disabled="busy" @click="editRecipient(recipient, 'extend')">تمديد المهلة</Button>
                                <Button v-if="!recipient.exempt" type="button" variant="ghost" size="sm" :disabled="busy" @click="editRecipient(recipient, 'exempt')">إعفاء</Button>
                                <Button v-else type="button" variant="ghost" size="sm" :disabled="busy" @click="saveRecipient(recipient.organization_id, { exempt: false })">إلغاء الإعفاء</Button>
                            </div>
                            <form v-if="recipientEditor?.id === recipient.organization_id" class="space-y-2 rounded-md border p-3" @submit.prevent="submitRecipient">
                                <template v-if="recipientEditor.mode === 'reply'">
                                    <label class="block">تاريخ الرد <input v-model="recipientEditor.manual_reply_on" type="date"></label>
                                    <label class="block">طريقة الرد <input v-model="recipientEditor.reply_method" maxlength="80" placeholder="البريد الإلكتروني أو الهاتف"></label>
                                    <label class="block">مرجع الرد أو رقم الوارد <input v-model="recipientEditor.reply_reference" maxlength="255"></label>
                                    <label class="block">ملاحظة <textarea v-model="recipientEditor.reply_note" maxlength="5000" rows="2"></textarea></label>
                                </template>
                                <template v-else-if="recipientEditor.mode === 'extend'">
                                    <label class="block">المهلة الجديدة <input v-model="recipientEditor.new_due_on" type="date" :min="recipient.due_on || undefined" required></label>
                                    <label class="block">سبب التمديد <textarea v-model="recipientEditor.extension_reason" maxlength="1000" rows="2" required></textarea></label>
                                </template>
                                <label v-else class="block">سبب الإعفاء <textarea v-model="recipientEditor.exemption_reason" maxlength="1000" rows="2" required></textarea></label>
                                <div class="flex gap-2">
                                    <Button type="submit" size="sm" :disabled="busy">حفظ</Button>
                                    <Button type="button" size="sm" variant="ghost" :disabled="busy" @click="recipientEditor = null">إلغاء</Button>
                                </div>
                            </form>
                        </li>
                    </ul>
                </section>

                <section v-if="detail.document_versions?.length" class="panel space-y-3 p-5">
                    <h3 class="font-bold">النسخ المعتمدة السابقة</h3>
                    <ul class="divide-y">
                        <li v-for="version in detail.document_versions" :key="version.id" class="space-y-1 py-2 text-sm">
                            <a :href="'/api/records/' + record.id + '/versions/' + version.id" class="font-semibold text-royal hover:underline">
                                تنزيل النسخة <bdi>{{ version.registration_number }}/{{ version.archive_year }}</bdi>
                            </a>
                            <p>تاريخ الإصدار <bdi>{{ version.issued_at }}</bdi></p>
                            <p>تاريخ التصحيح <bdi>{{ version.superseded_at }}</bdi></p>
                            <p>{{ version.reason }}</p>
                            <code class="block break-all text-xs text-muted-foreground" dir="ltr">{{ version.sha256 }}</code>
                            <div v-if="deleteAny" class="flex flex-wrap items-center gap-2">
                                <Button v-if="deletingVersion !== version.id" type="button" variant="ghost" size="sm"
                                    class="text-red-700" :disabled="busy" @click="deletingVersion = version.id">حذف النسخة</Button>
                                <template v-else>
                                    <span class="text-xs text-red-800">حذف هذه النسخة السابقة نهائيًا؟</span>
                                    <Button type="button" variant="destructive" size="sm" :disabled="busy" @click="deleteVersion(version)">تأكيد الحذف</Button>
                                    <Button type="button" variant="ghost" size="sm" :disabled="busy" @click="deletingVersion = null">إلغاء</Button>
                                </template>
                            </div>
                        </li>
                    </ul>
                </section>

                <DeadlinePanel v-if="detail.deadline_status || (record.due_on && !record.issued_at)" :key="record.id" class="panel !bg-white p-5"
                    :date="record.due_on ?? detail.deadline_status?.due_on" :deadline-status="detail.deadline_status" :description="record.deadline_description"
                    :extensions="detail.deadline_extensions" :editable="Boolean(record.issued_at && can.write && record.due_on && !record.deadline_closed_at)" :busy="busy" @extend="extendDeadline" />
            </aside>
        </div>
    </div>
</template>
