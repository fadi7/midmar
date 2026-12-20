<script setup>
import { onBeforeUnmount, watch } from 'vue';
import { EditorContent, useEditor } from '@tiptap/vue-3';
import StarterKit from '@tiptap/starter-kit';
import TextAlign from '@tiptap/extension-text-align';
import Placeholder from '@tiptap/extension-placeholder';
import { TableKit } from '@tiptap/extension-table';
import {
    AlignCenter, AlignJustify, AlignLeft, AlignRight, Bold, Heading2, Heading3, Italic, Link2, List, ListOrdered,
    Quote, Redo2, RemoveFormatting, Sheet, Strikethrough, Underline, Undo2,
} from '@lucide/vue';
import { toEditorHtml } from '@/rich-text';

/**
 * Rich text editor. `full` is for letter bodies (headings, alignment, tables); `basic` is for notes and replies.
 * The model is HTML; an empty document gives ''.
 */
const props = defineProps({
    variant: { type: String, default: 'full' },
    tables: Boolean,
    direction: String,
    placeholder: { type: String, default: '' },
    disabled: Boolean,
    minHeight: { type: String, default: '' },
    label: { type: String, default: '' },
});
const model = defineModel({ type: String, default: '' });
const full = props.variant === 'full';
const withTables = full || props.tables;

const editor = useEditor({
    content: toEditorHtml(model.value),
    editable: !props.disabled,
    textDirection: props.direction,
    extensions: [
        StarterKit.configure({
            heading: full ? { levels: [2, 3] } : false,
            blockquote: full ? {} : false,
            codeBlock: false,
            code: false,
            horizontalRule: full ? {} : false,
            link: { openOnClick: false, autolink: true, defaultProtocol: 'https', HTMLAttributes: { rel: 'noopener noreferrer', target: '_blank' } },
        }),
        Placeholder.configure({ placeholder: props.placeholder }),
        ...(full ? [TextAlign.configure({ types: ['heading', 'paragraph'], defaultAlignment: 'right' })] : []),
        ...(withTables ? [TableKit.configure({ table: { resizable: false } })] : []),
    ],
    editorProps: {
        attributes: { class: 'rich-text rich-editor__content', dir: props.direction ?? 'auto', ...(props.label ? { 'aria-label': props.label } : {}) },
        // Pasting from Word brings styles and classes; keep only the structure.
        transformPastedHTML: html => html.replace(/\s(style|class|lang|face|color|size)="[^"]*"/gi, '').replace(/<\/?(font|span|o:p)[^>]*>/gi, ''),
    },
    onUpdate: ({ editor }) => {
        model.value = editor.isEmpty ? '' : editor.getHTML();
    },
});

watch(model, value => {
    const instance = editor.value;
    if (!instance) return;
    const current = instance.isEmpty ? '' : instance.getHTML();
    if (value !== current) instance.commands.setContent(toEditorHtml(value), { emitUpdate: false });
});
watch(() => props.disabled, value => editor.value?.setEditable(!value));
onBeforeUnmount(() => editor.value?.destroy());

function setLink() {
    const previous = editor.value.getAttributes('link').href ?? '';
    const url = window.prompt('رابط الصفحة', previous);
    if (url === null) return;
    const chain = editor.value.chain().focus().extendMarkRange('link');
    if (url.trim() === '') chain.unsetLink().run();
    else chain.setLink({ href: url.trim() }).run();
}

