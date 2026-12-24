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
import styles from './shopee.module.css';

type Environment = 'test' | 'live';

interface AppInfo {
    id: number;
    partner_id: string;
    has_key: boolean;
    updated_at: string | null;
}

interface TokenRow {
    id: number;
    environment: Environment | null;
    shop_id: string;
    shop_name: string | null;
    region: string | null;
    status: 'active' | 'refresh_failed' | 'expired';
    access_token_expires_at: string | null;
    refresh_token_expires_at: string | null;
    authorization_expires_at: string | null;
    last_refreshed_at: string | null;
    last_error: string | null;
    connected_by: string | null;
    linked_shop: string | null;
}

interface Props {
    apps: Record<Environment, AppInfo | null>;
    tokens: TokenRow[];
    callbackUrl: string;
    canManage: boolean;
}

const ENVIRONMENTS: Environment[] = ['live', 'test'];

function formatDateTime(iso: string | null, locale: string): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString(locale, { dateStyle: 'medium', timeStyle: 'short' });
}

/** partner_id / partner_key of one environment + "Connect shop". */
function AppCard({ environment, app, canManage }: { environment: Environment; app: AppInfo | null; canManage: boolean }) {
    const { t } = useTranslation('catalog');
    const { data, setData, put, processing, errors, reset } = useForm({ partner_id: app?.partner_id ?? '', partner_key: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        put(`/catalog/marketplace-connections/shopee/apps/${environment}`, {
            preserveScroll: true,
            onSuccess: () => reset('partner_key'),
        });
    };

    return (
        <form className={styles.card} onSubmit={submit}>
            <div className={styles.cardHeader}>
                <Title level="H5" size="H5">
                    {t(environment === 'live' ? 'shopeeTokenEnvLive' : 'shopeeTokenEnvTest')}
                </Title>
                <Tag design={app ? 'Positive' : 'Neutral'} hideStateIcon>
                    {app ? t('shopeeTokenAppSaved') : t('shopeeTokenAppNotSet')}
                </Tag>
            </div>

            <FioriField
                label="Partner ID"
                htmlFor={`shopee-partner-id-${environment}`}
                labelWidth={120}
                fullWidth
                required
                message={errors.partner_id}
                valueState={errors.partner_id ? 'error' : 'none'}
            >
                <Input
                    id={`shopee-partner-id-${environment}`}
                    className={styles.fullWidth}
                    value={data.partner_id}
                    disabled={!canManage}
                    onInput={(e) => setData('partner_id', e.target.value ?? '')}
                />
            </FioriField>
            <FioriField
                label="Partner Key"
                htmlFor={`shopee-partner-key-${environment}`}
                labelWidth={120}
                fullWidth
                required={!app}
                hint={app ? t('shopeeTokenKeyKeepHint') : undefined}
                message={errors.partner_key}
                valueState={errors.partner_key ? 'error' : 'none'}
            >
                <Input
                    id={`shopee-partner-key-${environment}`}
                    className={styles.fullWidth}
                    type="Password"
                    value={data.partner_key}
                    placeholder={app ? '••••••••' : undefined}
                    disabled={!canManage}
                    onInput={(e) => setData('partner_key', e.target.value ?? '')}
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
                        disabled={!app}
                        // full-page navigation: the server redirects on to Shopee's authorisation page
                        onClick={() => {
                            window.location.href = `/catalog/marketplace-connections/shopee/connect/${environment}`;
                        }}
                    >
                        {t('shopeeTokenConnectShop')}
                    </Button>
                </div>
            )}
        </form>
    );
}

