import { FioriField, FioriMessageStrip } from '@/components/fiori-form';
import { type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { SmartTable } from '@/components/list-report/smart-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/copy.js';
import '@ui5/webcomponents-icons/dist/save.js';
import '@ui5/webcomponents-icons/dist/stethoscope.js';
import { Button, Input, ObjectStatus, Tag, Title } from '@ui5/webcomponents-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { MasterListPage } from '../master-crud';
// same layout as the marketplace Access Token pages
import styles from './shopee.module.css';

interface AppInfo {
    url: string;
    consumer_key_masked: string | null;
    has_secret: boolean;
    wp_username: string;
    has_wp_app_password: boolean;
    key_permissions: string | null;
    connected_at: string | null;
    updated_at: string | null;
}

interface ActiveInfo {
    source: 'database' | 'env' | null;
    url: string | null;
    consumer_key_masked: string | null;
    has_wp_login: boolean;
}

interface LastTest {
    at: string;
    source: string;
    api_ok: boolean;
    api_message: string | null;
    wp_ok: boolean | null;
    wp_message: string | null;
}

interface ShopRow {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
    listings_total: number;
    listings_active: number;
    last_synced_at: string | null;
}

interface Props {
    shops: ShopRow[];
    app: AppInfo | null;
    active: ActiveInfo;
    lastTest: LastTest | null;
    callbackUrl: string;
    canManage: boolean;
}

const BASE = '/catalog/marketplace-connections/woocommerce';

function formatDateTime(iso: string | null, locale: string): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString(locale, { dateStyle: 'medium', timeStyle: 'short' });
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className={styles.shopCell}>
            <span className={styles.muted}>{label}</span>
            <span>{children}</span>
        </div>
    );
}

/** Store URL, REST API key and the WordPress media login + Generate key / Test. */
function SettingsCard({ app, canManage }: { app: AppInfo | null; canManage: boolean }) {
    const { t } = useTranslation('catalog');
    const [testing, setTesting] = useState(false);
    const { data, setData, put, processing, errors, reset } = useForm({
        url: app?.url ?? '',
        consumer_key: '',
        consumer_secret: '',
        wp_username: app?.wp_username ?? '',
        wp_app_password: '',
    });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        put(`${BASE}/app`, { preserveScroll: true, onSuccess: () => reset('consumer_key', 'consumer_secret', 'wp_app_password') });
    };

    const field = (
        name: keyof typeof data,
        label: string,
        opts: { password?: boolean; placeholder?: string; hint?: string; required?: boolean } = {},
    ) => (
        <FioriField
            label={label}
            htmlFor={`woo-${name}`}
            labelWidth={140}
            fullWidth
            required={opts.required}
            hint={opts.hint}
            message={errors[name]}
            valueState={errors[name] ? 'error' : 'none'}
        >
            <Input
                id={`woo-${name}`}
                className={styles.fullWidth}
                type={opts.password ? 'Password' : 'Text'}
                value={data[name]}
                placeholder={opts.placeholder}
                disabled={!canManage}
                onInput={(e) => setData(name, e.target.value ?? '')}
            />
        </FioriField>
    );

    return (
        <form className={styles.card} onSubmit={submit}>
            <div className={styles.cardHeader}>
                <Title level="H5" size="H5">
                    {t('wooConnSettings')}
                </Title>
                <Tag design={app ? 'Positive' : 'Neutral'} hideStateIcon>
                    {app ? t('shopeeTokenAppSaved') : t('shopeeTokenAppNotSet')}
                </Tag>
            </div>

            {field('url', t('wooConnStoreUrl'), { placeholder: 'https://shop.example.com', required: true })}
            {field('consumer_key', 'Consumer Key', {
                placeholder: app?.consumer_key_masked ?? 'ck_…',
                hint: app?.has_secret ? t('wooConnKeyHint') : undefined,
            })}
            {field('consumer_secret', 'Consumer Secret', { password: true, placeholder: app?.has_secret ? '••••••••' : 'cs_…' })}
            {field('wp_username', t('wooConnWpUser'), { hint: t('wooConnWpHint') })}
            {field('wp_app_password', t('wooConnWpPassword'), {
                password: true,
                placeholder: app?.has_wp_app_password ? '••••••••' : undefined,
                hint: app?.has_wp_app_password ? t('shopeeTokenKeyKeepHint') : undefined,
            })}

            {canManage && (
                <div className={styles.cardActions}>
                    <Button icon="save" type="Submit" disabled={processing} loading={processing} loadingDelay={0}>
                        {t('save')}
                    </Button>
                    <Button
                        icon="stethoscope"
                        disabled={testing}
                        loading={testing}
                        loadingDelay={0}
                        onClick={() => {
                            setTesting(true);
                            router.post(`${BASE}/test`, {}, { preserveScroll: true, onFinish: () => setTesting(false) });
                        }}
                    >
                        {t('wooConnTest')}
                    </Button>
                    <Button
                        design="Emphasized"
                        icon="chain-link"
                        disabled={!app?.url}
                        // full-page navigation: the server redirects on to the store's key-generation page
                        onClick={() => {
                            window.location.href = `${BASE}/connect`;
                        }}
                    >
                        {t('wooConnGenerateKey')}
                    </Button>
                </div>
            )}
        </form>
    );
}