const groups = full ? [
    [
        { icon: Heading2, label: 'عنوان رئيسي', run: e => e.chain().focus().toggleHeading({ level: 2 }).run(), active: e => e.isActive('heading', { level: 2 }) },
        { icon: Heading3, label: 'عنوان فرعي', run: e => e.chain().focus().toggleHeading({ level: 3 }).run(), active: e => e.isActive('heading', { level: 3 }) },
    ],
    [
        { icon: Bold, label: 'عريض', run: e => e.chain().focus().toggleBold().run(), active: e => e.isActive('bold') },
        { icon: Italic, label: 'مائل', run: e => e.chain().focus().toggleItalic().run(), active: e => e.isActive('italic') },
        { icon: Underline, label: 'تسطير', run: e => e.chain().focus().toggleUnderline().run(), active: e => e.isActive('underline') },
        { icon: Strikethrough, label: 'يتوسطه خط', run: e => e.chain().focus().toggleStrike().run(), active: e => e.isActive('strike') },
    ],
    [
        { icon: AlignRight, label: 'محاذاة لليمين', run: e => e.chain().focus().setTextAlign('right').run(), active: e => e.isActive({ textAlign: 'right' }) },
        { icon: AlignCenter, label: 'توسيط', run: e => e.chain().focus().setTextAlign('center').run(), active: e => e.isActive({ textAlign: 'center' }) },
        { icon: AlignLeft, label: 'محاذاة لليسار', run: e => e.chain().focus().setTextAlign('left').run(), active: e => e.isActive({ textAlign: 'left' }) },
        { icon: AlignJustify, label: 'ضبط', run: e => e.chain().focus().setTextAlign('justify').run(), active: e => e.isActive({ textAlign: 'justify' }) },
    ],
    [
        { icon: List, label: 'قائمة نقطية', run: e => e.chain().focus().toggleBulletList().run(), active: e => e.isActive('bulletList') },
        { icon: ListOrdered, label: 'قائمة مرقمة', run: e => e.chain().focus().toggleOrderedList().run(), active: e => e.isActive('orderedList') },
        { icon: Quote, label: 'اقتباس', run: e => e.chain().focus().toggleBlockquote().run(), active: e => e.isActive('blockquote') },
        { icon: Link2, label: 'رابط', run: setLink, active: e => e.isActive('link') },
    ],
    [
        { icon: RemoveFormatting, label: 'مسح التنسيق', run: e => e.chain().focus().unsetAllMarks().clearNodes().run() },
        { icon: Undo2, label: 'تراجع', run: e => e.chain().focus().undo().run(), disabled: e => !e.can().undo() },
        { icon: Redo2, label: 'إعادة', run: e => e.chain().focus().redo().run(), disabled: e => !e.can().redo() },
    ],
] : [
    [
        { icon: Bold, label: 'عريض', run: e => e.chain().focus().toggleBold().run(), active: e => e.isActive('bold') },
        { icon: Italic, label: 'مائل', run: e => e.chain().focus().toggleItalic().run(), active: e => e.isActive('italic') },
        { icon: Underline, label: 'تسطير', run: e => e.chain().focus().toggleUnderline().run(), active: e => e.isActive('underline') },
    ],
    [
        { icon: List, label: 'قائمة نقطية', run: e => e.chain().focus().toggleBulletList().run(), active: e => e.isActive('bulletList') },
        { icon: ListOrdered, label: 'قائمة مرقمة', run: e => e.chain().focus().toggleOrderedList().run(), active: e => e.isActive('orderedList') },
        { icon: Link2, label: 'رابط', run: setLink, active: e => e.isActive('link') },
    ],
];

if (withTables) {
    groups.push([{ icon: Sheet, label: 'إدراج جدول', run: e => e.chain().focus().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run(), active: e => e.isActive('table') }]);
}
if (props.direction) {
    groups.push([
        { icon: AlignRight, label: 'اتجاه الكتابة من اليمين لليسار', run: e => e.chain().focus().setTextDirection('rtl').run(), active: e => e.isActive({ dir: 'rtl' }) },
        { icon: AlignLeft, label: 'اتجاه الكتابة من اليسار لليمين', run: e => e.chain().focus().setTextDirection('ltr').run(), active: e => e.isActive({ dir: 'ltr' }) },
    ]);
}

const tableActions = [
    { label: 'صف تحت', run: e => e.chain().focus().addRowAfter().run() },
    { label: 'عمود بعد', run: e => e.chain().focus().addColumnAfter().run() },
    { label: 'حذف الصف', run: e => e.chain().focus().deleteRow().run() },
    { label: 'حذف العمود', run: e => e.chain().focus().deleteColumn().run() },
    { label: 'حذف الجدول', run: e => e.chain().focus().deleteTable().run() },
];
</script>

<template>
    <div :class="['rich-editor rounded-lg border bg-white transition focus-within:border-royal focus-within:ring-3 focus-within:ring-royal/15', disabled && 'opacity-60']">
        <div v-if="editor" class="flex flex-wrap items-center gap-0.5 border-b bg-muted/40 p-1" role="toolbar" :aria-label="'أدوات التنسيق' + (label ? ': ' + label : '')">
            <template v-for="(group, index) in groups" :key="index">
                <span v-if="index" class="mx-1 h-5 w-px bg-border" aria-hidden="true"></span>
                <button v-for="tool in group" :key="tool.label" type="button" :title="tool.label" :aria-label="tool.label"
                    :aria-pressed="tool.active ? tool.active(editor) : undefined"
                    :disabled="disabled || tool.disabled?.(editor)"
                    :class="['grid size-8 place-items-center rounded-md transition disabled:opacity-40',
                        tool.active?.(editor) ? 'bg-royal text-white' : 'text-foreground/80 hover:bg-white hover:text-royal']"
                    @mousedown.prevent @click="tool.run(editor)">
                    <component :is="tool.icon" class="size-4" />
                </button>
            </template>
        </div>
        <div v-if="editor && withTables && editor.isActive('table')" class="flex flex-wrap gap-1 border-b bg-blue-50/60 px-2 py-1">
            <button v-for="item in tableActions" :key="item.label" type="button" class="rounded px-2 py-0.5 text-xs hover:bg-white"
                :disabled="disabled" @mousedown.prevent @click="item.run(editor)">{{ item.label }}</button>
        </div>
        <EditorContent :editor="editor" :style="{ '--rich-min-height': minHeight || (full ? '14rem' : '5rem') }" />
    </div>
</template>
