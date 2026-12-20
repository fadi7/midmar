<script setup>
import { computed, onMounted, ref } from 'vue';
import { Bot, KeyRound, MonitorSmartphone, Plus, Search, ShieldCheck, UserRound, X } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { request } from '@/api';

const props = defineProps({
    busy: Boolean,
    run: { type: Function, required: true },
    me: { type: Object, default: null },
});
const emit = defineEmits(['navigate']);

const roles = [
    { key: 'admin', label: 'مدير النظام', hint: 'كل الصلاحيات، وإدارة المستخدمين وتغيير أرقام الصادر' },
    { key: 'approver', label: 'معتمد', hint: 'اعتماد وإصدار الكتب وإدارة الموقعين' },
    { key: 'clerk', label: 'مدخل بيانات', hint: 'تسجيل الوارد وكتابة المسودات' },
    { key: 'viewer', label: 'اطلاع', hint: 'قراءة فقط' },
];
const roleLabel = Object.fromEntries(roles.map(role => [role.key, role.label]));

const users = ref([]);
const query = ref('');
const kind = ref('all'); // all | people | agents
const editing = ref(null); // null | {} (new) | user
const form = ref({});
const formError = ref('');

const load = () => props.run(async () => {
    users.value = await request('users') ?? [];
});
onMounted(load);

const shown = computed(() => {
    const text = query.value.trim().toLowerCase();
    return users.value.filter(user => (kind.value === 'all' || (kind.value === 'agents') === user.is_agent)
        && (!text || user.name.toLowerCase().includes(text) || user.email.toLowerCase().includes(text)));
});
const counts = computed(() => ({
    people: users.value.filter(user => !user.is_agent).length,
    agents: users.value.filter(user => user.is_agent).length,
    inactive: users.value.filter(user => !user.active).length,
}));

function open(user = null) {
    editing.value = user ?? {};
    formError.value = '';
    form.value = user
        ? { name: user.name, email: user.email, password: '', roles: [...user.roles], active: user.active, is_agent: user.is_agent }
        : { name: '', email: '', password: '', roles: ['clerk'], active: true, is_agent: false };
}

function toggleRole(key) {
    const list = form.value.roles;
    form.value.roles = list.includes(key) ? list.filter(role => role !== key) : [...list, key];
}

function save() {
    formError.value = '';
    if (!form.value.roles.length) {
        formError.value = 'اختر دورًا واحدًا على الأقل.';
        return;
    }
    const isNew = !editing.value.id;
    const body = { name: form.value.name, email: form.value.email, roles: form.value.roles, active: form.value.active };
    if (isNew) body.is_agent = form.value.is_agent;
    if (!form.value.is_agent && form.value.password) body.password = form.value.password;
    return props.run(async () => {
        try {
            await request(isNew ? 'users' : 'users/' + editing.value.id, { method: isNew ? 'POST' : 'PATCH', body: JSON.stringify(body) });
        } catch (failure) {
            formError.value = failure.message;
            return;
        }
        editing.value = null;
        users.value = await request('users') ?? [];
    });
}

function toggleActive(user) {
    return props.run(async () => {
        await request('users/' + user.id, { method: 'PATCH', body: JSON.stringify({ active: !user.active }) });
        users.value = await request('users') ?? [];
    });
}

const isSelf = user => props.me && user.id === props.me.id;

/** Signed-in browsers of one user. */
const sessionsOf = ref(null);
const sessions = ref([]);
const loadSessions = user => props.run(async () => {
    sessions.value = await request('users/' + user.id + '/sessions') ?? [];
});
function openSessions(user) {
    sessionsOf.value = user;
    sessions.value = [];
    loadSessions(user);
}
function endSession(session) {
    const user = sessionsOf.value;
    return props.run(async () => {
        await request('users/' + user.id + '/sessions/' + session.id, { method: 'DELETE' });
        sessions.value = await request('users/' + user.id + '/sessions') ?? [];
    });
}
function endAllSessions() {
    const user = sessionsOf.value;
    return props.run(async () => {
        await request('users/' + user.id + '/sessions', { method: 'DELETE' });
        sessions.value = await request('users/' + user.id + '/sessions') ?? [];
    });
}
const formatTime = value => new Date(value).toLocaleString('ar', { dateStyle: 'medium', timeStyle: 'short' });
</script>

