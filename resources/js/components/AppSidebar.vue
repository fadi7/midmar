<script setup>
import { computed } from 'vue';
import { Award, BarChart3, Bell, Building2, CalendarClock, House, Inbox, KeyRound, Megaphone, Newspaper, FileText, Gavel, PenLine, Send, Settings, Users } from '@lucide/vue';
import {
    Sidebar, SidebarContent, SidebarGroup, SidebarGroupContent, SidebarGroupLabel,
    SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem, SidebarRail, SidebarSeparator, useSidebar,
} from '@/components/ui/sidebar';

const props = defineProps({
    current: { type: String, required: true },
    /** The signed-in user from /api/me (null while loading). */
    me: { type: Object, default: null },
    /** Open deadlines that are overdue or due soon, shown as a badge on "التنبيهات". */
    alertCount: { type: Number, default: 0 },
});
const emit = defineEmits(['navigate']);
const { isMobile, setOpenMobile } = useSidebar();
const abilities = computed(() => props.me?.abilities ?? {});
const alertCount = computed(() => props.alertCount);

const groups = computed(() => [
    { items: [{ key: 'home', path: '/', label: 'الرئيسية', icon: House }] },
    {
        title: 'المراسلات',
        items: [
            { key: 'incoming', path: '/records/incoming', label: 'الوارد', icon: Inbox },
            { key: 'outgoing', path: '/records/outgoing', label: 'الصادر', icon: Send },
            { key: 'circular', path: '/records/circular', label: 'التعاميم', icon: Megaphone },
            { key: 'decisions', path: '/decisions', label: 'قرارات المكتب التنفيذي', icon: Gavel },
        ],
    },
    {
        title: 'المتابعة',
        items: [
            { key: 'alerts', path: '/alerts', label: 'التنبيهات', icon: Bell, badge: alertCount.value },
            { key: 'deadlines', path: '/deadlines', label: 'المواعيد', icon: CalendarClock },
            { key: 'stats', path: '/stats', label: 'الإحصائيات', icon: BarChart3 },
        ],
    },
    {
        title: 'الدليل',
        items: [
            { key: 'organizations', path: '/organizations', label: 'الجهات والوسوم', icon: Building2 },
            { key: 'signers', path: '/signers', label: 'الموقعين', icon: PenLine },
        ],
    },
    {
        title: 'الفعاليات',
        items: [
            { key: 'certificates', path: '/certificates', label: 'البطولات والفعاليات', icon: Award },
        ],
    },
    {
        title: 'الإدارة',
        items: [
            abilities.value.manage_users && { key: 'system-settings', path: '/system-settings', label: 'إعدادات النظام', icon: Settings },
            abilities.value.manage_users && { key: 'users', path: '/users', label: 'المستخدمون', icon: Users },
            abilities.value.manage_tokens && { key: 'tokens', path: '/tokens', label: 'رموز الوصول (API)', icon: KeyRound },
        ].filter(Boolean),
    },
].filter(group => group.items.length));

function go(path) {
    if (isMobile.value) setOpenMobile(false);
    emit('navigate', path);
}
</script>

<template>
    <Sidebar side="right" collapsible="icon">
        <SidebarHeader>
            <div class="side-brand group-data-[collapsible=icon]:justify-center">
                <img src="../../images/brand/midmar-mark.svg" alt="" class="group-data-[collapsible=icon]:size-8!">
                <span class="group-data-[collapsible=icon]:hidden">
                    <b>مضمار</b>
                    <small>نظام إدارة متكامل للاتحادات والمنظمات الرياضية</small>
                </span>
            </div>
        </SidebarHeader>
        <SidebarSeparator class="mx-0" />

        <SidebarContent>
            <SidebarGroup v-for="(group, index) in groups" :key="index">
                <SidebarGroupLabel v-if="group.title" class="text-sky/80">{{ group.title }}</SidebarGroupLabel>
                <SidebarGroupContent>
                    <SidebarMenu>
                        <SidebarMenuItem v-for="item in group.items" :key="item.key">
                            <SidebarMenuButton as-child :is-active="current === item.key" :tooltip="item.label" class="h-10 text-start text-[0.92rem]">
                                <a :href="item.path" :aria-current="current === item.key ? 'page' : undefined" @click.left.exact.prevent="go(item.path)">
                                    <component :is="item.icon" />
                                    <span>{{ item.label }}</span>
                                    <span v-if="item.badge" class="ms-auto rounded-full bg-red-500 px-1.5 text-[0.7rem] font-bold leading-5 text-white group-data-[collapsible=icon]:hidden">{{ item.badge > 99 ? '99+' : item.badge }}</span>
                                </a>
                            </SidebarMenuButton>
                        </SidebarMenuItem>
                    </SidebarMenu>
                </SidebarGroupContent>
            </SidebarGroup>
        </SidebarContent>

        <SidebarRail />
    </Sidebar>
</template>
