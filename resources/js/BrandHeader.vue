<script setup>
defineProps({ title: { type: String, required: true } });
</script>

<template>
    <header class="brand-top">
        <div class="flex items-center justify-between gap-4 px-[clamp(1rem,2vw,1.75rem)]">
            <div class="brand">
                <img src="../images/brand/midmar-mark.svg" alt="">
                <span>
                    <b>المنظمة</b>
                    <small>{{ title }}</small>
                </span>
            </div>
            <slot />
        </div>
    </header>
</template>
