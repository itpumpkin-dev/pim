import { FioriHeroBanner } from '@/components/fiori-hero-banner';
import { SmartTable, type SmartTableExportFormat } from '@/components/list-report/smart-table';
import { useClientTable } from '@/components/list-report/use-client-table';
import { AreaTrendChart, DonutChart } from '@/components/lite-charts';
import { ThumbImage } from '@/components/thumb-image';
import AppLayout from '@/layouts/app-layout';
import { downloadCsv } from '@/lib/csv';
import { FioriStatus, type FioriTone } from '@/lib/fiori-style';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/add-product.js';
import '@ui5/webcomponents-icons/dist/bell.js';
import '@ui5/webcomponents-icons/dist/navigation-right-arrow.js';
import '@ui5/webcomponents-icons/dist/overflow.js';
import '@ui5/webcomponents-icons/dist/refresh.js';
import '@ui5/webcomponents-icons/dist/upload.js';
import {
    AnalyticalCardHeader,
    Button,
    ButtonBadge,
    Card,
    CardHeader,
    DatePicker,
    Label,
    Menu,
    MenuItem,
    NumericSideIndicator,
    Option,
    Select,
    Text,
} from '@ui5/webcomponents-react';
import { useEffect, useRef, useState, type ComponentProps, type CSSProperties } from 'react';
import { useTranslation } from 'react-i18next';

import styles from './dashboard.module.css';

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Dashboard',
        href: '/dashboard',
    },
];

interface RecentActivity {
    id: number;
    event: string;
    user: string;
    auditable_type: string | null;
    auditable_id: number | null;
    created_at: string;
}

interface TopViewedProduct {
    id: number;
    sku: string;
    name: string;
    category: string;
    image: string | null;
    views: number;
}

interface CategoryOption {
    id: number;
    name: string;
}

interface DashboardFilters {
    category_id: number | null;
    date_from: string | null;
    date_to: string | null;
}

interface ActivityTrendPoint {
    date: string;
    count: number;
}

interface CategoryPieSlice {
    label: string;
    value: number;
}

interface DashboardProps {
    totalProduct: number;
    totalProductTrend?: number | null;
    totalCategory: number;
    totalCategoryTrend?: number | null;
    totalAttribute: number;
    totalAttributeTrend?: number | null;
    totalGroup: number;
    totalGroupTrend?: number | null;
    totalFamilies: number;
    totalFamiliesTrend?: number | null;
    totalLocale: number;
    totalLocaleTrend?: number | null;
    totalCurrencies: number;
    totalCurrenciesTrend?: number | null;
    totalChannels: number;
    totalChannelsTrend?: number | null;
    lowStockCount?: number;
    recentActivities?: RecentActivity[];
    topViewedProducts?: TopViewedProduct[];
    categoryOptions?: CategoryOption[];
    failedJobsCount?: number;
    activityTrendChart?: ActivityTrendPoint[];
    categoryPieChart?: CategoryPieSlice[];
    filters?: DashboardFilters;
}

const EMPTY_FILTERS: DashboardFilters = { category_id: null, date_from: null, date_to: null };

interface KpiTile {
    title: string;
    value: number;
    trend: number | null;
    link?: string;
    caption?: string;
    state?: 'Neutral' | 'Critical';
    permission?: string;
}

const prefersReducedMotion = () => typeof window !== 'undefined' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/**
 * Animates a number from its previous value to `target` (0 on first render),
 * easing out over `duration` ms. Jumps straight to the target when the user
 * prefers reduced motion. The first render is always 0 (also under SSR) so
 * server and client markup match; the effect takes it from there.
 */
function useCountUp(target: number, duration = 1000): number {
    const [value, setValue] = useState(0);
    const currentRef = useRef(value);

    useEffect(() => {
        if (prefersReducedMotion()) {
            currentRef.current = target;
            setValue(target);
            return;
        }
        const from = currentRef.current;
        if (from === target) return;
        const start = performance.now();
        let frame = 0;
        const tick = (now: number) => {
            const progress = Math.min(1, (now - start) / duration);
            const eased = 1 - Math.pow(1 - progress, 3);
            const next = Math.round(from + (target - from) * eased);
            currentRef.current = next;
            setValue(next);
            if (progress < 1) frame = requestAnimationFrame(tick);
        };
        frame = requestAnimationFrame(tick);
        return () => cancelAnimationFrame(frame);
    }, [target, duration]);

    return value;
}