export default function WooCommerceConnection({ app, active, lastTest, shops, callbackUrl, canManage }: Props) {
    const { t, i18n } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const [copied, setCopied] = useState(false);
    const locale = i18n.language;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('marketplaceSettings'), href: '/catalog/marketplace-settings' },
        { title: tNav('wooCommerceConnection'), href: BASE },
    ];

    const copyCallback = async () => {
        try {
            await navigator.clipboard.writeText(callbackUrl);
            setCopied(true);
            setTimeout(() => setCopied(false), 2000);
        } catch {
            // clipboard blocked — the URL is visible to copy by hand
        }
    };

    const okFailed = (ok: boolean | null | undefined, message?: string | null) =>
        ok == null ? (
            <ObjectStatus state="None">{t('wooConnNotSet')}</ObjectStatus>
        ) : ok ? (
            <ObjectStatus state="Positive">{t('wooConnOk')}</ObjectStatus>
        ) : (
            <span className={styles.shopCell}>
                <ObjectStatus state="Negative">{t('wooConnFailed')}</ObjectStatus>
                {message && <span className={styles.error}>{message}</span>}
            </span>
        );

    const numberFmt = new Intl.NumberFormat(locale);
    const siteUrl = active.url ?? app?.url ?? null;
    const shopColumns: FioriResponsiveColumn<ShopRow>[] = [
        {
            key: 'shop',
            header: t('shopeeTokenShop'),
            render: (row) => (
                <div className={`${styles.shopCell} ${styles.tableShopCell}`}>
                    <span className={styles.shopName}>{row.name}</span>
                    <span className={styles.muted}>{row.code}</span>
                </div>
            ),
        },
        {
            key: 'site',
            header: t('wooConnSite'),
            render: () =>
                siteUrl ? (
                    <a href={siteUrl} target="_blank" rel="noopener noreferrer">
                        {siteUrl}
                    </a>
                ) : (
                    '—'
                ),
        },
        {
            key: 'listings',
            header: t('wooConnListings'),
            align: 'right',
            render: (row) => (
                <div className={styles.shopCell}>
                    <span>{numberFmt.format(row.listings_total)}</span>
                    <span className={styles.muted}>{t('wooConnListingsActive', { count: numberFmt.format(row.listings_active) })}</span>
                </div>
            ),
            priority: 'medium',
        },
        {
            key: 'synced',
            header: t('wooConnLastSynced'),
            render: (row) => (row.last_synced_at ? formatDateTime(row.last_synced_at, locale) : t('wooConnNeverSynced')),
            priority: 'medium',
        },
        {
            key: 'status',
            header: t('wooConnShopStatus'),
            render: (row) => (
                <ObjectStatus state={row.is_active ? 'Positive' : 'None'}>
                    {row.is_active ? t('wooConnShopActive') : t('wooConnShopInactive')}
                </ObjectStatus>
            ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('wooCommerceConnection')} />
            <MasterListPage title={tNav('wooCommerceConnection')} intro={t('wooConnIntro')}>
                <FioriMessageStrip severity="information">
                    <div className={styles.callback}>
                        <span>{t('wooConnCallbackHint')}</span>
                        <code className={styles.code}>{callbackUrl}</code>
                        <Button design="Transparent" icon="copy" onClick={copyCallback}>
                            {copied ? t('shopeeTokenCopied') : t('shopeeTokenCopy')}
                        </Button>
                    </div>
                </FioriMessageStrip>

                <div className={styles.appGrid}>
                    <SettingsCard app={app} canManage={canManage} />

                    <div className={styles.card}>
                        <div className={styles.cardHeader}>
                            <Title level="H5" size="H5">
                                {t('wooConnStatus')}
                            </Title>
                            <Tag design={active.source === 'database' ? 'Positive' : active.source === 'env' ? 'Critical' : 'Negative'} hideStateIcon>
                                {active.source === 'database'
                                    ? t('wooConnSourceDb')
                                    : active.source === 'env'
                                      ? t('wooConnSourceEnv')
                                      : t('wooConnNotConfigured')}
                            </Tag>
                        </div>
                        <Row label={t('wooConnStoreUrl')}>{active.url ?? '—'}</Row>
                        <Row label={t('wooConnApiKey')}>{active.consumer_key_masked ?? '—'}</Row>
                        {app?.key_permissions && <Row label={t('wooConnPermissions')}>{app.key_permissions}</Row>}
                        {app?.connected_at && <Row label={t('wooConnGeneratedAt')}>{formatDateTime(app.connected_at, locale)}</Row>}
                        <Row label={t('wooConnMediaLogin')}>
                            <ObjectStatus state={active.has_wp_login ? 'Positive' : 'Critical'}>
                                {active.has_wp_login ? t('shopeeTokenAppSaved') : t('wooConnNotSet')}
                            </ObjectStatus>
                        </Row>
                        {lastTest && (
                            <>
                                <Row label={`${t('wooConnLastTest')} · ${formatDateTime(lastTest.at, locale)}`}>
                                    <span className={styles.shopCell}>
                                        <span>REST API (wc/v3): {okFailed(lastTest.api_ok, lastTest.api_message)}</span>
                                        <span>
                                            {t('wooConnMediaLogin')} (wp/v2): {okFailed(lastTest.wp_ok, lastTest.wp_message)}
                                        </span>
                                    </span>
                                </Row>
                            </>
                        )}
                    </div>
                </div>

                <SmartTable
                    tableId="woocommerce-shops"
                    title={t('wooConnShops')}
                    columns={shopColumns}
                    rows={shops}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('wooConnNoShops')}
                    fill={false}
                    rowHeight={56}
                    footer={
                        <span className={styles.muted}>
                            {t('wooConnShopsNote')} <Link href="/catalog/sales-platforms">{t('wooConnManageShops')}</Link>
                        </span>
                    }
                />
            </MasterListPage>
        </AppLayout>
    );
}
