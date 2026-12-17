import type { GlobalEvent } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-fiori/dist/illustrations/UnableToLoad.js';
import '@ui5/webcomponents-icons/dist/refresh.js';
import { Bar, Button, Dialog, IllustratedMessage } from '@ui5/webcomponents-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

interface RequestError {
    /** HTTP status, or null when the server couldn't be reached */
    status: number | null;
    /** the response's HTML (an error page) — "รายละเอียด" opens it in a new tab, local dev only */
    html: string | null;
    /** whether "ลองอีกครั้ง" is offered — never for a save/delete, see below */
    retryable: boolean;
}

type Visit = GlobalEvent<'start'>['detail']['visit'];

/** the part of the failed request's axios config needed to find the visit that sent it */
interface RequestConfig {
    url?: string;
    method?: string;
    headers?: Record<string, unknown>;
}

const requestKey = (url: string, only: string) => `${url.split('#')[0]}|${only}`;
const visitKey = (visit: Visit) => requestKey(visit.url.href, visit.only.concat(visit.reset).join(','));
const configKey = (config: RequestConfig) => requestKey(config.url ?? '', String(config.headers?.['X-Inertia-Partial-Data'] ?? ''));

/**
 * Illustrated Message in a Dialog (sap.m.sample.IllustratedMessageInDialog): a Dialog with the
 * Error state, the sapIllus-UnableToLoad illustration, Retry and Close — shown when an
 * Inertia visit fails instead of Inertia's own modal with the raw error page:
 *  - `invalid`: the server answered without an Inertia page (500 / 503 / a gateway error page)
 *  - `exception`: the request never got an answer (offline, connection dropped)
 * 403 / 419 never get here — the server turns them into a flash and a redirect (bootstrap/app.php).
 *
 * Retry sends the failed GET visits again. When the visit isn't known (a link that was only
 * hovered/prefetched, a page chunk that didn't load) it reloads the whole page. A failed save or
 * delete gets no Retry: the server may have processed it already, and the form is still filled in.
 */
export function RequestErrorDialog() {
    const { t } = useTranslation('common');
    const [error, setError] = useState<RequestError | null>(null);
    const [open, setOpen] = useState(false);
    const failedVisits = useRef(new Map<string, Visit>());
    const needsPageReload = useRef(false);
    const retryOnClose = useRef(false);

    useEffect(() => {
        // the GET visits under way, by request — the error events only carry the axios config
        const visits = new Map<string, Visit>();
        const track = (visit: Visit) => {
            if (visit.method === 'get' && !visit.prefetch) visits.set(visitKey(visit), visit);
        };
        const fail = (config: RequestConfig | undefined, status: number | null, html: string | null) => {
            const retryable = !config || (config.method ?? 'get').toLowerCase() === 'get';
            if (retryable) {
                const key = config && configKey(config);
                const visit = key ? visits.get(key) : undefined;
                if (key && visit) failedVisits.current.set(key, visit);
                else needsPageReload.current = true;
            }
            setError({ status, html, retryable });
            setOpen(true);
        };

        // `before` also covers a click served by a prefetch, which never fires `start`;
        // `start` then replaces the entry with the visit that has its callbacks
        const offBefore = router.on('before', (event) => track(event.detail.visit as Visit));
        const offStart = router.on('start', (event) => track(event.detail.visit));
        const offFinish = router.on('finish', (event) => {
            const { visit } = event.detail;
            if (!visit.prefetch) visits.delete(visitKey(visit));
        });
        const offNavigate = router.on('navigate', () => {
            visits.forEach((visit, key) => !visit.async && visits.delete(key));
        });
        const offInvalid = router.on('invalid', (event) => {
            event.preventDefault();
            const { status, data, config } = event.detail.response;
            fail(config, status, typeof data === 'string' && data.trim() !== '' ? data : null);
        });
        const offException = router.on('exception', (event) => {
            event.preventDefault();
            fail((event.detail.exception as { config?: RequestConfig }).config, null, null);
        });
        return () => {
            offBefore();
            offStart();
            offFinish();
            offNavigate();
            offInvalid();
            offException();
        };
    }, []);

    if (!error) return null;

    const description =
        error.status === null
            ? t('requestError.offline')
            : error.status === 503
              ? t('requestError.maintenance')
              : error.status >= 500
                ? t('requestError.server', { status: error.status })
                : t('requestError.unexpected', { status: error.status });

    const showDetails = () => {
        if (!error.html) return;
        const url = URL.createObjectURL(new Blob([error.html], { type: 'text/html' }));
        window.open(url, '_blank', 'noopener');
        window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
    };

    const retry = () => {
        retryOnClose.current = true;
        setOpen(false);
    };

    // the retry waits for the dialog's close event, so a visit that fails again at once can reopen it
    const handleClose = () => {
        const shouldRetry = retryOnClose.current;
        const reloadPage = needsPageReload.current;
        const visits = [...failedVisits.current.values()];
        retryOnClose.current = false;
        needsPageReload.current = false;
        failedVisits.current.clear();
        setOpen(false);

        if (!shouldRetry) return;
        if (reloadPage) {
            window.location.reload();
            return;
        }
        visits.forEach((visit) =>
            router.visit(visit.url, {
                ...visit,
                ...{ completed: false, cancelled: false, interrupted: false },
                // Inertia keeps a failed prefetch and would answer from it; a different header makes it miss
                headers: { ...visit.headers, 'X-Retry': '1' },
            }),
        );
    };

    return (
        <Dialog
            open={open}
            headerText={t('requestError.dialogTitle')}
            state="Negative"
            style={{ width: '20rem' }}
            onClose={handleClose}
            footer={
                <Bar
                    design="Footer"
                    endContent={
                        <>
                            {import.meta.env.DEV && error.html && (
                                <Button design="Transparent" onClick={showDetails}>
                                    {t('requestError.details')}
                                </Button>
                            )}
                            {error.retryable && (
                                <Button design="Emphasized" icon="refresh" onClick={retry}>
                                    {t('messageBox.retry')}
                                </Button>
                            )}
                            <Button design={error.retryable ? 'Transparent' : 'Emphasized'} onClick={() => setOpen(false)}>
                                {t('requestError.close')}
                            </Button>
                        </>
                    }
                />
            }
        >
            <IllustratedMessage name="UnableToLoad" design="Dialog" titleText={t('requestError.title')} subtitleText={description} />
        </Dialog>
    );
}
