import { FioriField, FioriMessageStrip } from '@/components/fiori-form';
import { useFioriConfirm } from '@/components/fiori-message-box';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useClientTable } from '@/components/list-report/use-client-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/copy.js';
import '@ui5/webcomponents-icons/dist/disconnected.js';
import '@ui5/webcomponents-icons/dist/refresh.js';
import '@ui5/webcomponents-icons/dist/save.js';
import { Button, Input, ObjectStatus, Tag, Title } from '@ui5/webcomponents-react';
import { useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { MasterListPage } from '../master-crud';
// same layout as the Shopee Access Token page
import styles from './shopee.module.css';

interface AppInfo {
    id: number;
    app_key: string;
    service_id: string;
    updated_at: string | null;
}

interface TokenRow {
    id: number;
    shop_id: string;
    shop_name: string | null;
    region: string | null;
    shops: { id: string; name: string | null; region: string | null; linked_shop: string | null }[];
    status: 'active' | 'refresh_failed' | 'expired';
    access_token_expires_at: string | null;
    refresh_token_expires_at: string | null;
    last_refreshed_at: string | null;
    last_error: string | null;
    connected_by: string | null;
}

interface Props {
    app: AppInfo | null;
    tokens: TokenRow[];
    callbackUrl: string;
    canManage: boolean;
}

const BASE = '/catalog/marketplace-connections/tiktok';

function formatDateTime(iso: string | null, locale: string): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString(locale, { dateStyle: 'medium', timeStyle: 'short' });
}

