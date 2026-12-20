/** Calls the archive JSON API. Reloads the page when the session expired; throws an Error with an Arabic message otherwise. */
export async function request(path, options = {}) {
    const response = await fetch('/api/' + path, {
        ...options,
        headers: {
            Accept: 'application/json',
            ...(options.body instanceof FormData ? {} : { 'Content-Type': 'application/json' }),
            'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content,
        },
    });
    if (!response.ok) {
        if (response.status === 401 || response.status === 419) {
            window.location.reload();
            return;
        }
        const result = await response.json().catch(() => ({}));
        throw new Error([409, 422].includes(response.status) && result.message ? result.message : 'تعذر إكمال الطلب. حاول مجددًا.');
    }
    return response.status === 204 ? null : response.json();
}

/** Sends JSON, or multipart form data when the payload carries a file in `pdf`. */
export function recordPayload(data) {
    if (!data.pdf) return JSON.stringify(data);
    const form = new FormData();
    for (const [key, value] of Object.entries(data)) {
        if (Array.isArray(value)) value.forEach(item => form.append(key + '[]', item));
        else if (value != null) form.append(key, value);
    }
    return form;
}

/** Uploads form data with progress callbacks (0–1). Same error handling as request(). */
export function upload(path, body, onProgress = () => {}) {
    return new Promise((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open('POST', '/api/' + path);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-CSRF-TOKEN', document.querySelector('meta[name=csrf-token]').content);
        xhr.upload.onprogress = event => event.lengthComputable && onProgress(event.loaded / event.total);
        xhr.onerror = () => reject(new Error('انقطع الاتصال أثناء الرفع.'));
        xhr.onload = () => {
            if (xhr.status === 401 || xhr.status === 419) return window.location.reload();
            let result = {};
            try { result = JSON.parse(xhr.responseText || '{}'); } catch { /* not JSON */ }
            if (xhr.status >= 200 && xhr.status < 300) return resolve(result);
            const message = result.errors ? Object.values(result.errors).flat()[0] : result.message;
            reject(new Error([409, 413, 422].includes(xhr.status) && message ? message
                : xhr.status === 413 ? 'الملف أكبر من الحد المسموح.' : 'تعذر رفع الملف.'));
        };
        xhr.send(body);
    });
}

/** Human-readable file size in Arabic units. */
export function fileSize(bytes) {
    if (!bytes) return '';
    if (bytes >= 1048576) return (bytes / 1048576).toFixed(1) + ' م.ب';
    return Math.max(1, Math.round(bytes / 1024)) + ' ك.ب';
}
