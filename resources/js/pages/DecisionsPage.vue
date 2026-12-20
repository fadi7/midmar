<script setup>
import { computed, defineAsyncComponent, onMounted, reactive, ref } from 'vue';
import { ArrowRight, Check, CheckCircle2, ClipboardCopy, Download, Eye, FileText, Gavel, Lock, Minus, PenLine, Plus, Save, Stamp, Trash2, Users, Vote, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { request } from '@/api';
import BoardDecisionResources from '@/components/BoardDecisionResources.vue';
import BoardDecisionTimeline from '@/components/BoardDecisionTimeline.vue';

import { plainText, renderRich, toEditorHtml } from '@/rich-text';

const RichEditor = defineAsyncComponent(() => import('@/components/RichEditor.vue'));
const PdfPreview = defineAsyncComponent(() => import('@/components/PdfPreview.vue'));
const props = defineProps({ me: Object, decisionId: { type: String, default: null }, editing: Boolean });
const emit = defineEmits(['navigate']);

/** The three answers a member can give; "pending" is only the state before their vote arrives. */
const choices = [
    { value: 'agree', label: 'أوافق', icon: Check },
    { value: 'disagree', label: 'لا أوافق', icon: X },
    { value: 'abstain', label: 'ممتنع', icon: Minus },
];
/** The four steps every decision goes through, like a circular. */
const steps = [
    { key: 'draft', label: 'مسودة' },
    { key: 'approved', label: 'اعتماد' },
    { key: 'voting', label: 'تصويت' },
    { key: 'issued', label: 'إصدار' },
];

const abilities = computed(() => props.me?.abilities ?? {});
const view = computed(() => props.decisionId === 'new' || props.editing ? 'form' : props.decisionId ? 'detail' : 'list');
const busy = ref(false);
const error = ref('');
const list = ref(null);
const year = ref('');
const tags = ref([]);
const filterTag = ref('');
const detail = ref(null);
const form = reactive({ subject: '', statement: '' });
const issuance = reactive({ issued_statement: '', decision: '' });

function fillIssuance(item) {
    issuance.issued_statement = item.issued_statement ?? item.statement;
    issuance.decision = item.decision || item.proposal || item.statement;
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

const pad = value => String(value).padStart(2, '0');
const formatDate = value => value ? value.slice(0, 10).replaceAll('-', '/') : '';

/**
 * Where a decision stands. It passes when more than half of the board agreed; abstentions count as not agreeing.
 *
 * @param {{approved_at: ?string, issued_at: ?string, pending: number, agreed: number, voters: number}} item
 */
function status(item) {
    if (!item.approved_at) {
        return { key: 'draft', label: 'مسودة' };
    }
    if (item.pending > 0) {
        return { key: 'open', label: 'بانتظار التصويت' };
    }
    if (!item.issued_at) {
        return { key: 'ready', label: 'جاهز للإصدار' };
    }
    return item.agreed * 2 > item.voters ? { key: 'passed', label: 'صدر · معتمد' } : { key: 'failed', label: 'صدر · غير معتمد' };
}

const counts = computed(() => {
    const votes = detail.value?.votes ?? [];
    const tally = vote => votes.filter(item => item.vote === vote).length;
    return { voters: votes.length, agreed: tally('agree'), disagreed: tally('disagree'), abstained: tally('abstain'), pending: tally('pending') };
});
const decision = computed(() => detail.value?.decision);
const state = computed(() => decision.value ? status({ ...decision.value, ...counts.value }) : null);
/** How far along the four steps the decision is: 0 draft, 1 approved, 2 every vote in, 3 issued. */
const reached = computed(() => {
    if (!decision.value?.approved_at) {
        return 0;
    }
    if (decision.value.issued_at) {
        return 3;
    }
    return decision.value.closed_at ? 2 : 1;
});
const canVote = computed(() => abilities.value.approve && (!decision.value?.issued_at || abilities.value.edit_record_content));
const canEdit = computed(() => decision.value && (decision.value.approved_at ? abilities.value.edit_record_content && !decision.value.issued_at : abilities.value.write));
const ballotUrl = computed(() => '/api/board-decisions/' + props.decisionId + '/ballot');
const pdfUrl = computed(() => '/api/board-decisions/' + props.decisionId + '/pdf');
/** Must match BoardDecisionPdf::VOTING_NOTE, which the memo prints under its voting table. */
const votingNote = 'يمكن التصويت بالموافقة أو عدم الموافقة أو الامتناع في مجموعة واتساب المخصصة لذلك.';
const copied = ref(false);

/** The message that goes to the board's WhatsApp group with the memo attached. */
async function copyMessage() {
    const item = decision.value;
    const text = 'السادة / رئيس وأعضاء المكتب التنفيذي للاتحاد العربي للدراجات المحترمين\n\n'
        + 'مرفق مذكرة قرار المكتب التنفيذي رقم (' + pad(item.decision_number) + ') لسنة ' + item.decision_year + '\n'
        + 'بشأن ' + item.subject + '\n\n'
        + 'يرجى التكرم بالتصويت على مشروع القرار.\n\n'
        + 'ملاحظة: ' + votingNote;
    await navigator.clipboard.writeText(text);
    copied.value = true;
    setTimeout(() => { copied.value = false; }, 2500);
}
const preview = ref('ballot');

async function loadList(yearValue) {
    const filters = new URLSearchParams();
    if (yearValue) filters.set('year', yearValue);
    if (filterTag.value) filters.set('tag_id', filterTag.value);
    list.value = await request('board-decisions?' + filters);
    year.value = list.value.year;
}

async function refreshTimeline() {
    const latest = await request('board-decisions/' + props.decisionId);
    detail.value.events = latest.events;
}

async function loadDetail() {
    detail.value = await request('board-decisions/' + props.decisionId);
    fillIssuance(detail.value.decision);
    preview.value = detail.value.decision.issued_at ? 'decision' : 'ballot';
}

onMounted(() => run(async () => {
    if (view.value === 'list') {
        await Promise.all([loadList(), request('record-tags').then(items => { tags.value = items; })]);
        return;
    }
    if (props.decisionId !== 'new') {
        await loadDetail();
        if (view.value === 'form') {
            const { subject, statement, proposal } = detail.value.decision;
            Object.assign(form, { subject, statement: toEditorHtml(statement) + toEditorHtml(proposal) });
        }
    }
}));

function save() {
    return run(async () => {
        const isNew = props.decisionId === 'new';
        const saved = await request(isNew ? 'board-decisions' : 'board-decisions/' + props.decisionId, {
            method: isNew ? 'POST' : 'PUT',
            body: JSON.stringify(form),
        });
        emit('navigate', '/decisions/' + (isNew ? saved.id : props.decisionId));
    });
}

function act(path, body) {
    return run(async () => {
        const wasClosed = Boolean(detail.value?.decision.closed_at);
        detail.value = await request('board-decisions/' + props.decisionId + path, { method: path.startsWith('/votes') ? 'PUT' : 'POST', body: JSON.stringify(body ?? {}) });
        if (!wasClosed && detail.value.decision.closed_at) fillIssuance(detail.value.decision);
        preview.value = detail.value.decision.issued_at ? 'decision' : 'ballot';
    });
}

function approve() {
    if (window.confirm('اعتماد القرار وطرحه للتصويت؟ سيأخذ الرقم التالي لهذه السنة وتصدر مذكرة التصويت.')) {
        return act('/approve');
    }
}

function remove() {
    const label = decision.value.approved_at ? 'القرار رقم (' + pad(decision.value.decision_number) + ') لسنة ' + decision.value.decision_year : 'مسودة القرار';
    if (!window.confirm('حذف ' + label + '؟')) {
        return;
    }
    return run(async () => {
        await request('board-decisions/' + props.decisionId, { method: 'DELETE' });
        emit('navigate', '/decisions');
    });
}

const canDelete = computed(() => decision.value && abilities.value.manage_users
    && (!decision.value.approved_at || abilities.value.delete_any));
</script>

<template>
    <div class="board-decisions space-y-5">
        <p v-if="error" class="alert" role="alert">{{ error }}</p>

        <!-- Writing or correcting a draft, laid out like a new circular. -->
        <form v-if="view === 'form'" class="space-y-5" @submit.prevent="save">
            <div>
                <h2 class="no-rule text-2xl font-bold">{{ decisionId === 'new' ? 'قرار جديد' : 'تعديل القرار' }}</h2>
                <p class="mt-1 text-sm text-muted-foreground">يُحفظ مسودةً، ثم يعتمده المعتمد فيأخذ رقمه السنوي وتصدر مذكرة التصويت.</p>
            </div>

            <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_22rem]">
                <section class="panel space-y-4 p-5 sm:p-6">
                    <h3 class="flex items-center gap-2 font-bold"><FileText class="size-5 text-royal" /> نص مذكرة التصويت</h3>
                    <label class="block">بشأن (الموضوع) <span class="text-brand-red">*</span>
                        <input v-model="form.subject" required maxlength="300" placeholder="مثال: تكليف حكم ثانٍ ضمن طاقم حكام البطولة العربية للدراجات – سوريا 2026">
                    </label>
                    <div class="space-y-1.5">
                        <p class="text-sm font-medium">البيان ومشروع القرار <span class="text-brand-red">*</span></p>
                        <RichEditor v-model="form.statement" variant="basic" tables direction="rtl" label="البيان ومشروع القرار" min-height="12rem" :disabled="busy" />
                    </div>
                </section>

                <aside class="panel space-y-3 self-start p-5 sm:p-6 text-sm">
                    <h3 class="flex items-center gap-2 font-bold"><Gavel class="size-5 text-royal" /> مراحل القرار</h3>
                    <ol class="space-y-2.5">
                        <li><b>١. مسودة:</b> تكتب البيان ومشروع القرار هنا وتعاين المذكرة.</li>
                        <li><b>٢. اعتماد:</b> يأخذ القرار رقمه وتاريخه، وتصدر مذكرة التصويت بأسماء الأعضاء.</li>
                        <li><b>٣. تصويت:</b> تسجّل صوت كل عضو كما وصل في مجموعة الواتساب.</li>
                        <li><b>٤. إصدار:</b> بعد تصويت الجميع يصدر القرار بعدد الموافقين وغير الموافقين والممتنعين.</li>
                    </ol>
                </aside>
            </div>

            <div class="panel sticky bottom-3 z-20 flex flex-wrap items-center justify-end gap-3 bg-white/95 px-5 py-3 backdrop-blur">
                <Button type="button" variant="outline" :disabled="busy" @click="emit('navigate', decisionId === 'new' ? '/decisions' : '/decisions/' + decisionId)">إلغاء</Button>
                <Button type="submit" class="min-w-32" :disabled="busy || !plainText(form.statement).trim()"><Save class="size-4" /> {{ busy ? 'جارٍ الحفظ…' : 'حفظ المسودة' }}</Button>
            </div>
        </form>

        <!-- One decision: where it stands, what to do next, and its documents. -->
        <template v-else-if="view === 'detail'">
            <Button as="a" href="/decisions" variant="outline" @click.left.exact.prevent="emit('navigate', '/decisions')"><ArrowRight class="size-4" /> كل القرارات</Button>
            <template v-if="decision">
                <header class="decision-hero">
                    <div class="flex flex-wrap items-start justify-between gap-4">
                        <div class="space-y-2">
                            <p class="text-sm text-white/75">
                                <template v-if="decision.approved_at">قرار المكتب التنفيذي رقم ({{ pad(decision.decision_number) }}) لسنة {{ decision.decision_year }} · بتاريخ {{ formatDate(decision.decided_on) }}</template>
                                <template v-else>مسودة قرار — يأخذ رقمه عند الاعتماد</template>
                            </p>
                            <h2 class="no-rule text-2xl font-bold leading-snug text-white">{{ decision.subject }}</h2>
                        </div>
                        <span class="status" :data-status="state.key">{{ state.label }}</span>
                    </div>
                    <ol class="stepper" aria-label="مراحل القرار">
                        <li v-for="(step, index) in steps" :key="step.key" :data-state="index < reached ? 'done' : index === reached ? 'current' : 'next'">
                            <span class="dot"><CheckCircle2 v-if="index < reached || (index === 3 && reached === 3)" class="size-4" /><template v-else>{{ index + 1 }}</template></span>
                            {{ step.label }}
                        </li>
                    </ol>
                    <dl v-if="decision.approved_at" class="tally">
                        <div><dt>الموافقون</dt><dd>{{ counts.agreed }}</dd></div>
                        <div><dt>غير الموافقين</dt><dd>{{ counts.disagreed }}</dd></div>
                        <div><dt>الممتنعون</dt><dd>{{ counts.abstained }}</dd></div>
                        <div><dt>لم يصوّتوا بعد</dt><dd>{{ counts.pending }}</dd></div>
                    </dl>
                </header>

                <!-- The next step, with the one action it needs. -->
                <section v-if="!decision.approved_at" class="next-step">
                    <div class="space-y-1">
                        <h3 class="font-bold text-navy">مسودة بانتظار الاعتماد</h3>
                        <p class="text-sm text-muted-foreground">راجع معاينة المذكرة. عند الاعتماد يأخذ القرار رقمه السنوي وتاريخ اليوم، وتصدر مذكرة التصويت بأسماء الأعضاء الحاليين.</p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        <Button v-if="canEdit" variant="outline" :disabled="busy" @click="emit('navigate', '/decisions/' + decisionId + '/edit')"><PenLine class="size-4" /> تعديل</Button>
                        <Button v-if="abilities.approve" :disabled="busy" @click="approve"><Stamp class="size-4" /> اعتماد وطرح للتصويت</Button>
                    </div>
                </section>
                <section v-else-if="decision.closed_at && !decision.issued_at" class="next-step">
                    <div class="w-full space-y-3">
                        <div class="space-y-1">
                            <h3 class="font-bold text-navy">اكتمل التصويت</h3>
                            <p class="text-sm text-muted-foreground">وافق {{ counts.agreed }} من أصل {{ counts.voters }}. راجع بيان القرار ونصه قبل الإصدار.</p>
                        </div>
                        <div class="space-y-1.5">
                            <p class="text-sm font-medium">بيان القرار <span class="text-brand-red">*</span></p>
                            <RichEditor v-model="issuance.issued_statement" variant="basic" tables direction="rtl" label="بيان القرار" min-height="8rem" :disabled="busy || !abilities.approve" />
                        </div>
                        <div class="space-y-1.5">
                            <p class="text-sm font-medium">نص القرار <span class="text-brand-red">*</span></p>
                            <RichEditor v-model="issuance.decision" variant="basic" tables direction="rtl" label="نص القرار" min-height="8rem" :disabled="busy || !abilities.approve" />
                        </div>
                        <div class="flex justify-end">
                            <Button v-if="abilities.approve" :disabled="busy || !plainText(issuance.issued_statement).trim() || !plainText(issuance.decision).trim()" @click="act('/issue', issuance)"><Gavel class="size-4" /> إصدار القرار</Button>
                        </div>
                    </div>
                </section>

                <div class="grid gap-5 lg:grid-cols-[minmax(0,1fr)_24rem]">
                    <section class="space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div class="segmented" role="tablist" aria-label="المستند المعروض">
                                <button type="button" role="tab" :aria-selected="preview === 'ballot'" @click="preview = 'ballot'">
                                    <Eye class="size-4" /> {{ decision.approved_at ? 'مذكرة التصويت' : 'معاينة المذكرة' }}
                                </button>
                                <button v-if="decision.issued_at" type="button" role="tab" :aria-selected="preview === 'decision'" @click="preview = 'decision'">
                                    <Gavel class="size-4" /> القرار الصادر
                                </button>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <Button v-if="decision.approved_at && !decision.issued_at" variant="outline" @click="copyMessage">
                                    <component :is="copied ? Check : ClipboardCopy" class="size-4" /> {{ copied ? 'نُسخت الرسالة' : 'نسخ رسالة الواتساب' }}
                                </Button>
                                <Button as="a" variant="outline" :href="preview === 'decision' ? pdfUrl : ballotUrl"><Download class="size-4" /> تحميل PDF</Button>
                            </div>
                        </div>
                        <PdfPreview :key="preview + decision.updated_at + decision.issued_at + counts.pending"
                                    :src="(preview === 'decision' ? pdfUrl : ballotUrl) + '?inline=1'" :label="decision.subject" />
                    </section>

                    <section v-if="decision.approved_at" class="panel self-start p-5 sm:p-6">
                        <h3 class="flex items-center gap-2 font-bold"><Users class="size-5 text-royal" /> تصويت الأعضاء</h3>
                        <p class="mt-1 text-xs text-muted-foreground">
                            <template v-if="decision.issued_at"><Lock class="inline size-3" /> صدر القرار<template v-if="abilities.edit_record_content">؛ يمكنك كمدير تصحيح أي صوت.</template></template>
                            <template v-else>سجّل صوت كل عضو كما وصل في مجموعة الواتساب.</template>
                        </p>
                        <ul class="mt-4 space-y-2">
                            <li v-for="member in detail.votes" :key="member.member_id" class="space-y-2 rounded-lg border p-3">
                                <div class="flex items-baseline justify-between gap-2">
                                    <p class="text-sm font-semibold">{{ member.honorific }} / {{ member.name }}</p>
                                    <span class="shrink-0 text-xs text-muted-foreground">{{ member.position }}</span>
                                </div>
                                <div class="choices" role="group" :aria-label="'صوت ' + member.name">
                                    <button v-for="choice in choices" :key="choice.value" type="button" :data-choice="choice.value"
                                            :aria-pressed="member.vote === choice.value" :disabled="busy || !canVote"
                                            @click="act('/votes/' + member.member_id, { vote: member.vote === choice.value ? 'pending' : choice.value })">
                                        <component :is="choice.icon" class="size-3.5" /> {{ choice.label }}
                                    </button>
                                </div>
                            </li>
                        </ul>
                    </section>
                    <section v-else class="panel space-y-4 self-start p-5 sm:p-6">
                        <div class="space-y-1.5">
                            <h3 class="flex items-center gap-2 font-bold"><FileText class="size-5 text-royal" /> البيان ومشروع القرار</h3>
                            <div class="rich-text text-sm leading-loose" v-html="renderRich(decision.statement)" />
                            <div v-if="decision.proposal" class="rich-text text-sm leading-loose" v-html="renderRich(decision.proposal)" />
                        </div>
                        <div v-if="decision.decision" class="space-y-1.5 border-t pt-4">
                            <h3 class="flex items-center gap-2 font-bold"><Gavel class="size-5 text-royal" /> نص القرار</h3>
                            <div class="rich-text text-sm leading-loose" v-html="renderRich(decision.decision)" />
                        </div>
                    </section>
                </div>

                <BoardDecisionResources :key="decisionId" :decision-id="decisionId" :can-write="Boolean(abilities.write)" @changed="run(refreshTimeline)" />
                <BoardDecisionTimeline :events="detail.events" :decision-id="decisionId" />

                <div class="flex flex-wrap justify-end gap-2">
                    <Button v-if="canEdit && decision.approved_at" variant="ghost" :disabled="busy" @click="emit('navigate', '/decisions/' + decisionId + '/edit')"><PenLine class="size-4" /> تعديل النص</Button>
                    <Button v-if="canDelete" variant="ghost" class="text-destructive" :disabled="busy" @click="remove"><Trash2 class="size-4" /> {{ decision.approved_at ? 'حذف القرار' : 'حذف المسودة' }}</Button>
                </div>
            </template>
        </template>

        <!-- The year's decisions, drafts first. -->
        <template v-else>
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h2 class="no-rule text-2xl font-bold">قرارات المكتب التنفيذي</h2>
                    <p class="mt-1 text-sm text-muted-foreground">مسودة، ثم اعتماد يمنح الرقم ومذكرة التصويت، ثم تصويت الأعضاء، ثم الإصدار.</p>
                </div>
                <div class="flex items-center gap-2">
                    <label class="flex items-center gap-2 text-sm">السنة
                        <select v-model.number="year" class="mt-0! w-28!" :disabled="busy || !list" @change="run(() => loadList(year))">
                            <option v-for="option in list?.years" :key="option" :value="option">{{ option }}</option>
                        </select>
                    </label>
                    <label class="flex items-center gap-2 text-sm">الوسم
                        <select v-model="filterTag" class="mt-0!" :disabled="busy || !list" @change="run(() => loadList(year))">
                            <option value="">كل الوسوم</option>
                            <option v-for="tag in tags" :key="tag.id" :value="tag.id">{{ tag.name }}</option>
                        </select>
                    </label>
                    <Button v-if="abilities.write" as="a" href="/decisions/new" @click.left.exact.prevent="emit('navigate', '/decisions/new')"><Plus class="size-4" /> قرار جديد</Button>
                </div>
            </div>

            <section v-if="list" class="panel">
                <ul v-if="list.decisions.length" class="divide-y">
                    <li v-for="item in list.decisions" :key="item.id">
                        <a :href="'/decisions/' + item.id" class="decision-row" @click.left.exact.prevent="emit('navigate', '/decisions/' + item.id)">
                            <span class="number-block" :data-draft="!item.approved_at">
                                <template v-if="item.approved_at"><strong>{{ pad(item.decision_number) }}</strong><span>{{ item.decision_year }}</span></template>
                                <template v-else><PenLine class="size-4" /><span>مسودة</span></template>
                            </span>
                            <span class="min-w-0 flex-1">
                                <span class="block truncate font-semibold">{{ item.subject }}</span>
                                <span class="block text-sm text-muted-foreground">{{ item.approved_at ? formatDate(item.decided_on) : 'أُنشئت ' + formatDate(item.created_at) }}</span>
                            </span>
                            <span v-if="item.approved_at" class="hidden w-40 shrink-0 space-y-1 sm:block" aria-hidden="true">
                                <span class="vote-bar">
                                    <span class="bg-emerald-600" :style="{ width: item.agreed / Math.max(item.voters, 1) * 100 + '%' }" />
                                    <span class="bg-red-600" :style="{ width: item.disagreed / Math.max(item.voters, 1) * 100 + '%' }" />
                                </span>
                                <span class="block text-xs text-muted-foreground tabular-nums">{{ item.voters - item.pending }} من {{ item.voters }} صوّتوا</span>
                            </span>
                            <span class="status" :data-status="status(item).key">{{ status(item).label }}</span>
                        </a>
                    </li>
                </ul>
                <div v-else class="grid place-items-center gap-3 px-6 py-14 text-center">
                    <span class="grid size-12 place-items-center rounded-full bg-blue-50 text-royal"><Gavel class="size-6" /></span>
                    <p class="text-muted-foreground">{{ filterTag ? 'لا توجد قرارات مطابقة للوسم.' : 'لا توجد قرارات في سنة ' + list.year + '.' }}</p>
                    <Button v-if="abilities.write" variant="outline" @click="emit('navigate', '/decisions/new')"><Plus class="size-4" /> كتابة أول قرار</Button>
                </div>
            </section>
            <p v-else-if="busy" role="status" class="text-sm text-muted-foreground">جارٍ تحميل القرارات…</p>
        </template>
    </div>
</template>

<style scoped>
@reference "../../css/app.css";
.decision-hero { @apply space-y-6 rounded-2xl bg-navy p-6 text-white md:p-8; background-image: radial-gradient(circle at 0% 0%, rgb(27 114 204 / 0.45), transparent 55%); }
.stepper { @apply grid grid-cols-4 gap-2 text-sm; }
.stepper li { @apply flex items-center gap-2 rounded-lg border border-white/15 px-3 py-2 text-white/60; }
.stepper li[data-state="done"] { @apply border-white/30 bg-white/10 text-white; }
.stepper li[data-state="current"] { @apply border-white bg-white font-semibold text-navy; }
.stepper .dot { @apply grid size-6 shrink-0 place-items-center rounded-full border border-current text-xs tabular-nums; }
.stepper li[data-state="done"] .dot { @apply border-transparent; }
.tally { @apply grid grid-cols-2 gap-px overflow-hidden rounded-xl bg-white/15 sm:grid-cols-4; }
.tally > div { @apply bg-navy px-4 py-3; }
.tally dt { @apply text-xs text-white/70; }
.tally dd { @apply text-3xl font-bold tabular-nums; }
.status { @apply shrink-0 rounded-full px-3 py-1 text-xs font-semibold whitespace-nowrap; }
.status[data-status="draft"] { @apply bg-slate-100 text-slate-700; }
.status[data-status="open"] { @apply bg-amber-100 text-amber-900; }
.status[data-status="ready"] { @apply bg-sky-100 text-sky-900; }
.status[data-status="passed"] { @apply bg-emerald-100 text-emerald-800; }
.status[data-status="failed"] { @apply bg-red-100 text-red-800; }
.next-step { @apply flex flex-wrap items-center justify-between gap-4 rounded-xl border-2 border-royal/40 bg-blue-50/60 p-5; }
.segmented { @apply inline-flex overflow-hidden rounded-lg border bg-card; }
.segmented button { @apply inline-flex items-center gap-1.5 px-3.5 py-2 text-sm font-medium text-muted-foreground; }
.segmented button + button { @apply border-s; }
.segmented button[aria-selected="true"] { @apply bg-royal text-white; }
.choices { @apply grid grid-cols-3 overflow-hidden rounded-md border; }
.choices button { @apply inline-flex items-center justify-center gap-1 py-1.5 text-sm transition-colors hover:bg-muted disabled:cursor-not-allowed disabled:opacity-60; }
.choices button + button { @apply border-s; }
.choices button[data-choice="agree"][aria-pressed="true"] { @apply bg-emerald-600 text-white; }
.choices button[data-choice="disagree"][aria-pressed="true"] { @apply bg-red-600 text-white; }
.choices button[data-choice="abstain"][aria-pressed="true"] { @apply bg-slate-500 text-white; }
.decision-row { @apply flex items-center gap-4 px-4 py-3.5 transition-colors hover:bg-accent/60 md:px-5; }
.number-block { @apply grid w-16 shrink-0 place-items-center rounded-lg border bg-card py-1.5 text-center leading-tight text-navy; }
.number-block[data-draft="true"] { @apply border-dashed text-muted-foreground; }
.number-block strong { @apply text-xl tabular-nums; }
.number-block span { @apply text-[0.65rem] text-muted-foreground; }
.vote-bar { @apply flex h-1.5 w-full overflow-hidden rounded-full bg-muted; }
</style>
