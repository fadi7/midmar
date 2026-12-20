export function appendRecordFilters(params, filters) {
    for (const [key, value] of Object.entries(filters)) {
        if (Array.isArray(value)) value.forEach(item => params.append(key + '[]', item));
        else if (value !== '' && value != null) params.set(key, value);
    }
    return params;
}

export function preferenceKey(user, key) {
    return 'midmar:' + user + ':' + key;
}

export function readPreference(key) {
    try {
        const value = JSON.parse(localStorage.getItem(key) ?? '[]');
        return Array.isArray(value) ? value : [];
    } catch {
        return [];
    }
}
