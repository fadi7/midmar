<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { Bot, Check, Copy, KeyRound, Plus, ShieldAlert, Trash2, UserRound } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { request } from '@/api';

const props = defineProps({
    busy: Boolean,
    run: { type: Function, required: true },
    me: { type: Object, default: null },
    /** Account to select first (from ?user=). */
    initialUser: { type: [Number, String], default: null },
});

const abilityInfo = {
    'records:read': ['قراءة', 'الاطلاع على المعاملات والملفات'],
    'records:write': ['كتابة', 'تسجيل الوارد وكتابة المسودات والربط والمرفقات'],
    'records:approve': ['اعتماد', 'اعتماد وإصدار الكتب'],
    'users:manage': ['إدارة', 'إدارة المستخدمين والرموز (للمدير فقط)'],
};
const grantable = computed(() => Object.keys(abilityInfo).filter(key => key !== 'users:manage' || props.me?.abilities?.manage_users));

const accounts = ref([]);
const selectedId = ref(props.initialUser ? Number(props.initialUser) : null);
const tokens = ref([]);
const creating = ref(false);
const form = ref({});
const created = ref(null); // the new token, shown once
const copied = ref(false);
const revoking = ref(null);
const formError = ref('');

const selected = computed(() => accounts.value.find(account => account.id === selectedId.value) ?? null);

async function loadTokens() {
    tokens.value = selectedId.value ? await request('users/' + selectedId.value + '/tokens') ?? [] : [];
}

onMounted(() => props.run(async () => {
    accounts.value = await request('token-accounts') ?? [];
    if (!selected.value) selectedId.value = accounts.value.find(account => account.is_agent)?.id ?? accounts.value[0]?.id ?? null;
    await loadTokens();
}));

function select(id) {
    if (id === selectedId.value) return;
    selectedId.value = id;
    creating.value = false;
    created.value = null;
    revoking.value = null;
    history.replaceState(history.state, '', '/tokens?user=' + id);
    props.run(loadTokens);
}

function startCreate() {
    creating.value = true;
    created.value = null;
    formError.value = '';
    form.value = { name: '', abilities: ['records:read', 'records:write', 'records:approve'], expires_at: '' };
}

function toggleAbility(key) {
    const list = form.value.abilities;
    form.value.abilities = list.includes(key) ? list.filter(item => item !== key) : [...list, key];
}

function create() {
    formError.value = '';
    if (!form.value.abilities.length) {
        formError.value = 'اختر صلاحية واحدة على الأقل.';
        return;
    }
    const body = { name: form.value.name, abilities: form.value.abilities };
    if (form.value.expires_at) body.expires_at = form.value.expires_at + 'T23:59:59';
    return props.run(async () => {
        try {
            created.value = await request('users/' + selectedId.value + '/tokens', { method: 'POST', body: JSON.stringify(body) });
        } catch (failure) {
            formError.value = failure.message;
            return;
        }
        creating.value = false;
        copied.value = false;
        await refresh();
    });
}

async function refresh() {
    const [list, people] = await Promise.all([loadTokens(), request('token-accounts')]);
    accounts.value = people ?? accounts.value;
    return list;
}

async function copy() {
    await navigator.clipboard.writeText(created.value.token);
    copied.value = true;
}

const revoke = token => props.run(async () => {
    await request('users/' + selectedId.value + '/tokens/' + token.id, { method: 'DELETE' });
    revoking.value = null;
    if (created.value?.id === token.id) created.value = null;
    await refresh();
});

const date = value => value ? String(value).slice(0, 10) : '—';
const today = new Date().toISOString().slice(0, 10);
watch(() => props.initialUser, value => value && select(Number(value)));
</script>

