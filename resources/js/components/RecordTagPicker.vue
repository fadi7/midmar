<script setup>
import { computed, nextTick, onUnmounted, ref, watch } from 'vue';
import { Plus, Tag, X } from '@lucide/vue';
import { request } from '@/api';

/**
 * Picks record tags (e.g. "بطولة سوريا 2026"): chips for the chosen ones, a search box,
 * and "إنشاء وسم" when the typed name does not exist yet.
 */
const props = defineProps({
    modelValue: { type: Array, default: () => [] },
    /** All record tags [{id, name}]. */
    tags: { type: Array, default: () => [] },
    disabled: Boolean,
    placeholder: { type: String, default: 'أضف وسمًا، مثلًا: بطولة سوريا' },
});
const emit = defineEmits(['update:modelValue', 'created']);

const query = ref('');
const open = ref(false);
const active = ref(0);
const creating = ref(false);
const error = ref('');
const input = ref(null);
const box = ref(null);

// The list is drawn on <body> (cards clip what overflows them) and placed under the field.
const position = ref({});
function place() {
    const rect = box.value?.getBoundingClientRect();
    if (rect) position.value = { top: rect.bottom + 4 + 'px', left: rect.left + 'px', width: rect.width + 'px' };
}
watch(open, value => {
    if (value) {
        place();
        window.addEventListener('scroll', place, true);
        window.addEventListener('resize', place);
    } else {
        window.removeEventListener('scroll', place, true);
        window.removeEventListener('resize', place);
    }
});
onUnmounted(() => {
    window.removeEventListener('scroll', place, true);
    window.removeEventListener('resize', place);
});

const byId = computed(() => new Map(props.tags.map(tag => [tag.id, tag])));
const chosen = computed(() => props.modelValue.map(id => byId.value.get(id)).filter(Boolean));
const normalized = value => value.trim().replace(/\s+/g, ' ').toLowerCase();
const matches = computed(() => {
    const text = normalized(query.value);
    return props.tags.filter(tag => !props.modelValue.includes(tag.id) && (!text || normalized(tag.name).includes(text))).slice(0, 8);
});
const canCreate = computed(() => query.value.trim() !== '' && !props.tags.some(tag => normalized(tag.name) === normalized(query.value)));
const options = computed(() => [...matches.value.map(tag => ({ tag })), ...(canCreate.value ? [{ create: query.value.trim() }] : [])]);

function add(id) {
    emit('update:modelValue', [...props.modelValue, id]);
    query.value = '';
    active.value = 0;
    nextTick(() => input.value?.focus());
}

const remove = id => emit('update:modelValue', props.modelValue.filter(item => item !== id));

async function create(name) {
    creating.value = true;
    error.value = '';
    try {
        const tag = await request('record-tags', { method: 'POST', body: JSON.stringify({ name }) });
        emit('created', tag);
        add(tag.id);
    } catch (failure) {
        error.value = failure.message;
    } finally {
        creating.value = false;
    }
}

function choose(option) {
    if (!option) return;
    option.tag ? add(option.tag.id) : create(option.create);
}

function onKey(event) {
    if (event.key === 'ArrowDown') {
        event.preventDefault();
        open.value = true;
        active.value = Math.min(active.value + 1, options.value.length - 1);
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        active.value = Math.max(active.value - 1, 0);
    } else if (event.key === 'Enter') {
        event.preventDefault();
        choose(options.value[active.value]);
    } else if (event.key === 'Backspace' && query.value === '' && props.modelValue.length) {
        remove(props.modelValue.at(-1));
    } else if (event.key === 'Escape') {
        open.value = false;
    }
}
</script>

<template>
    <div class="relative">
        <div ref="box" class="flex min-h-10 flex-wrap items-center gap-1.5 rounded-lg border bg-white px-2 py-1.5 focus-within:ring-2 focus-within:ring-royal/30"
            :class="disabled && 'opacity-60'" @click="input?.focus()">
            <Tag class="size-4 shrink-0 text-muted-foreground" />
            <span v-for="tag in chosen" :key="tag.id" class="inline-flex items-center gap-1 rounded-full bg-blue-50 py-0.5 ps-2.5 pe-1 text-sm text-royal">
                {{ tag.name }}
                <button type="button" class="grid size-4 place-items-center rounded-full hover:bg-blue-100" :disabled="disabled"
                    :aria-label="'إزالة ' + tag.name" @click.stop="remove(tag.id)"><X class="size-3" /></button>
            </span>
            <input ref="input" v-model="query" type="text" data-slot="tag-input" class="min-w-32 flex-1 border-0 bg-transparent p-0 py-0.5 text-sm shadow-none outline-none"
                :placeholder="chosen.length ? '' : placeholder" :disabled="disabled || creating" maxlength="150"
                role="combobox" :aria-expanded="open && options.length > 0" aria-autocomplete="list"
                @focus="open = true" @blur="open = false" @input="open = true; active = 0; nextTick(place)" @keydown="onKey">
        </div>
        <Teleport to="body">
        <ul v-if="open && options.length" role="listbox" :style="position" class="fixed z-[60] max-h-64 overflow-y-auto rounded-lg border bg-white p-1 shadow-lg">
            <li v-for="(option, index) in options" :key="option.tag?.id ?? 'new'" role="option" :aria-selected="index === active"
                class="flex cursor-pointer items-center gap-2 rounded-md px-2.5 py-2 text-sm"
                :class="index === active ? 'bg-muted' : ''" @mousedown.prevent="choose(option)" @mouseenter="active = index">
                <template v-if="option.tag"><Tag class="size-3.5 text-muted-foreground" />{{ option.tag.name }}</template>
                <template v-else><Plus class="size-3.5 text-royal" /> إنشاء وسم «<b>{{ option.create }}</b>»</template>
            </li>
        </ul>
        </Teleport>
        <p v-if="error" role="alert" class="mt-1 text-sm text-red-700">{{ error }}</p>
    </div>
</template>
