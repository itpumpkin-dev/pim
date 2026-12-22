import { useCallback, useEffect, useRef } from 'react';

export interface StoredDraft<T> {
    data: T;
    savedAt: number;
}

/**
 * File/Blob fields (image/gallery/video attribute values, avatar uploads)
 * can't survive JSON.stringify — they'd silently become `{}`. Strip them to
 * `null` before persisting so the rest of the draft still saves cleanly;
 * the user just re-attaches those specific fields after restoring.
 */
function stripFiles(value: unknown): unknown {
    if (value instanceof File || value instanceof Blob) return null;
    if (Array.isArray(value)) return value.map(stripFiles);
    if (value && typeof value === 'object') {
        return Object.fromEntries(Object.entries(value as Record<string, unknown>).map(([k, v]) => [k, stripFiles(v)]));
    }
    return value;
}

/**
 * Auto-saves `data` to localStorage (debounced) so an in-progress form
 * survives a logout (session timeout, disabled account) or an accidental tab
 * close — or the refresh usePermissionsWatcher suggests when the user's
 * permissions change.
 *
 * Also listens for the 'app:permissions-changed' window event
 * (usePermissionsWatcher dispatches it the moment it gets the real-time
 * notice, as it shows the "refresh the page" strip) and flushes immediately
 * then, instead of waiting for the debounce — so whatever the user last
 * typed is captured before they click Refresh.
 *
 * Gated on `isDirty` throughout (both the debounced write and the
 * emergency flush) so a draft already sitting in storage from a previous
 * session is never silently overwritten by the pristine initial values
 * before the caller has had a chance to offer restoring it — see
 * readDraft()'s call site.
 */
export function useDraftAutosave<T>(key: string, data: T, isDirty: boolean, debounceMs = 1500) {
    const dataRef = useRef(data);
    dataRef.current = data;
    const isDirtyRef = useRef(isDirty);
    isDirtyRef.current = isDirty;
    const timerRef = useRef<number | null>(null);

    const write = useCallback(() => {
        if (!isDirtyRef.current) return;
        try {
            const payload: StoredDraft<unknown> = { data: stripFiles(dataRef.current), savedAt: Date.now() };
            localStorage.setItem(key, JSON.stringify(payload));
        } catch {
            // Quota exceeded / private-mode storage block — draft recovery is
            // best-effort, not something worth surfacing an error over.
        }
    }, [key]);

    useEffect(() => {
        if (!isDirty) return;
        if (timerRef.current) window.clearTimeout(timerRef.current);
        timerRef.current = window.setTimeout(write, debounceMs);
        return () => {
            if (timerRef.current) window.clearTimeout(timerRef.current);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data, isDirty, debounceMs, write]);

    useEffect(() => {
        window.addEventListener('app:permissions-changed', write);
        // the session-timeout dialog is about to sign the user out (session-timeout-dialog.tsx)
        window.addEventListener('app:session-expiring', write);
        return () => {
            window.removeEventListener('app:permissions-changed', write);
            window.removeEventListener('app:session-expiring', write);
        };
    }, [write]);

    const readDraft = useCallback((): StoredDraft<T> | null => {
        try {
            const raw = localStorage.getItem(key);
            return raw ? (JSON.parse(raw) as StoredDraft<T>) : null;
        } catch {
            return null;
        }
    }, [key]);

    const clearDraft = useCallback(() => {
        try {
            localStorage.removeItem(key);
        } catch {
            // ignore
        }
    }, [key]);

    return { readDraft, clearDraft };
}
