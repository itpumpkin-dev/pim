import echo from '@/echo';
import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';

/**
 * Listens on the current user's private channel for a "permissions changed"
 * push (role edited, added/removed from a role or group, etc.). On receipt
 * it flags `noticeVisible` so the caller can suggest a refresh: the user stays
 * signed in, and the server already applies the new permissions, but the page
 * on screen was built with the old ones (menus, buttons). Going to another
 * page brings the new ones too (the permission list is keyed by version), so
 * the notice goes away by itself on the next visit.
 *
 * Also dispatches a plain `window` CustomEvent ('app:permissions-changed')
 * on the same receipt, ahead of the reload — a page with unsaved work (see
 * useDraftAutosave) listens for this to flush a draft to localStorage
 * immediately, rather than waiting on its own debounce and risking losing
 * whatever was typed since the last save. A DOM event rather than a second
 * usePermissionsWatcher() call in each page: this hook's cleanup calls
 * echo.leave(channelName), which tears down the channel subscription
 * entirely — a second subscriber on the same user.{id} channel from some
 * other still-mounted component (this one is rendered once, globally, by
 * PermissionsChangedToast) would silently kill that component's listener
 * too the moment the second subscriber unmounts.
 */
export function usePermissionsWatcher() {
    const { auth } = usePage<SharedData>().props;
    const userId = auth?.user?.id;
    const [noticeVisible, setNoticeVisible] = useState(false);

    useEffect(() => {
        if (!userId) {
            return;
        }

        const channelName = `user.${userId}`;
        const channel = echo.private(channelName);

        channel.listen('.permissions.changed', () => {
            setNoticeVisible(true);
            window.dispatchEvent(new CustomEvent('app:permissions-changed'));
        });
        // a full visit (another page, or Inertia's refresh of this one) already carries the new
        // permissions; a partial reload (`only: [...]`, e.g. a page polling job progress) and a
        // prefetch don't, so they leave the notice up
        const offNavigate = router.on('finish', (event) => {
            const visit = event.detail.visit;
            if (visit.completed && visit.only.length === 0 && !visit.prefetch) setNoticeVisible(false);
        });

        return () => {
            offNavigate();
            echo.leave(channelName);
        };
    }, [userId]);

    return [noticeVisible, () => setNoticeVisible(false)] as const;
}
