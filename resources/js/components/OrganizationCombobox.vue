<script setup>
import { computed, useId, watchPostEffect } from 'vue';
import { Check, ChevronDown, X } from '@lucide/vue';
import { ComboboxAnchor, ComboboxContent, ComboboxEmpty, ComboboxInput, ComboboxItem,
    ComboboxPortal, ComboboxRoot, ComboboxTrigger, ComboboxViewport } from 'reka-ui';

const props = defineProps({
    label: { type: String, required: true },
    organizations: { type: Array, required: true },
    placeholder: { type: String, default: 'اكتب اسم الجهة للبحث' },
    required: Boolean,
    disabled: Boolean,
});
const model = defineModel({ type: [Number, String], default: '' });
const id = useId();
const selected = computed(() => props.organizations.find(organization => organization.id === Number(model.value)));

function checkSelection() {
    const message = props.required && !selected.value ? 'اختر جهة من القائمة.' : '';
    document.getElementById(id)?.setCustomValidity(message);
}

watchPostEffect(checkSelection);
</script>

<template>
    <div class="min-w-0">
        <label :for="id">{{ label }}</label>
        <ComboboxRoot dir="rtl" :disabled="disabled" :model-value="selected?.id"
            open-on-focus open-on-click @update:model-value="model = $event ?? ''">
            <ComboboxAnchor class="relative mt-1">
                <ComboboxInput :id="id" :placeholder="placeholder" :required="required"
                    :display-value="value => organizations.find(item => item.id === value)?.name ?? ''"
                    class="!mt-0 !h-10 !pe-16" @input="checkSelection" />
                <div class="absolute inset-y-0 end-1 flex items-center">
                    <button v-if="selected && !required" type="button" aria-label="إزالة اختيار الجهة"
                        class="grid size-7 place-items-center rounded text-muted-foreground hover:bg-muted"
                        :disabled="disabled" @click="model = ''"><X class="size-4" /></button>
                    <ComboboxTrigger type="button" aria-label="إظهار الجهات"
                        class="grid size-7 place-items-center rounded text-muted-foreground hover:bg-muted">
                        <ChevronDown class="size-4" />
                    </ComboboxTrigger>
                </div>
            </ComboboxAnchor>

            <ComboboxPortal>
                <ComboboxContent position="popper" align="start" :side-offset="4"
                    class="z-50 w-[var(--reka-combobox-trigger-width)] min-w-44 rounded-md border bg-popover text-popover-foreground shadow-lg">
                    <ComboboxViewport class="max-h-60 overflow-y-auto p-1">
                        <ComboboxEmpty class="px-2 py-3 text-sm text-muted-foreground">ما في جهات مطابقة.</ComboboxEmpty>
                        <ComboboxItem v-for="organization in organizations" :key="organization.id"
                            :value="organization.id" :text-value="organization.name"
                            class="flex cursor-default items-center gap-2 rounded px-2 py-2 text-sm outline-none data-[highlighted]:bg-accent data-[highlighted]:text-accent-foreground">
                            <img v-if="organization.logo_url" :src="organization.logo_url" alt="" class="size-5 shrink-0 object-contain">
                            <span class="min-w-0 flex-1">{{ organization.name }}</span>
                            <Check v-if="selected?.id === organization.id" class="size-4 shrink-0 text-royal" />
                        </ComboboxItem>
                    </ComboboxViewport>
                </ComboboxContent>
            </ComboboxPortal>
        </ComboboxRoot>
    </div>
</template>
