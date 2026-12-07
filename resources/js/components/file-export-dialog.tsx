import '@ui5/webcomponents-icons/dist/download.js';
import '@ui5/webcomponents-icons/dist/lateness.js';
import '@ui5/webcomponents-icons/dist/message-error.js';
import { xsrfToken } from '@/lib/csrf';
import { Bar, BusyIndicator, Button, Dialog, Icon, Link, MessageStrip, Title } from '@ui5/webcomponents-react';
import { useEffect, useRef, useSyncExternalStore } from 'react';
import { useTranslation } from 'react-i18next';

/**
 * "Creating file… → File has been created" dialog for every Export /
 * Download button (SAP Help Portal "Create PDF" pattern): the file is fetched
 * in the background while a blocking dialog shows progress, then the
 * browser download is started automatically and the dialog offers a direct
 * link in case it was blocked.
 *
 * Two entry points, callable from anywhere (one <FileExportDialogHost/> is
 * mounted in AppSidebarLayout):
 *  - downloadFile(url)          — a route that streams the file directly
 *  - queueFile(postUrl, body)   — a route that queues a job; it must answer
 *    `wantsJson()` with { status_url }, which is polled until the job is done
 *    (JobTrackerController::ownFileStatus) and its download_url is fetched.
 */

/** last poll of a queued job — drives the progress line / no-worker warning */
interface QueueProgress {
    status: 'pending' | 'processing' | 'downloading';
    rows: number;
    /** false = still queued and no queue worker is alive (only known while pending) */
    workerAlive: boolean | null;
}

type State =
    | { phase: 'idle' }
    | { phase: 'creating'; queued: boolean; progress?: QueueProgress }
    | { phase: 'ready'; href: string; fileName: string }
    | { phase: 'error'; message: string | null };

let state: State = { phase: 'idle' };
// bumped on every start/close — an older run that is still in flight sees a
// different id and drops its result instead of reopening a closed dialog
let runId = 0;
const listeners = new Set<() => void>();

function setState(next: State) {
    if (state.phase === 'ready') URL.revokeObjectURL(state.href);
    state = next;
    listeners.forEach((l) => l());
}

function subscribe(listener: () => void) {
    listeners.add(listener);
    return () => listeners.delete(listener);
}

function fileNameFrom(disposition: string | null, url: string): string {
    if (disposition) {
        const star = disposition.match(/filename\*\s*=\s*(?:UTF-8|utf-8)''([^;]+)/);
        if (star) return decodeURIComponent(star[1].trim().replace(/^"|"$/g, ''));
        const plain = disposition.match(/filename\s*=\s*("?)([^";]+)\1/);
        if (plain) return plain[2].trim();
    }
    return url.split('?')[0].split('/').pop() || 'download';
}

function triggerSave(href: string, fileName: string) {
    const a = document.createElement('a');
    a.href = href;
    a.download = fileName;
    a.style.display = 'none';
    document.body.appendChild(a);
    a.click();
    a.remove();
}

async function errorMessage(res: Response): Promise<string | null> {
    try {
        if ((res.headers.get('Content-Type') ?? '').includes('json')) {
            const body = await res.json();
            if (typeof body?.message === 'string' && body.message !== '') return body.message;
        }
    } catch {
        /* fall through to the generic message */
    }
    return null;
}

/** fetch → blob → auto-download, as part of run `id` */
async function fetchAndSave(url: string, id: number) {
    const res = await fetch(url, { credentials: 'same-origin', headers: { Accept: '*/*' } });
    if (id !== runId) return;
    // a redirect back (validation / auth) lands on an HTML page with 200
    const isHtml = (res.headers.get('Content-Type') ?? '').includes('text/html');
    if (!res.ok || isHtml) {
        setState({ phase: 'error', message: res.ok ? null : await errorMessage(res) });
        return;
    }
    const fileName = fileNameFrom(res.headers.get('Content-Disposition'), url);
    const blob = await res.blob();
    if (id !== runId) return;
    const href = URL.createObjectURL(blob);
    setState({ phase: 'ready', href, fileName });
    triggerSave(href, fileName);
}

export function downloadFile(url: string): void {
    const id = ++runId;
    setState({ phase: 'creating', queued: false });
    fetchAndSave(url, id).catch(() => id === runId && setState({ phase: 'error', message: null }));
}

const POLL_MS = 2000;