<template>
    <div class="space-y-5">
        <div>
            <h2 class="no-rule text-2xl font-bold">رموز الوصول (API)</h2>
            <p class="mt-1 text-sm text-muted-foreground">رموز يستخدمها الوكلاء الذكيون والأنظمة الأخرى للعمل على مضمار عبر الواجهة البرمجية.</p>
        </div>

        <div class="grid gap-5 lg:grid-cols-[18rem_1fr]">
            <!-- Accounts -->
            <nav class="panel h-fit p-2" aria-label="الحسابات">
                <p v-if="!accounts.length" class="p-3 text-sm text-muted-foreground">لا توجد حسابات وكلاء بعد. يمكن إنشاء وكيل ذكي من صفحة المستخدمين.</p>
                <button v-for="account in accounts" :key="account.id" type="button"
                    class="flex w-full items-center gap-3 rounded-lg p-2.5 text-start transition"
                    :class="account.id === selectedId ? 'bg-blue-50 text-royal' : 'hover:bg-muted/60'" @click="select(account.id)">
                    <span class="grid size-8 shrink-0 place-items-center rounded-full" :class="account.is_agent ? 'bg-violet-50 text-violet-700' : 'bg-muted'">
                        <Bot v-if="account.is_agent" class="size-4" /><UserRound v-else class="size-4" />
                    </span>
                    <span class="min-w-0 flex-1">
                        <b class="block truncate text-sm">{{ account.name }}</b>
                        <small class="block truncate text-xs text-muted-foreground" dir="ltr">{{ account.email }}</small>
                    </span>
                    <span v-if="account.active_tokens" class="rounded-full bg-muted px-2 text-xs tabular-nums text-muted-foreground">{{ account.active_tokens }}</span>
                </button>
            </nav>

            <!-- Tokens of the selected account -->
            <section v-if="selected" class="space-y-4">
                <div class="panel flex flex-wrap items-center justify-between gap-3 p-4">
                    <div>
                        <h3 class="font-bold">{{ selected.name }}</h3>
                        <p class="text-sm text-muted-foreground">{{ selected.is_agent ? 'وكيل ذكي' : 'موظف' }}<template v-if="!selected.active"> · الحساب موقوف</template></p>
                    </div>
                    <Button :disabled="busy || !selected.active" @click="startCreate"><Plus class="size-4" /> رمز جديد</Button>
                </div>

                <!-- Shown once -->
                <div v-if="created" class="panel space-y-3 border-emerald-300 bg-emerald-50/60 p-4">
                    <p class="flex items-center gap-2 font-bold text-emerald-900"><ShieldAlert class="size-5" /> انسخ الرمز الآن؛ لن يظهر مرة أخرى.</p>
                    <div class="flex gap-2">
                        <code class="min-w-0 flex-1 truncate rounded-lg border bg-white px-3 py-2 font-mono text-sm" dir="ltr">{{ created.token }}</code>
                        <Button variant="outline" @click="copy"><Check v-if="copied" class="size-4 text-emerald-600" /><Copy v-else class="size-4" /> {{ copied ? 'نُسخ' : 'نسخ' }}</Button>
                    </div>
                    <p class="text-xs text-emerald-900/80">يُرسل في كل طلب كترويسة: <code dir="ltr">Authorization: Bearer &lt;الرمز&gt;</code></p>
                    <Button variant="ghost" size="sm" @click="created = null">تم</Button>
                </div>

                <form v-if="creating" class="panel space-y-4 p-4" @submit.prevent="create">
                    <p v-if="formError" role="alert" class="alert">{{ formError }}</p>
                    <label class="block space-y-1.5 text-sm font-medium">اسم الرمز <small class="font-normal text-muted-foreground">(مثلًا: وكيل الأرشفة اليومي)</small>
                        <Input v-model="form.name" required maxlength="120" />
                    </label>
                    <fieldset>
                        <legend class="mb-2 text-sm font-medium">الصلاحيات</legend>
                        <div class="grid gap-2 sm:grid-cols-2">
                            <label v-for="key in grantable" :key="key" class="flex cursor-pointer items-start gap-3 rounded-lg border p-3"
                                :class="form.abilities.includes(key) && 'border-royal bg-blue-50/40'">
                                <input type="checkbox" class="mt-1" :checked="form.abilities.includes(key)" @change="toggleAbility(key)">
                                <span><b class="block text-sm">{{ abilityInfo[key][0] }} <code class="text-xs font-normal text-muted-foreground" dir="ltr">{{ key }}</code></b>
                                    <small class="text-muted-foreground">{{ abilityInfo[key][1] }}</small></span>
                            </label>
                        </div>
                        <p class="mt-2 text-xs text-muted-foreground">صلاحيات الرمز لا تتجاوز أدوار الحساب نفسه.</p>
                    </fieldset>
                    <label class="block max-w-xs space-y-1.5 text-sm font-medium">ينتهي في <small class="font-normal text-muted-foreground">(اختياري)</small>
                        <Input v-model="form.expires_at" type="date" :min="today" />
                    </label>
                    <div class="flex gap-2">
                        <Button type="submit" :disabled="busy"><KeyRound class="size-4" /> إنشاء الرمز</Button>
                        <Button type="button" variant="outline" :disabled="busy" @click="creating = false">إلغاء</Button>
                    </div>
                </form>

                <div class="panel overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="border-b bg-muted/40 text-muted-foreground">
                            <tr>
                                <th class="p-3 text-start font-medium">الرمز</th>
                                <th class="p-3 text-start font-medium">الصلاحيات</th>
                                <th class="p-3 text-start font-medium">آخر استخدام</th>
                                <th class="p-3 text-start font-medium">الانتهاء</th>
                                <th class="p-3"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr v-for="token in tokens" :key="token.id" :class="token.expired && 'opacity-60'">
                                <td class="p-3"><b>{{ token.name }}</b><small class="block text-xs text-muted-foreground">أُنشئ {{ date(token.created_at) }}</small></td>
                                <td class="p-3">
                                    <div class="flex flex-wrap gap-1">
                                        <span v-for="ability in token.abilities" :key="ability" class="rounded-full border px-2 py-0.5 text-xs text-muted-foreground">{{ abilityInfo[ability]?.[0] ?? ability }}</span>
                                    </div>
                                </td>
                                <td class="p-3 tabular-nums">{{ token.last_used_at ? date(token.last_used_at) : 'لم يُستخدم' }}</td>
                                <td class="p-3 tabular-nums">
                                    <span v-if="token.expired" class="rounded-full bg-red-50 px-2 py-0.5 text-xs text-red-700">منتهٍ</span>
                                    <template v-else>{{ token.expires_at ? date(token.expires_at) : 'بلا انتهاء' }}</template>
                                </td>
                                <td class="p-3 text-end">
                                    <template v-if="revoking === token.id">
                                        <Button variant="destructive" size="sm" :disabled="busy" @click="revoke(token)">تأكيد الإلغاء</Button>
                                        <Button variant="ghost" size="sm" :disabled="busy" @click="revoking = null">تراجع</Button>
                                    </template>
                                    <Button v-else variant="ghost" size="sm" class="text-red-700 hover:bg-red-50" :disabled="busy" @click="revoking = token.id"><Trash2 class="size-4" /> إلغاء</Button>
                                </td>
                            </tr>
                            <tr v-if="!tokens.length"><td colspan="5" class="p-8 text-center text-muted-foreground">لا توجد رموز لهذا الحساب.</td></tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </div>
</template>
