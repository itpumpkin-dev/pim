import { xsrfToken } from '@/lib/csrf';
import { formatDateTime } from '@/lib/format';
import { BusyIndicator, Button, MessageStrip } from '@ui5/webcomponents-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

import styles from './work-grids.module.css';

type Values = Record<string, unknown>;
interface Entry {
    id: number;
    event: string;
    at: string | null;
    user: string | null;
    old: Values;
    new: Values;
}

/** how many changed fields one entry lists before "and N more" */
const FIELD_LINES = 30;

const asList = (value: unknown): string[] => (Array.isArray(value) ? value.map(String) : []);

/**
 * Advanced permissions › ประวัติการแก้ไข: every save of the dialog (custom roles made / changed /
 * deleted, system roles' View permissions) and every Customize Field, newest first — who, when,
 * and what went from what to what. A grid manager sees their own roles and grids only.
 */
export function PermissionsHistory({ reloadKey }: { reloadKey: number }) {
    const { t } = useTranslation('catalog');
    const [entries, setEntries] = useState<Entry[]>([]);
    const [page, setPage] = useState(1);
    const [hasMore, setHasMore] = useState(false);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(false);

    // the tab reopened (or "more" clicked) while a page was loading: only the latest answer counts
    const request = useRef(0);
    const load = useCallback((next: number) => {
        const id = ++request.current;
        setLoading(true);
        setError(false);
        fetch(`/catalog/work-grids/permissions/history?page=${next}`, { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() } })
            .then((res) => (res.ok ? (res.json() as Promise<{ entries: Entry[]; has_more: boolean }>) : Promise.reject(res)))
            .then((body) => {
                if (id !== request.current) return;
                setEntries((prev) => (next === 1 ? body.entries : [...prev, ...body.entries]));
                setHasMore(body.has_more);
                setPage(next);
            })
            .catch(() => id === request.current && setError(true))
            .finally(() => id === request.current && setLoading(false));
    }, []);

    useEffect(() => load(1), [load, reloadKey]);

    const level = (value: unknown) => (typeof value === 'string' ? t(`workGrids.access_${value}`) : '—');
    const yesNo = (value: unknown) => (value ? t('workGrids.histYes') : t('workGrids.histNo'));
    const ticks = (value: unknown) =>
        typeof value === 'string' && value !== ''
            ? value
                  .split(',')
                  .map((k) => t(`workGrids.can_${k}_all`))
                  .join(' / ')
            : t('workGrids.histHidden');
    const viewMode = (value: unknown) => (value === 'all' ? 'All views' : value === 'specific' ? 'Specific views' : '—');
    const fieldMode = (value: unknown) => (value === 'custom' ? t('workGrids.fieldsCustom') : value === 'all' ? t('workGrids.histAllFields') : '—');

    /** "+ added · − removed" of a list, or the list itself when there is no "before" */
    const listChange = (before: unknown, after: unknown, created: boolean) => {
        const was = asList(before);
        const now = asList(after);
        if (created) return now.join(', ') || '—';
        const added = now.filter((x) => !was.includes(x));
        const removed = was.filter((x) => !now.includes(x));
        return [added.length > 0 && `+ ${added.join(', ')}`, removed.length > 0 && `− ${removed.join(', ')}`].filter(Boolean).join('   ') || '—';
    };

    /** the lines of one entry: what changed, from → to */
    const lines = (e: Entry): { label: string; text: string }[] => {
        const created = e.event === 'work_grid_role_created';
        const from = (key: string, format: (v: unknown) => string) =>
            created ? format(e.new[key]) : `${format(e.old[key])} → ${format(e.new[key])}`;
        const out: { label: string; text: string }[] = [];
        const has = (key: string) => key in e.new || key in e.old;

        if (e.event === 'work_grid_columns') {
            const added = asList(e.new.columns);
            const removed = asList(e.old.columns);
            if (added.length > 0) out.push({ label: t('workGrids.histColumnsAdded'), text: added.join(', ') });
            if (removed.length > 0) out.push({ label: t('workGrids.histColumnsRemoved'), text: removed.join(', ') });
            if (typeof e.new.count === 'number') out.push({ label: t('workGrids.histColumnsCount'), text: String(e.new.count) });
            return out;
        }
        // the grids themselves: made / renamed / deleted
        const kind = (value: unknown) => (value === 'ecommerce' ? t('workGrids.histKindEcommerce') : t('workGrids.histKindProducts'));
        if (e.event === 'work_grid_created') {
            out.push({ label: t('workGrids.histKind'), text: kind(e.new.kind) });
            const columns = asList(e.new.columns);
            if (columns.length > 0) {
                // "add all" can make a grid of hundreds: the first ones, then how many more
                const more = columns.length > FIELD_LINES ? ` ${t('workGrids.histMoreFields', { count: columns.length - FIELD_LINES })}` : '';
                out.push({ label: t('workGrids.histColumnsCount'), text: `${columns.length}: ${columns.slice(0, FIELD_LINES).join(', ')}${more}` });
            }
            return out;
        }
        if (e.event === 'work_grid_updated') {
            out.push({ label: t('workGrids.histGridName'), text: `${String(e.old.name ?? '—')} → ${String(e.new.name ?? '—')}` });
            return out;
        }
        if (e.event === 'work_grid_deleted') {
            out.push({ label: t('workGrids.histKind'), text: kind(e.old.kind) });
            if (typeof e.old.count === 'number') out.push({ label: t('workGrids.histColumnsCount'), text: String(e.old.count) });
            return out;
        }
        if (e.event === 'work_grid_role_deleted') {
            if (asList(e.old.members).length > 0) out.push({ label: t('workGrids.members'), text: asList(e.old.members).join(', ') });
            return out;
        }
        if (!created && e.old.name !== e.new.name) out.push({ label: t('workGrids.roleName'), text: `${e.old.name} → ${e.new.name}` });
        if (has('access')) out.push({ label: t('workGrids.tablePermissions'), text: from('access', level) });
        if (has('can_add_records')) out.push({ label: t('workGrids.recordAdd'), text: from('can_add_records', yesNo) });
        if (has('can_delete_records')) out.push({ label: t('workGrids.recordDelete'), text: from('can_delete_records', yesNo) });
        if (has('field_mode')) out.push({ label: t('workGrids.fieldPermissions'), text: from('field_mode', fieldMode) });
        if (has('fields')) {
            const before = (e.old.fields ?? {}) as Record<string, string>;
            const after = (e.new.fields ?? {}) as Record<string, string>;
            const codes = Object.keys({ ...before, ...after }).sort();
            codes
                .slice(0, FIELD_LINES)
                .forEach((code) =>
                    out.push({ label: `· ${code}`, text: created ? ticks(after[code]) : `${ticks(before[code])} → ${ticks(after[code])}` }),
                );
            if (codes.length > FIELD_LINES) out.push({ label: '·', text: t('workGrids.histMoreFields', { count: codes.length - FIELD_LINES }) });
        }
        if (has('view_mode')) out.push({ label: t('workGrids.viewPermissions'), text: from('view_mode', viewMode) });
        if (has('views')) out.push({ label: t('workGrids.histViews'), text: listChange(e.old.views, e.new.views, created) });
        if (has('grids')) out.push({ label: t('workGrids.histViews'), text: listChange(e.old.grids, e.new.grids, false) });
        if (has('members')) out.push({ label: t('workGrids.members'), text: listChange(e.old.members, e.new.members, created) });
        return out;
    };

    const title = (e: Entry) => {
        const name = String(e.new.name ?? e.old.name ?? '—');
        return t(`workGrids.hist_${e.event}`, { name });
    };

    return (
        <div className={styles.permSettings}>
            {error && (
                <MessageStrip design="Negative" hideCloseButton>
                    {t('workGrids.histLoadFailed')}
                </MessageStrip>
            )}
            {!loading && !error && entries.length === 0 && <span className={styles.permHint}>{t('workGrids.histEmpty')}</span>}
            {entries.map((e) => (
                <section key={e.id} className={styles.permCard}>
                    <div className={styles.histHead}>
                        <span className={styles.permCardTitle}>{title(e)}</span>
                        <span className={styles.permHint}>
                            {e.user ?? t('workGrids.histSystem')} · {e.at ? formatDateTime(e.at) : '—'}
                        </span>
                    </div>
                    {lines(e).length > 0 && (
                        <dl className={styles.histLines}>
                            {lines(e).map((line, i) => (
                                <div key={i} className={styles.histLine}>
                                    <dt>{line.label}</dt>
                                    <dd>{line.text}</dd>
                                </div>
                            ))}
                        </dl>
                    )}
                </section>
            ))}
            {loading && (
                <div className={styles.permLoading}>
                    <BusyIndicator active delay={0} />
                </div>
            )}
            {hasMore && !loading && (
                <Button design="Transparent" onClick={() => load(page + 1)}>
                    {t('workGrids.histMore')}
                </Button>
            )}
        </div>
    );
}
