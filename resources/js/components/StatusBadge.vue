<script setup>
import { computed } from 'vue';
import { Badge } from '@/components/ui/badge';
import { statuses, statusOf } from '@/archive-labels';

const props = defineProps({ record: { type: Object, required: true } });
const status = computed(() => statusOf(props.record));
const tones = {
    draft: 'bg-slate-100 text-slate-700',
    submitted: 'bg-orange-50 text-orange-800',
    pending_archive: 'bg-amber-50 text-amber-800',
    archived: 'bg-emerald-50 text-emerald-800',
    issued: 'bg-blue-50 text-royal',
    sent: 'bg-navy text-white',
};
</script>

<template>
    <Badge variant="outline" :class="['rounded-full border-transparent px-2.5 font-medium', tones[status]]">{{ statuses[status] }}</Badge>
</template>
