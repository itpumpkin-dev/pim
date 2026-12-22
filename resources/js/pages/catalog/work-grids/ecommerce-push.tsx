import { FioriMessageBox } from '@/components/fiori-message-box';
import { xsrfToken } from '@/lib/csrf';
import { formatDateTime } from '@/lib/format';
import '@ui5/webcomponents-icons/dist/upload-to-cloud.js';
import { BusyIndicator, Button, ObjectStatus } from '@ui5/webcomponents-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

/**
 * E-Commerce work grid › "จัดการ" / "ส่งอัปเดต" (WorkGridController::push(), EcommercePush): a push
 * of the listing's PIM product as an update of the listing that is there — stock and status left
 * as they are, never a new listing — queued, then polled here until it ends.
 */

export const MAX_PUSH = 50;

export interface PushJob {
    id: number;
    status: 'queued' | 'processing' | 'completed' | 'failed';
    message: string | null;
    at: string | null;
}
export interface PushInfo {
    /** why the listing can't be pushed now (Thai, from the server); none: it can */
    reasons: string[];
    /** its last push from this grid */
    last: PushJob | null;
}
interface PushResponse {
    results: Record<string, { job_id: number | null; reasons: string[] }>;
    queued: number;
}
export interface PushOutcome {
    queued: number;
    skipped: { id: number; reasons: string[] }[];
    error?: string;
}

const active = (job: PushJob | null | undefined) => job?.status === 'queued' || job?.status === 'processing';

async function readError(res: Response): Promise<string> {
    try {
        const body = (await res.json()) as { message?: string; errors?: Record<string, string[]> };
        return Object.values(body.errors ?? {})[0]?.[0] ?? body.message ?? `HTTP ${res.status}`;
    } catch {
        return `HTTP ${res.status}`;
    }
}

/** queues pushes and follows them; `onSettled` once every push it follows has ended */
export function useEcommercePush(gridId: number | undefined, onSettled: () => void) {
    // listing id → the job followed for it
    const [jobs, setJobs] = useState<Record<number, PushJob>>({});
    const [sending, setSending] = useState(false);
    const settled = useRef(onSettled);
    settled.current = onSettled;

    const push = useCallback(
        async (listingIds: number[]): Promise<PushOutcome> => {
            if (!gridId) return { queued: 0, skipped: [] };
            setSending(true);
            try {
                const res = await fetch(`/catalog/work-grids/${gridId}/push`, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        'X-XSRF-TOKEN': xsrfToken(),
                    },
                    body: JSON.stringify({ listing_ids: listingIds }),
                });
                if (!res.ok) return { queued: 0, skipped: [], error: await readError(res) };
                const body = (await res.json()) as PushResponse;
                const followed: Record<number, PushJob> = {};
                const skipped: PushOutcome['skipped'] = [];
                Object.entries(body.results).forEach(([id, r]) => {
                    if (r.job_id) followed[Number(id)] = { id: r.job_id, status: 'queued', message: null, at: null };
                    else skipped.push({ id: Number(id), reasons: r.reasons });
                });
                setJobs((prev) => ({ ...prev, ...followed }));
                return { queued: body.queued, skipped };
            } catch (e) {
                return { queued: 0, skipped: [], error: e instanceof Error ? e.message : String(e) };
            } finally {
                setSending(false);
            }
        },
        [gridId],
    );

    // poll the running ones every 3 s
    const running = Object.values(jobs).filter(active);
    const runningKey = running.map((j) => j.id).join(',');
    useEffect(() => {
        if (!gridId || runningKey === '') return;
        const timer = window.setTimeout(async () => {
            const query = runningKey
                .split(',')
                .map((id) => `ids[]=${id}`)
                .join('&');
            try {
                const res = await fetch(`/catalog/work-grids/${gridId}/push-jobs?${query}`, { headers: { Accept: 'application/json' } });
                // a failed poll: try again on the next tick
                if (!res.ok) return setJobs({ ...jobs });
                const body = (await res.json()) as { jobs: Record<string, PushJob> };
                // the effect runs again on every change of `jobs`, so this is the latest
                const next = { ...jobs };
                Object.entries(jobs).forEach(([listingId, job]) => {
                    const fresh = body.jobs[job.id];
                    if (fresh) next[Number(listingId)] = fresh;
                });
                setJobs(next);
                const stillRunning = Object.values(next).some(active);
                if (!stillRunning) settled.current();
            } catch {
                setJobs({ ...jobs });
            }
        }, 3000);
        return () => window.clearTimeout(timer);
    }, [gridId, runningKey, jobs]);

    return { jobs, push, sending };
}

