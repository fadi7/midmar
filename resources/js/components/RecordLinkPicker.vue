<script setup>
import { ref } from 'vue';
import { Link2, LoaderCircle, Search } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { request } from '@/api';
import { labels } from '@/archive-labels';

/** Searches records of the given types and lets the user pick one to link. */
const props = defineProps({
    types: { type: Array, required: true },
    /** Only issued records (outgoing letters and circulars must be issued to receive replies). */
    issued: Boolean,
    exclude: { type: Array, default: () => [] },
    placeholder: { type: String, default: 'ابحث بالرقم أو الموضوع' },
    actionLabel: { type: String, default: 'ربط' },
    busy: Boolean,
});
const emit = defineEmits(['pick']);
const query = ref('');
const results = ref(null);
const searching = ref(false);
const error = ref('');

async function search() {
    searching.value = true;
    error.value = '';
    try {
        const pages = await Promise.all(props.types.map(type => request('records?' + new URLSearchParams({
            q: query.value.trim(), type, ...(props.issued ? { issued: 1 } : {}),
        }))));
        results.value = pages.flatMap(page => page?.data ?? []).filter(item => !props.exclude.includes(item.id));
    } catch (failure) {
        error.value = failure.message;
    } finally {
        searching.value = false;
    }
}
</script>

<template>
    <div class="space-y-2">
        <div class="flex gap-2">
            <div class="relative flex-1">
                <Search class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-muted-foreground" />
                <input v-model="query" type="search" :placeholder="placeholder" class="!mt-0 !h-9 pr-9" @keydown.enter.prevent="search">
            </div>
            <Button type="button" variant="secondary" size="sm" class="h-9" :disabled="searching" @click="search">
                <LoaderCircle v-if="searching" class="size-4 animate-spin" /> بحث</Button>
        </div>
        <p v-if="error" class="text-sm text-red-700">{{ error }}</p>
        <p v-else-if="results && !results.length" class="text-sm text-muted-foreground">لا توجد نتائج{{ issued ? ' معتمدة' : '' }}.</p>
        <ul v-else-if="results" class="max-h-64 divide-y overflow-y-auto rounded-lg border">
            <li v-for="item in results" :key="item.id" class="flex items-center gap-3 px-3 py-2">
                <span class="w-20 shrink-0 text-xs text-muted-foreground">{{ labels[item.record_type] }} <b class="tabular-nums text-foreground">{{ item.registration_number ?? '—' }}</b></span>
                <span class="min-w-0 flex-1">
                    <span class="block truncate text-sm font-medium">{{ item.subject }}</span>
                    <span class="block truncate text-xs text-muted-foreground">{{ [item.organization, item.received_on ?? item.document_date].filter(Boolean).join(' · ') }}</span>
                </span>
                <Button type="button" size="sm" variant="outline" class="h-7 shrink-0" :disabled="busy" @click="emit('pick', item); results = results.filter(row => row.id !== item.id)">
                    <Link2 class="size-3.5" /> {{ actionLabel }}</Button>
            </li>
        </ul>
    </div>
</template>