/**
 * Fiori analytical (KPI) card: title, big number, trend arrow, and a side
 * indicator with the % change vs. 7 days ago. Clickable when it has a link.
 */
function KpiCard({ tile, trendLabel, index }: { tile: KpiTile; trendLabel: string; index: number }) {
    const displayValue = useCountUp(tile.value);
    const hasTrend = tile.trend !== null && tile.trend !== undefined;
    const isUp = hasTrend && (tile.trend as number) >= 0;

    return (
        <Card
            className={tile.link ? `${styles.kpiTile} ${styles.kpiCardLink}` : styles.kpiTile}
            style={{ '--tile-i': index } as CSSProperties}
            header={
                <AnalyticalCardHeader
                    titleText={tile.title}
                    value={String(displayValue)}
                    state={tile.state ?? 'Neutral'}
                    trend={hasTrend ? (isUp ? 'Up' : 'Down') : 'None'}
                    description={tile.caption}
                    onClick={tile.link ? () => router.visit(tile.link as string) : undefined}
                >
                    {hasTrend && (
                        <NumericSideIndicator
                            titleText={trendLabel}
                            number={`${isUp ? '+' : ''}${tile.trend}`}
                            unit="%"
                            state={(isUp ? 'Good' : 'Error') as ComponentProps<typeof NumericSideIndicator>['state']}
                        />
                    )}
                </AnalyticalCardHeader>
            }
        />
    );
}