export function queueFile(postUrl: string, body: Record<string, unknown>): void {
    const id = ++runId;
    setState({ phase: 'creating', queued: true });

    const run = async () => {
        const res = await fetch(postUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
            body: JSON.stringify(body),
        });
        if (id !== runId) return;
        if (!res.ok) {
            setState({ phase: 'error', message: await errorMessage(res) });
            return;
        }
        const { status_url: statusUrl } = (await res.json()) as { status_url: string };

        while (id === runId) {
            await new Promise((r) => setTimeout(r, POLL_MS));
            if (id !== runId) return;
            const poll = await fetch(statusUrl, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            if (!poll.ok) continue; // transient — keep polling
            const s = (await poll.json()) as {
                status: string;
                download_url: string | null;
                rows_processed?: number;
                queue_worker_alive?: boolean | null;
            };
            if (id !== runId) return;
            if (s.status === 'failed' || s.status === 'cancelled') {
                setState({ phase: 'error', message: null });
                return;
            }
            const rows = s.rows_processed ?? 0;
            if (s.download_url) {
                setState({ phase: 'creating', queued: true, progress: { status: 'downloading', rows, workerAlive: null } });
                await fetchAndSave(s.download_url, id);
                return;
            }
            setState({
                phase: 'creating',
                queued: true,
                progress: {
                    status: s.status === 'pending' ? 'pending' : 'processing',
                    rows,
                    workerAlive: s.queue_worker_alive ?? null,
                },
            });
        }
    };
    run().catch(() => id === runId && setState({ phase: 'error', message: null }));
}

function close() {
    runId++;
    setState({ phase: 'idle' });
}

export function FileExportDialogHost() {
    const { t } = useTranslation('common');
    const live = useSyncExternalStore(subscribe, () => state);
    // keep showing the last content while UI5 plays the close animation —
    // otherwise the dialog flashes an empty "creating" body on Close
    const lastShown = useRef<Exclude<State, { phase: 'idle' }> | null>(null);
    if (live.phase !== 'idle') lastShown.current = live;
    const current: State = live.phase === 'idle' ? (lastShown.current ?? live) : live;

    // leaving the page (Inertia keeps this host mounted) shouldn't keep an old dialog open
    useEffect(() => () => close(), []);

    const header = (icon: string, title: string, color?: string) => (
        <div style={{ display: 'flex', alignItems: 'center', gap: '0.625rem', width: '100%', padding: '0.5rem 0' }}>
            <Icon name={icon} style={{ width: '1.5rem', height: '1.5rem', flexShrink: 0, color: color ?? 'var(--sapTextColor)' }} />
            <Title level="H5" size="H5" wrappingType="Normal">
                {title}
            </Title>
        </div>
    );

    const body =
        current.phase === 'creating' ? (
            <>
                <p style={{ margin: 0 }}>{current.queued ? t('fileExport.creatingQueued') : t('fileExport.creating')}</p>
                {current.queued && current.progress && (
                    <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', marginTop: '1rem', color: 'var(--sapContent_LabelColor)' }}>
                        <BusyIndicator active size="S" delay={0} />
                        <span>
                            {current.progress.status === 'pending'
                                ? t('fileExport.statusPending')
                                : current.progress.status === 'downloading'
                                  ? t('fileExport.statusDownloading')
                                  : current.progress.rows > 0
                                    ? t('fileExport.statusRows', { count: current.progress.rows, formatted: current.progress.rows.toLocaleString() })
                                    : t('fileExport.statusPreparing')}
                        </span>
                    </div>
                )}
                {current.queued && current.progress?.workerAlive === false && (
                    <MessageStrip design="Critical" hideCloseButton style={{ marginTop: '1rem' }}>
                        {t('fileExport.noWorker')}
                    </MessageStrip>
                )}
            </>
        ) : current.phase === 'ready' ? (
            <>
                <p style={{ margin: '0 0 1rem' }}>{t('fileExport.ready')}</p>
                <p style={{ margin: 0 }}>
                    {t('fileExport.notStarted')}{' '}
                    <Link onClick={() => triggerSave(current.href, current.fileName)}>{t('fileExport.downloadDirectly')}</Link>
                </p>
            </>
        ) : current.phase === 'error' ? (
            <p style={{ margin: 0 }}>{current.message ?? t('fileExport.failed')}</p>
        ) : null;

    return (
        <Dialog
            open={live.phase !== 'idle'}
            accessibleRole="AlertDialog"
            style={{ width: 'min(40rem, calc(100vw - 2rem))' }}
            onBeforeClose={(e) => {
                // only ESC is intercepted (→ same as Close); a close caused by
                // `open` turning false must go through, or the dialog sticks
                if (!e.detail.escPressed) return;
                e.preventDefault();
                close();
            }}
            header={
                current.phase === 'ready'
                    ? header('download', t('fileExport.readyTitle'))
                    : current.phase === 'error'
                      ? header('message-error', t('fileExport.failedTitle'), 'var(--sapNegativeColor)')
                      : header('lateness', t('fileExport.creatingTitle'))
            }
            footer={
                <Bar
                    design="Footer"
                    endContent={
                        <>
                            <Button design="Transparent" onClick={close}>
                                {t('fileExport.close')}
                            </Button>
                            {current.phase !== 'error' && (
                                <Button
                                    icon="download"
                                    design={current.phase === 'ready' ? 'Emphasized' : 'Default'}
                                    disabled={current.phase !== 'ready'}
                                    onClick={() => current.phase === 'ready' && triggerSave(current.href, current.fileName)}
                                >
                                    {t('fileExport.download')}
                                </Button>
                            )}
                        </>
                    }
                />
            }
        >
            <div style={{ color: 'var(--sapTextColor)', fontSize: 'var(--sapFontSize)', lineHeight: 1.5, padding: '0.5rem 0' }}>{body}</div>
        </Dialog>
    );
}
