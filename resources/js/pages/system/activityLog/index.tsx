import { type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { type SmartTableColumnFilter } from '@/components/list-report/column-header-filter';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SmartFilterBar } from '@/components/list-report/smart-filter-bar';
import { SmartTable } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { FioriStatus, type FioriTone } from '@/lib/fiori-style';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import { DatePicker, FilterGroupItem, Option, Select, Text } from '@ui5/webcomponents-react';
import { useTranslation } from 'react-i18next';

interface Activity {
    id: number;
    event: string;
    user: string;
    auditable_type: string | null;
    auditable_id: number | null;
    created_at: string;
}

interface PaginatedActivities {
    data: Activity[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface UserOption {
    id: number;
    name: string;
}

interface ActivityLogFilters extends ServerTableFilters {
    event: string | null;
    user_id: number | null;
    date_from: string | null;
    date_to: string | null;
}

const EMPTY_FILTERS: ActivityLogFilters = { event: null, user_id: null, date_from: null, date_to: null };

const EVENT_TONE: Record<string, FioriTone> = {
    created: 'success',
    updated: 'information',
    deleted: 'error',
    login: 'neutral',
};

export default function ActivityLogIndex({
    activities,
    events = [],
    users = [],
    filters = EMPTY_FILTERS,
}: {
    activities: PaginatedActivities;
    events?: string[];
    users?: UserOption[];
    filters?: ActivityLogFilters;
}) {
    const { t } = useTranslation('system');
    const { t: tNav } = useTranslation('nav');
    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('system'), href: '#' },
        { title: tNav('activityLogs'), href: '/system/activity-logs' },
    ];

    // the FilterBar filters ride along with the column header filters and sort
    const barFilters = {
        event: filters.event ?? null,
        user_id: filters.user_id ?? null,
        date_from: filters.date_from ?? null,
        date_to: filters.date_to ?? null,
    };
    const table = useServerTable('/system/activity-logs', filters, barFilters);

    const applyFilters = (partial: Partial<typeof barFilters>) => table.reload({ ...barFilters, ...partial });

    const clearFilters = () => router.get('/system/activity-logs', {}, { preserveState: true, preserveScroll: true, replace: true });

    const hasActiveFilters = Boolean(filters.event || filters.user_id || filters.date_from || filters.date_to);

    const sortHeader = (
        field: string,
        label: string,
        filter: SmartTableColumnFilter['type'] = 'text',
        options?: SmartTableColumnFilter['options'],
    ) => ({
        key: field,
        header: label,
        sort: table.sortFor(field),
        filter: table.filterFor(field, filter, options),
    });

    const columns: FioriResponsiveColumn<Activity>[] = [
        { ...sortHeader('id', t('id')), priority: 'high', render: (activity: Activity) => <Text>#{activity.id}</Text> },
        {
            ...sortHeader('user', t('user')),
            priority: 'always',
            render: (activity: Activity) => <Text style={{ fontWeight: 600 }}>{activity.user}</Text>,
        },
        {
            ...sortHeader(
                'event',
                t('event'),
                'option',
                events.map((event) => ({ value: event, label: t(event, { defaultValue: event.toUpperCase() }).toUpperCase() })),
            ),
            priority: 'always',
            render: (activity: Activity) => (
                <FioriStatus
                    label={t(activity.event, { defaultValue: activity.event.toUpperCase() }).toUpperCase()}
                    tone={EVENT_TONE[activity.event] ?? 'neutral'}
                />
            ),
        },
        {
            ...sortHeader('auditable_type', t('targetResource')),
            priority: 'medium',
            render: (activity: Activity) => <Text style={{ color: 'var(--sapContent_LabelColor)' }}>{activity.auditable_type || '-'}</Text>,
        },
        {
            ...sortHeader('auditable_id', t('targetId')),
            priority: 'low',
            render: (activity: Activity) => <Text>{activity.auditable_id || '-'}</Text>,
        },
        {
            ...sortHeader('created_at', t('time'), 'date'),
            priority: 'high',
            render: (activity: Activity) => (
                <Text style={{ color: 'var(--sapContent_LabelColor)' }}>{new Date(activity.created_at).toLocaleString()}</Text>
            ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('activityLogsTitle', { count: activities.total })} />
            <ListReportPage
                title={tNav('activityLogs')}
                filterBar={
                    <SmartFilterBar<ActivityLogFilters>
                        id="system-activity-logs"
                        value={{ ...EMPTY_FILTERS, ...filters }}
                        standardValue={EMPTY_FILTERS}
                        onApplyVariant={(v) => applyFilters(v)}
                        activeCount={[filters.event, filters.user_id, filters.date_from, filters.date_to].filter(Boolean).length}
                        onClear={hasActiveFilters ? clearFilters : undefined}
                    >
                        <FilterGroupItem filterKey="event" label={t('filterByEvent')} active={Boolean(filters.event)}>
                            <Select
                                accessibleName={t('filterByEvent')}
                                value={filters.event ?? ''}
                                onChange={(e) => applyFilters({ event: e.detail.selectedOption.value || null })}
                            >
                                <Option value="">{t('allEvents')}</Option>
                                {events.map((event) => (
                                    <Option key={event} value={event}>
                                        {t(event, { defaultValue: event })}
                                    </Option>
                                ))}
                            </Select>
                        </FilterGroupItem>
                        <FilterGroupItem filterKey="user_id" label={t('filterByUser')} active={filters.user_id != null}>
                            <Select
                                accessibleName={t('filterByUser')}
                                value={filters.user_id != null ? String(filters.user_id) : ''}
                                onChange={(e) => {
                                    const value = e.detail.selectedOption.value ?? '';
                                    applyFilters({ user_id: value === '' ? null : Number(value) });
                                }}
                            >
                                <Option value="">{t('allUsers')}</Option>
                                {users.map((user) => (
                                    <Option key={user.id} value={String(user.id)}>
                                        {user.name}
                                    </Option>
                                ))}
                            </Select>
                        </FilterGroupItem>
                        <FilterGroupItem filterKey="date_from" label={t('dateFrom')} active={Boolean(filters.date_from)}>
                            <DatePicker
                                accessibleName={t('dateFrom')}
                                valueFormat="yyyy-MM-dd"
                                value={filters.date_from ?? ''}
                                onChange={(e) => applyFilters({ date_from: e.detail.value || null })}
                            />
                        </FilterGroupItem>
                        <FilterGroupItem filterKey="date_to" label={t('dateTo')} active={Boolean(filters.date_to)}>
                            <DatePicker
                                accessibleName={t('dateTo')}
                                valueFormat="yyyy-MM-dd"
                                value={filters.date_to ?? ''}
                                onChange={(e) => applyFilters({ date_to: e.detail.value || null })}
                            />
                        </FilterGroupItem>
                    </SmartFilterBar>
                }
            >
                <SmartTable
                    tableId="system-activity-logs"
                    title={tNav('activityLogs')}
                    count={activities.total}
                    columns={columns}
                    rows={activities.data}
                    getRowKey={(activity) => activity.id}
                    emptyMessage={t('noActivities')}
                    toolbarEnd={<ListPager currentPage={activities.current_page} lastPage={activities.last_page} onPageChange={table.goToPage} />}
                />
            </ListReportPage>
        </AppLayout>
    );
}