export default function ShopeeConnections({ apps, tokens, callbackUrl, canManage }: Props) {
    const { t, i18n } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const { confirm, confirmElement } = useFioriConfirm();
    const [busyId, setBusyId] = useState<number | null>(null);
    const [copied, setCopied] = useState(false);
    const locale = i18n.language;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('marketplaceSettings'), href: '/catalog/marketplace-settings' },
        { title: tNav('shopeeAccessToken'), href: '/catalog/marketplace-connections/shopee' },
    ];

    const refresh = (row: TokenRow) => {
        setBusyId(row.id);
        router.post(
            `/catalog/marketplace-connections/shopee/tokens/${row.id}/refresh`,
            {},
            { preserveScroll: true, onFinish: () => setBusyId(null) },
        );
    };

    const disconnect = async (row: TokenRow) => {
        const ok = await confirm({
            title: t('shopeeTokenDisconnectTitle'),
            message: t('shopeeTokenDisconnectMessage', { shop: row.shop_name ?? row.shop_id }),
            severity: 'warning',
            destructive: true,
            confirmLabel: t('shopeeTokenDisconnect'),
        });
        if (!ok) return;
        router.delete(`/catalog/marketplace-connections/shopee/tokens/${row.id}`, { preserveScroll: true });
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
        shop: { type: 'text', value: (row) => [row.shop_name, row.shop_id, row.region, row.linked_shop] },
        env: {
            type: 'option',
            value: (row) => (row.environment === 'live' ? 'live' : 'test'),
            options: [
                { value: 'live', label: 'Live' },
                { value: 'test', label: 'Test' },
            ],
        },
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
        auth: { type: 'date', value: (row) => row.authorization_expires_at },
        last: { type: 'date', value: (row) => row.last_refreshed_at },
    });
    const header = (key: string) => ({ sort: table.sortFor(key), filter: table.filterFor(key) });

    const columns: SmartTableColumn<TokenRow>[] = [
        {
            key: 'shop',
            ...header('shop'),
            header: t('shopeeTokenShop'),
            render: (row) => (
                <div className={`${styles.shopCell} ${styles.tableShopCell}`}>
                    <span className={styles.shopName}>{row.shop_name ?? '—'}</span>
                    <span className={styles.muted}>
                        ID {row.shop_id}
                        {row.region ? ` · ${row.region}` : ''}
                    </span>
                    <span className={styles.muted}>
                        {row.linked_shop ? t('lazadaTokenLinkedShop', { shop: row.linked_shop }) : t('tiktokTokenNotLinked')}
                    </span>
                </div>
            ),
        },
        {
            key: 'env',
            ...header('env'),
            header: t('shopeeTokenEnvironment'),
            render: (row) => (
                <Tag design={row.environment === 'live' ? 'Information' : 'Set2'} hideStateIcon>
                    {row.environment === 'live' ? 'Live' : 'Test'}
                </Tag>
            ),
            priority: 'medium',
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
            header: t('shopeeTokenRefreshExpires'),
            render: (row) => formatDateTime(row.refresh_token_expires_at, locale),
            priority: 'low',
        },
        {
            key: 'auth',
            ...header('auth'),
            header: t('shopeeTokenAuthExpires'),
            render: (row) => formatDateTime(row.authorization_expires_at, locale),
            priority: 'low',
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
            <Head title={tNav('shopeeAccessToken')} />
            <MasterListPage title={tNav('shopeeAccessToken')} intro={t('shopeeTokenIntro')}>
                <FioriMessageStrip severity="information">
                    <div className={styles.callback}>
                        <span>{t('shopeeTokenCallbackHint')}</span>
                        <code className={styles.code}>{callbackUrl}</code>
                        <Button design="Transparent" icon="copy" onClick={copyCallback}>
                            {copied ? t('shopeeTokenCopied') : t('shopeeTokenCopy')}
                        </Button>
                    </div>
                </FioriMessageStrip>

                <div className={styles.appGrid}>
                    {ENVIRONMENTS.map((env) => (
                        <AppCard key={env} environment={env} app={apps[env]} canManage={canManage} />
                    ))}
                </div>

                <SmartTable
                    tableId="shopee-tokens"
                    title={t('shopeeTokenShops')}
                    columns={columns}
                    rows={table.rows}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('shopeeTokenNoShops')}
                    fill={false}
                    // the shop cell is three lines (name / ID / linked shop) — taller than the default 48px row
                    rowHeight={64}
                    footer={<span className={styles.muted}>{t('shopeeTokenAutoRefreshNote')}</span>}
                />
            </MasterListPage>
            {confirmElement}
        </AppLayout>
    );
}
