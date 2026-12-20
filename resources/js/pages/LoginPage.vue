<script setup>
import { ref } from 'vue';
import { ShieldCheck } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

defineProps({
    busy: Boolean,
    error: { type: String, default: '' },
    siteUrl: { type: String, default: '' },
    /** True after the password step when the account needs a Google Authenticator code. */
    twoFactor: Boolean,
});
const emit = defineEmits(['login', 'two-factor', 'cancel-two-factor']);
const email = ref('');
const password = ref('');
const remember = ref(false);
const code = ref('');
</script>

<template>
    <div class="login">
        <section class="login__brand" aria-hidden="true">
            <img class="login__watermark" src="../../images/brand/midmar-mark.svg" alt="">
            <img class="login__emblem" src="../../images/brand/midmar-mark.svg" alt="">
            <p class="login__eyebrow">المنظمة</p>
            <p class="login__headline">مضمار</p>
            <span class="login__line"></span>
            <p class="login__lede">منصة موحدة لإدارة أعمال الاتحاد: المراسلات الواردة والصادرة، والتعاميم الموثقة برمز تحقق، ومتابعة المهل والردود.</p>
        </section>

        <main class="login__main">
            <form v-if="twoFactor" class="login__form" @submit.prevent="emit('two-factor', code)">
                <img class="login__mobile-emblem" src="../../images/brand/midmar-mark.svg" alt="">
                <div>
                    <h1 class="flex items-center gap-2 text-2xl font-bold"><ShieldCheck class="size-6 text-royal" /> التحقق بخطوتين</h1>
                    <p class="mt-1 text-muted-foreground">أدخل الرمز المكون من 6 أرقام من تطبيق Google Authenticator.</p>
                </div>
                <p v-if="error" role="alert" class="alert">{{ error }}</p>
                <div class="grid gap-2">
                    <Label for="login-code">رمز التحقق</Label>
                    <Input id="login-code" v-model="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required autofocus dir="ltr"
                        class="h-12 text-center text-xl tracking-[0.4em]" />
                </div>
                <Button type="submit" size="lg" class="h-11 w-full text-base" :disabled="busy">{{ busy ? 'جارٍ التحقق…' : 'تحقق ودخول' }}</Button>
                <button type="button" class="login__site" @click="code = ''; emit('cancel-two-factor')">رجوع إلى تسجيل الدخول</button>
            </form>

            <form v-else class="login__form" @submit.prevent="emit('login', { email, password, remember })">
                <img class="login__mobile-emblem" src="../../images/brand/midmar-mark.svg" alt="">
                <div>
                    <h1 class="text-2xl font-bold">تسجيل الدخول</h1>
                    <p class="mt-1 text-muted-foreground">سجل الدخول ببيانات حسابك في مضمار.</p>
                </div>
                <p v-if="error" role="alert" class="alert">{{ error }}</p>
                <div class="grid gap-2">
                    <Label for="login-email">البريد الإلكتروني</Label>
                    <Input id="login-email" v-model="email" type="email" autocomplete="username" required dir="ltr" class="h-11 text-left" />
                </div>
                <div class="grid gap-2">
                    <Label for="login-password">كلمة المرور</Label>
                    <Input id="login-password" v-model="password" type="password" autocomplete="current-password" required dir="ltr" class="h-11 text-left" />
                </div>
                <label class="flex cursor-pointer items-center gap-2 text-sm">
                    <input v-model="remember" type="checkbox" class="size-4 accent-royal"> تذكرني على هذا الجهاز
                </label>
                <Button type="submit" size="lg" class="h-11 w-full text-base" :disabled="busy">{{ busy ? 'جارٍ الدخول…' : 'دخول' }}</Button>
                <a v-if="siteUrl" :href="siteUrl" class="login__site" rel="noopener">الموقع الرسمي للمنظمة</a>
            </form>
        </main>
    </div>
</template>
