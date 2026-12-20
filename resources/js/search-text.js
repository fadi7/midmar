const EASTERN_DIGITS = /[٠-٩۰-۹]/g;

/**
 * Same folding as App\Support\RecordSearch::normalize: Arabic-Indic and Persian digits become 0-9,
 * diacritics and tatweel are dropped, and alef and yeh variants are unified.
 */
export function normalizeSearchText(text) {
    return String(text ?? '')
        .replace(EASTERN_DIGITS, digit => String(digit.charCodeAt(0) & 0x0f))
        .replace(/[ـً-ٰٟ]/g, '')
        .replace(/[أإآٱ]/g, 'ا')
        .replace(/ى/g, 'ي');
}