export default function Dashboard({
    totalProduct = 0,
    totalProductTrend = null,
    totalCategory = 0,
    totalCategoryTrend = null,
    totalAttribute = 0,
    totalAttributeTrend = null,
    totalGroup = 0,
    totalGroupTrend = null,
    totalFamilies = 0,
    totalFamiliesTrend = null,
    totalLocale = 0,
    totalLocaleTrend = null,
    totalCurrencies = 0,
    totalCurrenciesTrend = null,
    totalChannels = 0,
    totalChannelsTrend = null,
    lowStockCount = 0,
    recentActivities = [],
    topViewedProducts = [],
    categoryOptions = [],
    failedJobsCount = 0,
    activityTrendChart = [],
    categoryPieChart = [],
    filters = EMPTY_FILTERS,
}: DashboardProps) {
    const { t, i18n } = useTranslation('dashboard');
    const { auth } = usePage<SharedData>().props;
    const permissions = auth?.permissions || [];
    const [moreAnchor, setMoreAnchor] = useState<null | HTMLElement>(null);

    const applyFilters = (partial: Partial<DashboardFilters>) => {
        router.get(
            '/dashboard',
            {
                category_id: partial.category_id !== undefined ? partial.category_id : filters.category_id,
                date_from: partial.date_from !== undefined ? partial.date_from : filters.date_from,
                date_to: partial.date_to !== undefined ? partial.date_to : filters.date_to,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const clearFilters = () => router.get('/dashboard', {}, { preserveState: true, preserveScroll: true, replace: true });

    const handleRefresh = () => {
        router.get(
            '/dashboard',
            { category_id: filters.category_id, date_from: filters.date_from, date_to: filters.date_to, refresh: 1 },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const hasActiveFilters = Boolean(filters.category_id || filters.date_from || filters.date_to);

    // the column header sort and filters of the two tables
    const topViewedTable = useClientTable(topViewedProducts, {
        rank: { type: 'text', value: (product) => topViewedProducts.indexOf(product) + 1 },
        product: { type: 'text', value: (product) => [product.name, product.sku] },
        category: { type: 'text' },
        views: { type: 'text' },
    });
    const topViewedHeader = (key: string) => ({ sort: topViewedTable.sortFor(key), filter: topViewedTable.filterFor(key) });
    const activityTable = useClientTable(recentActivities, {
        id: { type: 'text' },
        user: { type: 'text' },
        event: {
            type: 'option',
            options: ['created', 'updated', 'deleted', 'login', 'logout'].map((event) => ({
                value: event,
                label: t(event, { defaultValue: event.toUpperCase() }).toUpperCase(),
            })),
        },
        resource: { type: 'text', value: (activity) => activity.auditable_type },
        targetId: { type: 'text', value: (activity) => activity.auditable_id },
        time: { type: 'date', value: (activity) => activity.created_at },
    });
    const activityHeader = (key: string) => ({ sort: activityTable.sortFor(key), filter: activityTable.filterFor(key) });

    // SmartTable Export: the visible columns, in the order the user arranged them
    const handleExportActivity = (_format: SmartTableExportFormat, columnKeys: string[]) => {
        const exportColumns: Record<string, { header: string; value: (activity: RecentActivity) => string | number }> = {
            id: { header: t('id'), value: (activity) => activity.id },
            user: { header: t('user'), value: (activity) => activity.user },
            event: { header: t('event'), value: (activity) => activity.event },
            resource: { header: t('targetResource'), value: (activity) => activity.auditable_type ?? '-' },
            targetId: { header: t('targetId'), value: (activity) => activity.auditable_id ?? '-' },
            time: { header: t('time'), value: (activity) => new Date(activity.created_at).toLocaleString() },
        };
        const keys = columnKeys.filter((key) => key in exportColumns);
        downloadCsv(
            `recent-activity-${filters.date_from ?? 'all'}_${filters.date_to ?? 'all'}.csv`,
            keys.map((key) => exportColumns[key].header),
            activityTable.rows.map((activity) => keys.map((key) => exportColumns[key].value(activity))),
        );
    };

    // KPI tiles (Fiori analytical cards). Only "low stock" switches to the
    // Critical state, and only when it's actually non-zero: it's the one
    // tile that is semantically an alert.
    const kpiTiles: KpiTile[] = (
        [
            { title: t('products'), value: totalProduct, trend: totalProductTrend, link: '/catalog/products', permission: 'products.list_products' },
            {
                title: t('categories'),
                value: totalCategory,
                trend: totalCategoryTrend,
                link: '/catalog/categories',
                permission: 'categories.list_categories',
            },
            {
                title: t('attributes'),
                value: totalAttribute,
                trend: totalAttributeTrend,
                link: '/catalog/attributes',
                permission: 'attributes.list_attributes',
            },
            {
                title: t('attributeGroups'),
                value: totalGroup,
                trend: totalGroupTrend,
                link: '/catalog/attributeGroups',
                permission: 'attribute_groups.list_attribute_groups',
            },
            {
                title: t('families'),
                value: totalFamilies,
                trend: totalFamiliesTrend,
                link: '/catalog/attributeFamilies',
                permission: 'attribute_families.list_attribute_families',
            },
            { title: t('locales'), value: totalLocale, trend: totalLocaleTrend, link: '/system/locales', permission: 'locales.list_locales' },
            {
                title: t('currencies'),
                value: totalCurrencies,
                trend: totalCurrenciesTrend,
                link: '/catalog/currencies',
                permission: 'currencies.list_currencies',
            },
            {
                title: t('channels'),
                value: totalChannels,
                trend: totalChannelsTrend,
                link: '/catalog/channels',
                permission: 'channels.list_channels',
            },
            {
                title: t('lowStock'),
                value: lowStockCount,
                trend: null,
                link: '/catalog/products',
                caption: t('lowStockCaption'),
                state: lowStockCount > 0 ? 'Critical' : 'Neutral',
                permission: 'products.list_products',
            },
        ] as KpiTile[]
    ).filter((tile) => !tile.permission || permissions.includes(tile.permission));

    // "System Console" widget (Manage Users/Manage Roles launcher) is gated
    // separately from the activity log preview below — they're unrelated
    // permissions even though both used to piggyback on the same one.
    const canViewSystemConsole = permissions.includes('users.list_users') || permissions.includes('roles.list_roles');
    const canViewActivity = permissions.includes('activity_logs.list_activity_logs');
    const canViewProducts = permissions.includes('products.list_products');

    // Hero banner: time-of-day greeting + today's date in the UI language.
    const now = new Date();
    const hour = now.getHours();
    const greetingKey = hour < 12 ? 'heroGoodMorning' : hour < 18 ? 'heroGoodAfternoon' : 'heroGoodEvening';
    const displayName = auth?.user?.first_name || auth?.user?.name || auth?.user?.username || '';
    let todayText: string;
    try {
        todayText = now.toLocaleDateString(i18n.language, { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' });
    } catch {
        todayText = now.toLocaleDateString();
    }

    const trendDataset = activityTrendChart.map((point) => ({ label: point.date.slice(5), value: point.count }));
    const pieDataset = categoryPieChart.map((slice) => ({ label: slice.label, value: slice.value }));

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('dashboard')} />
            <div className={styles.page}>
                {/* Hero banner (sap.f.HeroBanner: header block bottom, actions bottom-start, equal columns) */}
                <FioriHeroBanner
                    className={styles.hero}
                    headerText={t(greetingKey, { name: displayName })}
                    overlineText={todayText}
                    columnsRatio="Equal"
                    actionsPlacement="BottomStart"
                    headerBlockPlacement="Bottom"
                    // actions={
                    //     <>
                    //         {permissions.includes('products.create_products') && (
                    //             <Button icon="add-product" onClick={() => router.visit('/catalog/products/create')}>
                    //                 {t('heroNewProduct')}
                    //             </Button>
                    //         )}
                    //         {permissions.includes('import_configs.list_import_configs') && (
                    //             <Button icon="upload" onClick={() => router.visit('/import-export/imports')}>
                    //                 {t('heroImport')}
                    //             </Button>
                    //         )}
                    //         {permissions.includes('export_configs.list_export_configs') && (
                    //             <Button icon="download" onClick={() => router.visit('/import-export/exports')}>
                    //                 {t('heroExport')}
                    //             </Button>
                    //         )}
                    //     </>
                    // }
                />

                {/* Toolbar: filters, export, notifications */}
                <Card style={{ marginBottom: '1.5rem' }}>
                    <div style={{ display: 'flex', flexWrap: 'wrap', gap: '1rem', alignItems: 'flex-end', padding: '1rem' }}>
                        {canViewProducts && categoryOptions.length > 0 && (
                            <div style={{ display: 'flex', flexDirection: 'column', minWidth: 200 }}>
                                <Label for="dashboard-category-filter" showColon={false}>
                                    {t('filterByCategory')}
                                </Label>
                                <Select
                                    id="dashboard-category-filter"
                                    accessibleName={t('filterByCategory')}
                                    value={filters.category_id != null ? String(filters.category_id) : ''}
                                    onChange={(event) => {
                                        const value = event.detail.selectedOption?.value ?? '';
                                        applyFilters({ category_id: value === '' ? null : Number(value) });
                                    }}
                                    style={{ width: '100%' }}
                                >
                                    <Option value="">{t('allCategories')}</Option>
                                    {categoryOptions.map((category) => (
                                        <Option key={category.id} value={String(category.id)}>
                                            {category.name}
                                        </Option>
                                    ))}
                                </Select>
                            </div>
                        )}

                        <div style={{ display: 'flex', flexDirection: 'column' }}>
                            <Label for="dashboard-date-from" showColon={false}>
                                {t('dateFrom')}
                            </Label>
                            <DatePicker
                                id="dashboard-date-from"
                                accessibleName={t('dateFrom')}
                                valueFormat="yyyy-MM-dd"
                                value={filters.date_from ?? ''}
                                onChange={(event) => applyFilters({ date_from: event.detail.value || null })}
                            />
                        </div>
                        <div style={{ display: 'flex', flexDirection: 'column' }}>
                            <Label for="dashboard-date-to" showColon={false}>
                                {t('dateTo')}
                            </Label>
                            <DatePicker
                                id="dashboard-date-to"
                                accessibleName={t('dateTo')}
                                valueFormat="yyyy-MM-dd"
                                value={filters.date_to ?? ''}
                                onChange={(event) => applyFilters({ date_to: event.detail.value || null })}
                            />
                        </div>

                        {hasActiveFilters && (
                            <Button design="Transparent" onClick={clearFilters}>
                                {t('clearFilters')}
                            </Button>
                        )}

                        <div style={{ flexGrow: 1 }} />

                        {permissions.includes('job_trackers.list_job_trackers') && (
                            <Button
                                design="Transparent"
                                icon="bell"
                                tooltip={t('failedJobsTooltip', { count: failedJobsCount })}
                                accessibleName={t('failedJobsTooltip', { count: failedJobsCount })}
                                onClick={() => router.visit('/import-export/jobs')}
                                badge={failedJobsCount > 0 ? <ButtonBadge design="OverlayText" text={String(failedJobsCount)} /> : undefined}
                            />
                        )}
                    </div>
                </Card>

                {/* KPI tiles */}
                <div className={styles.tileGrid} style={{ marginBottom: '2rem' }}>
                    {kpiTiles.map((tile, index) => (
                        <KpiCard key={tile.title} tile={tile} index={index} trendLabel={t('vs7DaysAgo')} />
                    ))}
                </div>

                {/* Row 2.5 - Top Viewed Products */}
                {canViewProducts && (
                    <div className={styles.tableBlock}>
                        <SmartTable<TopViewedProduct>
                            tableId="dashboard-top-viewed"
                            title={t('topViewedProducts')}
                            fill={false}
                            widthModes={false}
                            footer={<Label>{t('topViewedSubtitle')}</Label>}
                            columns={[
                                {
                                    key: 'rank',
                                    header: t('rank'),
                                    sort: topViewedTable.sortFor('rank'),
                                    width: '5rem',
                                    render: (product) => {
                                        const index = topViewedProducts.indexOf(product);
                                        return (
                                            <span style={{ fontWeight: 700, color: index < 3 ? 'var(--sapBrandColor)' : undefined }}>
                                                #{index + 1}
                                            </span>
                                        );
                                    },
                                },
                                {
                                    key: 'product',
                                    header: t('product'),
                                    ...topViewedHeader('product'),
                                    minWidth: '14rem',
                                    render: (product) => (
                                        <div style={{ display: 'flex', alignItems: 'center', gap: '0.75rem' }}>
                                            <ThumbImage
                                                displaySize={36}
                                                src={product.image ?? `https://images.dcpumpkin.com/images/product/500/${product.sku}.jpg`}
                                                alt={product.name}
                                                onError={(event) => {
                                                    (event.currentTarget as HTMLImageElement).style.visibility = 'hidden';
                                                }}
                                                style={{
                                                    width: 36,
                                                    height: 36,
                                                    objectFit: 'contain',
                                                    borderRadius: 'var(--sapElement_BorderCornerRadius)',
                                                    border: '1px solid var(--sapGroup_ContentBorderColor)',
                                                    background: 'var(--sapList_HeaderBackground)',
                                                    flexShrink: 0,
                                                }}
                                            />
                                            <span style={{ fontWeight: 600 }}>{product.name}</span>
                                        </div>
                                    ),
                                },
                                {
                                    key: 'category',
                                    header: t('category'),
                                    ...topViewedHeader('category'),
                                    priority: 'medium',
                                    render: (product) => <span className={styles.secondary}>{product.category}</span>,
                                },
                                {
                                    key: 'views',
                                    header: t('views'),
                                    sort: topViewedTable.sortFor('views'),
                                    priority: 'high',
                                    align: 'right',
                                    render: (product) => <span style={{ fontWeight: 700 }}>{product.views}</span>,
                                },
                            ]}
                            rows={topViewedTable.rows}
                            getRowKey={(product) => product.id}
                            emptyMessage={t('noViewData')}
                        />
                    </div>
                )}

                {/* Row 2.6 - Charts */}
                {(canViewActivity || canViewProducts) && (
                    <div className={styles.chartGrid} style={{ marginBottom: '2rem' }}>
                        {canViewActivity && (
                            <Card style={{ height: '100%' }} header={<CardHeader titleText={t('activityTrendChartTitle')} />}>
                                <div style={{ padding: '1rem' }}>
                                    <AreaTrendChart data={trendDataset} seriesLabel={t('activityCount')} height={260} />
                                </div>
                            </Card>
                        )}
                        {canViewProducts && (
                            <Card style={{ height: '100%' }} header={<CardHeader titleText={t('categoryPieChartTitle')} />}>
                                <div style={{ padding: '1rem' }}>
                                    {categoryPieChart.length > 0 ? (
                                        <DonutChart data={pieDataset} height={260} />
                                    ) : (
                                        <div style={{ color: 'var(--sapContent_LabelColor)', padding: '2rem 0', textAlign: 'center' }}>
                                            {t('noChartData')}
                                        </div>
                                    )}
                                </div>
                            </Card>
                        )}
                    </div>
                )}

                {/* System Console */}
                {canViewSystemConsole && (
                    <Card
                        header={
                            <CardHeader
                                titleText={t('systemConsole')}
                                action={
                                    <div style={{ display: 'flex', gap: '0.25rem' }}>
                                        <Button
                                            design="Transparent"
                                            icon="refresh"
                                            tooltip={t('refresh')}
                                            accessibleName={t('refresh')}
                                            onClick={handleRefresh}
                                        />
                                        <Button
                                            design="Transparent"
                                            icon="overflow"
                                            accessibleName={t('systemConsole')}
                                            onClick={(event) => setMoreAnchor(event.currentTarget as HTMLElement)}
                                        />
                                        <Menu
                                            opener={moreAnchor}
                                            open={Boolean(moreAnchor)}
                                            onClose={() => setMoreAnchor(null)}
                                            onItemClick={(event) => {
                                                const href = (event.detail.item as HTMLElement).dataset.href;
                                                setMoreAnchor(null);
                                                if (href) router.visit(href);
                                            }}
                                        >
                                            {permissions.includes('users.list_users') && (
                                                <MenuItem text={t('manageUsers')} data-href="/system/user" />
                                            )}
                                            {permissions.includes('roles.list_roles') && (
                                                <MenuItem text={t('manageRoles')} data-href="/system/roles" />
                                            )}
                                        </Menu>
                                    </div>
                                }
                            />
                        }
                    >
                        <div style={{ padding: '1.5rem' }}>
                            <Text style={{ color: 'var(--sapContent_LabelColor)', marginBottom: '1rem', display: 'block' }}>
                                {t('welcomeMessage')}
                            </Text>
                            <Button design="Emphasized" onClick={() => router.visit('/catalog/products')}>
                                {t('manageProducts')}
                            </Button>
                        </div>
                    </Card>
                )}

                {/* Recent Activity */}
                {canViewActivity && (
                    <div className={styles.tableBlock} style={{ marginTop: '1.5rem' }}>
                        <SmartTable<RecentActivity>
                            tableId="dashboard-recent-activity"
                            title={t('recentActivity')}
                            fill={false}
                            widthModes={false}
                            footer={<Label>{t('operations')}</Label>}
                            export={{ onExport: handleExportActivity, formats: ['csv'], tooltip: t('exportActivity') }}
                            actions={
                                <Button design="Transparent" endIcon="navigation-right-arrow" onClick={() => router.visit('/system/activity-logs')}>
                                    {t('viewAll')}
                                </Button>
                            }
                            columns={[
                                { key: 'id', header: t('id'), ...activityHeader('id'), width: '5rem', render: (activity) => `#${activity.id}` },
                                {
                                    key: 'user',
                                    header: t('user'),
                                    ...activityHeader('user'),
                                    render: (activity) => <span style={{ fontWeight: 600 }}>{activity.user}</span>,
                                },
                                {
                                    key: 'event',
                                    header: t('event'),
                                    ...activityHeader('event'),
                                    priority: 'high',
                                    render: (activity) => {
                                        const eventTone: FioriTone =
                                            activity.event === 'created'
                                                ? 'success'
                                                : activity.event === 'updated'
                                                  ? 'information'
                                                  : activity.event === 'deleted'
                                                    ? 'error'
                                                    : 'neutral';
                                        return (
                                            <FioriStatus
                                                label={t(activity.event, { defaultValue: activity.event.toUpperCase() }).toUpperCase()}
                                                tone={eventTone}
                                            />
                                        );
                                    },
                                },
                                {
                                    key: 'resource',
                                    header: t('targetResource'),
                                    ...activityHeader('resource'),
                                    priority: 'medium',
                                    render: (activity) => <span className={styles.secondary}>{activity.auditable_type || '-'}</span>,
                                },
                                {
                                    key: 'targetId',
                                    header: t('targetId'),
                                    ...activityHeader('targetId'),
                                    priority: 'low',
                                    render: (activity) => activity.auditable_id || '-',
                                },
                                {
                                    key: 'time',
                                    header: t('time'),
                                    ...activityHeader('time'),
                                    priority: 'medium',
                                    render: (activity) => <span className={styles.secondary}>{new Date(activity.created_at).toLocaleString()}</span>,
                                },
                            ]}
                            rows={activityTable.rows}
                            getRowKey={(activity) => activity.id}
                            emptyMessage={t('noActivities')}
                        />
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
