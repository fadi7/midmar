<script setup>
import { reactive } from 'vue';
import { Button } from '@/components/ui/button';

defineProps({ busy: Boolean });
const emit = defineEmits(['save']);
const signer = reactive({ name: '', title: '' });

function saveSigner() {
    emit('save', JSON.stringify({ name: signer.name.trim(), title: signer.title.trim() }));
}
</script>

<template>
    <form class="grid gap-3 rounded-lg border bg-muted/40 p-3" @submit.prevent="saveSigner">
        <label>اسم الموقع <input v-model="signer.name" required maxlength="180"></label>
        <label>الصفة <input v-model="signer.title" required maxlength="180" placeholder="مثال: الأمين العام"></label>
        <Button type="submit" size="sm" :disabled="busy || !signer.name.trim() || !signer.title.trim()">حفظ الموقع واختياره</Button>
    </form>
</template>
