import DOMPurify from 'dompurify';

const ALLOWED_TAGS = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 's', 'h2', 'h3', 'ul', 'ol', 'li', 'blockquote', 'a', 'hr',
    'table', 'thead', 'tbody', 'tr', 'th', 'td', 'colgroup', 'col'];
const ALLOWED_ATTR = ['href', 'target', 'rel', 'style', 'colspan', 'rowspan', 'dir'];

// Links always open safely in a new tab; inline styles may only set text alignment.
DOMPurify.addHook('afterSanitizeAttributes', node => {
    if (node.tagName === 'A') {
        node.setAttribute('target', '_blank');
        node.setAttribute('rel', 'noopener noreferrer');
    }
    if (node.hasAttribute('style')) {
        const align = node.getAttribute('style').match(/text-align:\s*(right|left|center|justify)/i);
        if (align) node.setAttribute('style', 'text-align: ' + align[1].toLowerCase());
        else node.removeAttribute('style');
    }
});

/** True when the stored text was written by the rich editor rather than as plain text. */
export function isHtml(value) {
    return /^\s*<(p|h[23]|ul|ol|blockquote|table|hr)[\s>]/i.test(value ?? '');
}

function escape(text) {
    return text.replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
}

/** Older plain-text entries become paragraphs, so they open in the editor and render the same way. */
export function toEditorHtml(value) {
    if (!value) return '';
    if (isHtml(value)) return value;
    return value.split(/\n{2,}/).map(block => '<p>' + escape(block).replace(/\n/g, '<br>') + '</p>').join('');
}

/** Safe HTML for v-html, whatever the stored value is. */
export function renderRich(value) {
    return DOMPurify.sanitize(toEditorHtml(value), { ALLOWED_TAGS, ALLOWED_ATTR, ALLOWED_URI_REGEXP: /^(?:https?:|mailto:|tel:)/i });
}

/** Plain text of a rich value: for previews, counts and "is it empty" checks. */
export function plainText(value) {
    if (!value) return '';
    if (!isHtml(value)) return value;
    const element = document.createElement('div');
    element.innerHTML = DOMPurify.sanitize(value, { ALLOWED_TAGS, ALLOWED_ATTR: [] });
    element.querySelectorAll('p, li, h2, h3, tr, br').forEach(node => node.after('\n'));
    return element.textContent.replace(/\n{3,}/g, '\n\n').trim();
}