<template>
    <div class="space-y-5">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <h2 class="no-rule text-2xl font-bold">المستخدمون</h2>
                <p class="mt-1 text-sm text-muted-foreground">{{ counts.people }} موظف · {{ counts.agents }} وكيل ذكي<template v-if="counts.inactive"> · {{ counts.inactive }} موقوف</template></p>
            </div>
            <Button :disabled="busy" @click="open()"><Plus class="size-4" /> مستخدم جديد</Button>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <div class="relative min-w-60 flex-1">
                <Search class="pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                <Input v-model="query" placeholder="ابحث بالاسم أو البريد" class="ps-9" />
            </div>
            <div class="flex items-center gap-1 rounded-lg border bg-white p-1" role="group" aria-label="نوع الحساب">
                <button v-for="[value, text] in [['all', 'الكل'], ['people', 'موظفون'], ['agents', 'وكلاء ذكيون']]" :key="value" type="button"
                    class="rounded-md px-3 py-1.5 text-sm transition" :class="kind === value ? 'bg-royal text-white' : 'text-muted-foreground hover:bg-muted'"
                    @click="kind = value">{{ text }}</button>
            </div>
        </div>

        <div class="panel overflow-x-auto">
            <table class="w-full text-sm">
                <thead class="border-b bg-muted/40 text-start text-muted-foreground">
                    <tr>
                        <th class="p-3 text-start font-medium">المستخدم</th>
                        <th class="p-3 text-start font-medium">الأدوار</th>
                        <th class="p-3 text-start font-medium">الحالة</th>
                        <th class="p-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="user in shown" :key="user.id" :class="!user.active && 'opacity-60'">
                        <td class="p-3">
                            <div class="flex items-center gap-3">
                                <span class="grid size-9 shrink-0 place-items-center rounded-full font-bold" :class="user.is_agent ? 'bg-violet-50 text-violet-700' : 'bg-blue-50 text-royal'">
                                    <Bot v-if="user.is_agent" class="size-4" /><template v-else>{{ user.name.charAt(0) }}</template>
                                </span>
                                <span class="min-w-0">
                                    <b class="block truncate">{{ user.name }} <small v-if="isSelf(user)" class="font-normal text-muted-foreground">(أنت)</small></b>
                                    <span class="block truncate text-xs text-muted-foreground" dir="ltr">{{ user.email }}</span>
                                </span>
                            </div>
                        </td>
                        <td class="p-3">
                            <div class="flex flex-wrap gap-1">
                                <span v-for="role in user.roles" :key="role" class="rounded-full px-2 py-0.5 text-xs"
                                    :class="role === 'admin' ? 'bg-navy text-white' : 'border text-muted-foreground'">{{ roleLabel[role] ?? role }}</span>
                                <span v-if="user.is_agent" class="rounded-full bg-violet-50 px-2 py-0.5 text-xs text-violet-700">وكيل ذكي</span>
                                <span v-if="!user.is_agent && user.roles.includes('admin')" class="rounded-full px-2 py-0.5 text-xs"
                                    :class="user.two_factor ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900'">{{ user.two_factor ? 'التحقق بخطوتين مفعل' : 'بدون تحقق بخطوتين' }}</span>
                            </div>
                        </td>
                        <td class="p-3">
                            <span class="inline-flex items-center gap-1.5 text-xs">
                                <i class="size-2 rounded-full" :class="user.active ? 'bg-emerald-500' : 'bg-slate-400'"></i>{{ user.active ? 'مفعل' : 'موقوف' }}
                            </span>
                        </td>
                        <td class="p-3">
                            <div class="flex justify-end gap-1">
                                <Button v-if="user.is_agent" variant="ghost" size="sm" as="a" :href="'/tokens?user=' + user.id"
                                    @click.left.exact.prevent="emit('navigate', '/tokens?user=' + user.id)"><KeyRound class="size-4" /> الرموز</Button>
                                <Button v-else variant="ghost" size="sm" :disabled="busy" @click="openSessions(user)"><MonitorSmartphone class="size-4" /> الجلسات</Button>
                                <Button variant="ghost" size="sm" :disabled="busy" @click="open(user)">تعديل</Button>
                                <Button v-if="!isSelf(user)" variant="ghost" size="sm" :disabled="busy"
                                    :class="user.active ? 'text-red-700 hover:bg-red-50' : 'text-emerald-700 hover:bg-emerald-50'"
                                    @click="toggleActive(user)">{{ user.active ? 'إيقاف' : 'تفعيل' }}</Button>
                            </div>
                        </td>
                    </tr>
                    <tr v-if="!shown.length"><td colspan="4" class="p-8 text-center text-muted-foreground">لا يوجد مستخدمون مطابقون.</td></tr>
                </tbody>
            </table>
        </div>

        <!-- Sessions panel -->
        <div v-if="sessionsOf" class="fixed inset-0 z-50 flex justify-start bg-black/30" @click.self="sessionsOf = null" @keydown.esc="sessionsOf = null">
            <div class="flex h-full w-full max-w-md flex-col bg-white shadow-xl">
                <div class="flex items-center justify-between border-b p-4">
                    <h3 class="flex items-center gap-2 font-bold"><MonitorSmartphone class="size-5 text-royal" /> جلسات {{ sessionsOf.name }}</h3>
                    <Button type="button" variant="ghost" size="icon" aria-label="إغلاق" @click="sessionsOf = null"><X class="size-4" /></Button>
                </div>
                <ul class="flex-1 divide-y overflow-y-auto">
                    <li v-for="session in sessions" :key="session.id" class="flex items-center gap-3 p-4">
                        <span class="min-w-0 flex-1">
                            <b class="block text-sm">{{ session.browser }} على {{ session.platform }}
                                <small v-if="session.current" class="rounded-full bg-emerald-50 px-2 font-normal text-emerald-800">هذا المتصفح</small></b>
                            <span class="block text-xs text-muted-foreground"><bdi dir="ltr">{{ session.ip_address ?? '—' }}</bdi> · آخر نشاط {{ formatTime(session.last_active_at) }}</span>
                        </span>
                        <Button v-if="!session.current" variant="ghost" size="sm" class="text-red-700 hover:bg-red-50" :disabled="busy" @click="endSession(session)">إنهاء</Button>
                    </li>
                    <li v-if="!sessions.length" class="p-8 text-center text-sm text-muted-foreground">{{ busy ? 'جارٍ التحميل…' : 'لا توجد جلسات مفتوحة.' }}</li>
                </ul>
                <div v-if="sessions.some(session => !session.current)" class="border-t p-4">
                    <Button variant="outline" class="w-full text-red-700 hover:bg-red-50" :disabled="busy" @click="endAllSessions">إنهاء كل الجلسات الأخرى</Button>
                </div>
            </div>
        </div>

        <!-- Create / edit panel -->
        <div v-if="editing" class="fixed inset-0 z-50 flex justify-start bg-black/30" @click.self="editing = null" @keydown.esc="editing = null">
            <form class="flex h-full w-full max-w-md flex-col bg-white shadow-xl" @submit.prevent="save">
                <div class="flex items-center justify-between border-b p-4">
                    <h3 class="flex items-center gap-2 font-bold"><UserRound class="size-5 text-royal" /> {{ editing.id ? 'تعديل مستخدم' : 'مستخدم جديد' }}</h3>
                    <Button type="button" variant="ghost" size="icon" aria-label="إغلاق" @click="editing = null"><X class="size-4" /></Button>
                </div>
                <div class="flex-1 space-y-4 overflow-y-auto p-4">
                    <p v-if="formError" role="alert" class="alert">{{ formError }}</p>

                    <fieldset v-if="!editing.id" class="grid grid-cols-2 gap-2">
                        <legend class="mb-2 text-sm font-medium">نوع الحساب</legend>
                        <label class="flex cursor-pointer items-center gap-2 rounded-lg border p-3 text-sm" :class="!form.is_agent && 'border-royal bg-blue-50/50'">
                            <input v-model="form.is_agent" type="radio" :value="false" class="sr-only"><UserRound class="size-4" /> موظف
                        </label>
                        <label class="flex cursor-pointer items-center gap-2 rounded-lg border p-3 text-sm" :class="form.is_agent && 'border-violet-500 bg-violet-50/50'">
                            <input v-model="form.is_agent" type="radio" :value="true" class="sr-only"><Bot class="size-4" /> وكيل ذكي (API)
                        </label>
                    </fieldset>

                    <label class="block space-y-1.5 text-sm font-medium">الاسم <Input v-model="form.name" required maxlength="180" /></label>
                    <label class="block space-y-1.5 text-sm font-medium">البريد الإلكتروني <Input v-model="form.email" type="email" required maxlength="254" dir="ltr" /></label>
                    <label v-if="!form.is_agent" class="block space-y-1.5 text-sm font-medium">
                        كلمة المرور <small v-if="editing.id" class="font-normal text-muted-foreground">(اتركها فارغة لعدم التغيير)</small>
                        <Input v-model="form.password" type="password" autocomplete="new-password" :required="!editing.id" minlength="8" maxlength="72" dir="ltr" />
                    </label>
                    <p v-else class="rounded-lg bg-violet-50 p-3 text-sm text-violet-900">الوكيل الذكي لا يسجل الدخول بكلمة مرور؛ يعمل برمز وصول (API) تنشئه من صفحة رموز الوصول.</p>

                    <fieldset class="space-y-2">
                        <legend class="mb-2 text-sm font-medium">الأدوار</legend>
                        <label v-for="role in roles" :key="role.key" class="flex cursor-pointer items-start gap-3 rounded-lg border p-3 transition"
                            :class="form.roles.includes(role.key) && 'border-royal bg-blue-50/40'">
                            <input type="checkbox" class="mt-1" :checked="form.roles.includes(role.key)" @change="toggleRole(role.key)">
                            <span>
                                <b class="flex items-center gap-1 text-sm"><ShieldCheck v-if="role.key === 'admin'" class="size-4 text-royal" />{{ role.label }}</b>
                                <small class="text-muted-foreground">{{ role.hint }}</small>
                            </span>
                        </label>
                    </fieldset>

                    <label v-if="editing.id && !isSelf(editing)" class="flex items-center gap-2 text-sm">
                        <input v-model="form.active" type="checkbox"> الحساب مفعل
                    </label>
                </div>
                <div class="flex gap-2 border-t p-4">
                    <Button type="submit" class="flex-1" :disabled="busy">حفظ</Button>
                    <Button type="button" variant="outline" :disabled="busy" @click="editing = null">إلغاء</Button>
                </div>
            </form>
        </div>
    </div>
</template>