/** App Key / App Secret / Service ID of the Partner Center app + "Connect shop". */
function AppCard({ app, canManage }: { app: AppInfo | null; canManage: boolean }) {
    const { t } = useTranslation('catalog');
    const { data, setData, put, processing, errors, reset } = useForm({
        app_key: app?.app_key ?? '',
        app_secret: '',
        service_id: app?.service_id ?? '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        put(`${BASE}/app`, { preserveScroll: true, onSuccess: () => reset('app_secret') });
    };

    return (
        <form className={styles.card} onSubmit={submit}>
            <div className={styles.cardHeader}>
                <Title level="H5" size="H5">
                    {t('tiktokTokenAppTitle')}
                </Title>
                <Tag design={app ? 'Positive' : 'Neutral'} hideStateIcon>
                    {app ? t('shopeeTokenAppSaved') : t('shopeeTokenAppNotSet')}
                </Tag>
            </div>

            <FioriField
                label="App Key"
                htmlFor="tiktok-app-key"
                labelWidth={120}
                fullWidth
                required
                message={errors.app_key}
                valueState={errors.app_key ? 'error' : 'none'}
            >
                <Input
                    id="tiktok-app-key"
                    className={styles.fullWidth}
                    value={data.app_key}
                    disabled={!canManage}
                    onInput={(e) => setData('app_key', e.target.value ?? '')}
                />
            </FioriField>
            <FioriField
                label="App Secret"
                htmlFor="tiktok-app-secret"
                labelWidth={120}
                fullWidth
                required={!app}
                hint={app ? t('shopeeTokenKeyKeepHint') : undefined}
                message={errors.app_secret}
                valueState={errors.app_secret ? 'error' : 'none'}
            >
                <Input
                    id="tiktok-app-secret"
                    className={styles.fullWidth}
                    type="Password"
                    value={data.app_secret}
                    placeholder={app ? '••••••••' : undefined}
                    disabled={!canManage}
                    onInput={(e) => setData('app_secret', e.target.value ?? '')}
                />
            </FioriField>
            <FioriField
                label="Service ID"
                htmlFor="tiktok-service-id"
                labelWidth={120}
                fullWidth
                required
                hint={t('tiktokTokenServiceIdHint')}
                message={errors.service_id}
                valueState={errors.service_id ? 'error' : 'none'}
            >
                <Input
                    id="tiktok-service-id"
                    className={styles.fullWidth}
                    value={data.service_id}
                    disabled={!canManage}
                    onInput={(e) => setData('service_id', e.target.value ?? '')}
                />
            </FioriField>

            {canManage && (
                <div className={styles.cardActions}>
                    <Button icon="save" type="Submit" disabled={processing} loading={processing} loadingDelay={0}>
                        {t('save')}
                    </Button>
                    <Button
                        design="Emphasized"
                        icon="chain-link"
                        disabled={!app || !app.service_id}
                        // full-page navigation: the server redirects on to TikTok Shop's authorisation page
                        onClick={() => {
                            window.location.href = `${BASE}/connect`;
                        }}
                    >
                        {t('shopeeTokenConnectShop')}
                    </Button>
                </div>
            )}
        </form>
    );
}

export default function TikTokConnections({ app, tokens, callbackUrl, canManage }: Props) {
    const { t, i18n } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const { confirm, confirmElement } = useFioriConfirm();
    const [busyId, setBusyId] = useState<number | null>(null);
    const [copied, setCopied] = useState(false);
    const locale = i18n.language;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('marketplaceSettings'), href: '/catalog/marketplace-settings' },
        { title: tNav('tiktokAccessToken'), href: BASE },
    ];

    const refresh = (row: TokenRow) => {
        setBusyId(row.id);
        router.post(`${BASE}/tokens/${row.id}/refresh`, {}, { preserveScroll: true, onFinish: () => setBusyId(null) });
    };

    const disconnect = async (row: TokenRow) => {
        const ok = await confirm({
            title: t('shopeeTokenDisconnectTitle'),
            message: t('tiktokTokenDisconnectMessage', { shop: row.shop_name ?? row.shop_id }),
            severity: 'warning',
            destructive: true,
            confirmLabel: t('shopeeTokenDisconnect'),
        });
        if (!ok) return;
        router.delete(`${BASE}/tokens/${row.id}`, { preserveScroll: true });
    };

    const copyCallback = async () => {
        try {
            await navigator.clipboard.writeText(callbackUrl);
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        } catch {
            // clipboard blocked — the URL is visible to copy by hand
        }
    };

    const statusOf = (row: TokenRow) => {
        if (row.status === 'expired') return <ObjectStatus state="Negative">{t('shopeeTokenStatusExpired')}</ObjectStatus>;
        if (row.status === 'refresh_failed') return <ObjectStatus state="Critical">{t('shopeeTokenStatusRefreshFailed')}</ObjectStatus>;
        return <ObjectStatus state="Positive">{t('shopeeTokenStatusActive')}</ObjectStatus>;
    };

    // the column header sort and filters
    const table = useClientTable(tokens, {
        shop: { type: 'text', value: (row) => [row.shop_name, row.shop_id, ...row.shops.flatMap((shop) => [shop.name, shop.linked_shop])] },
        status: {
            type: 'option',
            options: [
                { value: 'active', label: t('shopeeTokenStatusActive') },
                { value: 'refresh_failed', label: t('shopeeTokenStatusRefreshFailed') },
                { value: 'expired', label: t('shopeeTokenStatusExpired') },
            ],
        },
        access: { type: 'date', value: (row) => row.access_token_expires_at },
        refreshExp: { type: 'date', value: (row) => row.refresh_token_expires_at },
        last: { type: 'date', value: (row) => row.last_refreshed_at },
    });
    const header = (key: string) => ({ sort: table.sortFor(key), filter: table.filterFor(key) });

    const columns: SmartTableColumn<TokenRow>[] = [
        {
            key: 'shop',
            ...header('shop'),
            header: t('tiktokTokenSeller'),
            render: (row) => (
                <div className={`${styles.shopCell} ${styles.tableShopCell}`}>
                    <span className={styles.shopName}>
                        {row.shop_name ?? '—'}
                        {row.region ? ` · ${row.region}` : ''}
                    </span>
                    {row.shops.map((shop) => (
                        <span key={shop.id} className={styles.muted}>
                            {shop.name ?? '—'} (ID {shop.id}
                            {shop.region ? ` · ${shop.region}` : ''}) —{' '}
                            {shop.linked_shop ? t('lazadaTokenLinkedShop', { shop: shop.linked_shop }) : t('tiktokTokenNotLinked')}
                        </span>
                    ))}
                </div>
            ),
        },
        {
            key: 'status',
            ...header('status'),
            header: t('shopeeTokenStatus'),
            render: (row) => (
                <div className={styles.shopCell}>
                    {statusOf(row)}
                    {row.last_error && row.status !== 'active' && <span className={styles.error}>{row.last_error}</span>}
                </div>
            ),
        },
        {
            key: 'access',
            ...header('access'),
            header: t('shopeeTokenAccessExpires'),
            render: (row) => formatDateTime(row.access_token_expires_at, locale),
            priority: 'medium',
        },
        {
            key: 'refreshExp',
            ...header('refreshExp'),
            header: t('lazadaTokenAuthExpires'),
            render: (row) => formatDateTime(row.refresh_token_expires_at, locale),
            priority: 'medium',
        },
        {
            key: 'last',
            ...header('last'),
            header: t('shopeeTokenLastRefreshed'),
            render: (row) => formatDateTime(row.last_refreshed_at, locale),
            priority: 'low',
        },
        ...(canManage
            ? [
                  {
                      key: 'actions',
                      header: '',
                      align: 'right' as const,
                      render: (row: TokenRow) => (
                          <div className={styles.rowActions}>
                              <Button
                                  design="Transparent"
                                  icon="refresh"
                                  tooltip={t('shopeeTokenRefreshNow')}
                                  accessibleName={t('shopeeTokenRefreshNow')}
                                  disabled={busyId === row.id}
                                  onClick={() => refresh(row)}
                              />
                              <Button
                                  design="Transparent"
                                  icon="disconnected"
                                  tooltip={t('shopeeTokenDisconnect')}
                                  accessibleName={t('shopeeTokenDisconnect')}
                                  onClick={() => disconnect(row)}
                              />
                          </div>
                      ),
                  },
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('tiktokAccessToken')} />
            <MasterListPage title={tNav('tiktokAccessToken')} intro={t('tiktokTokenIntro')}>
                <FioriMessageStrip severity="information">
                    <div className={styles.callback}>
                        <span>{t('tiktokTokenCallbackHint')}</span>
                        <code className={styles.code}>{callbackUrl}</code>
                        <Button design="Transparent" icon="copy" onClick={copyCallback}>
                            {copied ? t('shopeeTokenCopied') : t('shopeeTokenCopy')}
                        </Button>
                    </div>
                </FioriMessageStrip>

                <div className={styles.appGrid}>
                    <AppCard app={app} canManage={canManage} />
                </div>

                <SmartTable
                    tableId="tiktok-tokens"
                    title={t('shopeeTokenShops')}
                    columns={columns}
                    rows={table.rows}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('shopeeTokenNoShops')}
                    fill={false}
                    // the shop cell is three lines (name / ID / linked shop) — taller than the default 48px row
                    rowHeight={64}
                    footer={<span className={styles.muted}>{t('lazadaTokenAutoRefreshNote')}</span>}
                />
            </MasterListPage>
            {confirmElement}
        </AppLayout>
    );
}
