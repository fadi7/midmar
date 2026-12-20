<script setup>
import { computed, ref, useId } from 'vue';
import { Plus } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import OrganizationCombobox from '@/components/OrganizationCombobox.vue';

const props = defineProps({
    label: { type: String, required: true },
    organizations: { type: Array, required: true },
    tags: { type: Array, required: true },
    createOrganization: { type: Function, required: true },
    required: Boolean,
    busy: Boolean,
});
const model = defineModel();
const id = useId();
const selectedLogo = computed(() => props.organizations.find(organization => organization.id === Number(model.value))?.logo_url);
const dialog = ref(null);
const name = ref('');
const selectedTags = ref([]);
const error = ref('');
const saving = ref(false);

function open() {
    name.value = '';
    selectedTags.value = [];
    error.value = '';
    dialog.value.showModal();
}

async function save() {
    const trimmed = name.value.trim();
    if (!trimmed || saving.value) return;
    saving.value = true;
    error.value = '';
    try {
        const created = await props.createOrganization(trimmed, selectedTags.value);
        if (!created) return;
        model.value = created.id;
        dialog.value.close();
    } catch (failure) {
        error.value = failure.message;
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <div>
        <div class="flex items-end gap-2">
            <img v-if="selectedLogo" :src="selectedLogo" alt="" class="size-10 shrink-0 rounded-md border bg-white object-contain p-0.5">
            <OrganizationCombobox v-model="model" class="flex-1" :label="label" :organizations="organizations" :required="required" :disabled="busy" />
            <Button type="button" variant="outline" class="h-10 shrink-0" :disabled="busy" @click="open"><Plus class="size-4" /> جهة جديدة</Button>
        </div>
    </div>

    <Teleport to="body">
        <dialog ref="dialog" :aria-labelledby="id + '-title'"
            class="panel m-auto w-[min(90vw,28rem)] p-6 text-foreground shadow-2xl backdrop:bg-navy/50 backdrop:backdrop-blur-sm"
            @cancel="saving && $event.preventDefault()">
            <form class="space-y-4" @submit.prevent="save">
                <h3 :id="id + '-title'" class="text-lg font-bold">إضافة جهة جديدة</h3>
                <p v-if="error" role="alert" class="text-red-700">{{ error }}</p>
                <label>اسم الجهة <input v-model="name" required maxlength="255" autofocus></label>
                <fieldset v-if="tags.length">
                    <legend class="mb-1">الوسوم</legend>
                    <div class="max-h-40 space-y-1 overflow-y-auto pe-2">
                        <label v-for="tag in tags" :key="tag.id" class="flex items-center gap-2">
                            <input v-model="selectedTags" :value="tag.id" type="checkbox" class="!m-0 !w-auto" :disabled="saving">
                            {{ tag.name }}
                        </label>
                    </div>
                </fieldset>
                <p v-else class="text-sm text-[var(--acf-text-muted)]">يمكنك إنشاء الوسوم من صفحة الجهات والوسوم.</p>
                <div class="flex gap-2">
                    <Button type="submit" :disabled="saving || !name.trim()">إضافة واختيار</Button>
                    <Button type="button" variant="outline" :disabled="saving" @click="dialog.close()">إلغاء</Button>
                </div>
            </form>
        </dialog>
    </Teleport>
</template>