/** a row's "จัดการ" / "ส่งอัปเดต" buttons and its last push */
export function PushCell({
    push,
    job,
    canManage,
    canPush,
    onManage,
    onPush,
}: {
    push?: PushInfo;
    /** the push this page is following for the row (newer than `push.last`) */
    job?: PushJob;
    canManage: boolean;
    canPush: boolean;
    onManage: () => void;
    onPush: () => void;
}) {
    const { t } = useTranslation('catalog');
    const last = job ?? push?.last ?? null;
    const reasons = push?.reasons ?? [];
    const blocked = reasons.length > 0 || active(last);
    return (
        <span style={{ display: 'inline-flex', alignItems: 'center', gap: '0.25rem' }}>
            {canManage && (
                <Button
                    design="Transparent"
                    icon="edit"
                    tooltip={t('workGrids.manageListing')}
                    accessibleName={t('workGrids.manageListing')}
                    onClick={onManage}
                />
            )}
            {canPush && (
                <Button
                    design="Transparent"
                    icon="upload-to-cloud"
                    disabled={blocked}
                    tooltip={reasons.length > 0 ? reasons.join('\n') : t('workGrids.pushOne')}
                    accessibleName={t('workGrids.pushOne')}
                    onClick={onPush}
                />
            )}
            <PushStatus job={last} />
        </span>
    );
}

function PushStatus({ job }: { job: PushJob | null }) {
    const { t } = useTranslation('catalog');
    if (!job) return null;
    if (active(job)) return <BusyIndicator active size="S" text={t('workGrids.pushRunning')} />;
    const at = job.at ? formatDateTime(job.at) : '';
    return job.status === 'completed' ? (
        <ObjectStatus state="Positive" showDefaultIcon title={t('workGrids.pushDoneAt', { at })}>
            {t('workGrids.pushDone')}
        </ObjectStatus>
    ) : (
        <ObjectStatus state="Negative" showDefaultIcon title={[job.message ?? '', at].filter(Boolean).join('\n')}>
            {t('workGrids.pushFailed')}
        </ObjectStatus>
    );
}

/** "ส่งอัปเดต n รายการ?" — a real write to the marketplace */
export function PushConfirm({
    count,
    blockedHere,
    sending,
    onConfirm,
    onCancel,
}: {
    /** listings to push; 0: closed */
    count: number;
    /** of them, the ones on this page that can't go now (they are skipped) */
    blockedHere: number;
    sending: boolean;
    onConfirm: () => void;
    onCancel: () => void;
}) {
    const { t } = useTranslation('catalog');
    return (
        <FioriMessageBox
            open={count > 0}
            title={t('workGrids.pushConfirmTitle')}
            severity="warning"
            confirmLabel={t('workGrids.pushConfirm', { count })}
            confirmLoading={sending}
            onConfirm={onConfirm}
            onCancel={onCancel}
        >
            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.5rem' }}>
                <span>{t('workGrids.pushConfirmBody', { count })}</span>
                <span>{t('workGrids.pushConfirmScope')}</span>
                {blockedHere > 0 && <span>{t('workGrids.pushConfirmSkipped', { count: blockedHere })}</span>}
            </div>
        </FioriMessageBox>
    );
}
