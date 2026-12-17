import { FioriBusyIndicator } from '@/lib/fiori-style';
import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import styles from './shell-loading.module.css';

// How long a navigation must stay in flight before the veil appears. Most
// navigations (prefetched on hover, cached grids) resolve well under this; a
// veil that shows up only to vanish a moment later reads as a flicker.
const SHOW_DELAY_MS = 300;

/**
 * A generic, page-shape-agnostic loading placeholder shown over the content
 * area while an Inertia navigation is in flight. Intentionally the same on
 * every page (not tailored per-layout) so it doesn't need to be kept in
 * sync with each page's real content.
 *
 * Only reacts to real page navigations — in-page interactions (grid
 * filter/sort/pagination, the background locale-switch reload) all pass
 * `preserveState: true`, which is exactly the signal Inertia itself uses to
 * mean "this isn't a new page," so it doubles as the filter here too.
 */
export function RouteLoadingSkeleton() {
    const { t } = useTranslation('common');
    const [visible, setVisible] = useState(false);

    useEffect(() => {
        let showTimer: ReturnType<typeof setTimeout> | undefined;

        // prefetches (hovering a menu entry or card) fire start/finish too, but aren't a navigation
        const removeStart = router.on('start', (event) => {
            if (event.detail.visit.preserveState || event.detail.visit.prefetch) {
                return;
            }

            showTimer = setTimeout(() => setVisible(true), SHOW_DELAY_MS);
        });

        const removeFinish = router.on('finish', (event) => {
            if (event.detail.visit.prefetch) return;
            clearTimeout(showTimer);
            setVisible(false);
        });

        return () => {
            clearTimeout(showTimer);
            removeStart();
            removeFinish();
        };
    }, []);

    if (!visible) {
        return null;
    }

    return (
        <div className={styles.routeVeil} role="status">
            {/* the same busy look as the tables (SmartTable) and the language switch */}
            <FioriBusyIndicator size="M" text={t('loadingData')} />
        </div>
    );
}
