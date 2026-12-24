import { FioriField, FioriMessageStrip } from '@/components/fiori-form';
import { useFioriConfirm } from '@/components/fiori-message-box';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useClientTable } from '@/components/list-report/use-client-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/copy.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/favorite.js';
import '@ui5/webcomponents-icons/dist/stethoscope.js';
import { Bar, Button, Dialog, Input, ObjectStatus, Option, Select, Tag, Title } from '@ui5/webcomponents-react';
import { useEffect, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { MasterListPage } from '../master-crud';
// same layout as the marketplace Access Token pages
import styles from './shopee.module.css';

interface LastTest {
    at: string;
    api_ok: boolean;
    api_message: string | null;
    wp_ok: boolean | null;
    wp_message: string | null;
}

interface SiteRow {
    id: number;
    name: string;
    url: string;
    is_primary: boolean;
    consumer_key_masked: string | null;
    has_secret: boolean;
    wp_username: string;
    has_wp_app_password: boolean;
    key_permissions: string | null;
    connected_at: string | null;
    last_test: LastTest | null;
    shops_count: number;
}

interface ShopRow {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
    woocommerce_site_id: number | null;
    listings_total: number;
    listings_active: number;
    last_synced_at: string | null;
}

interface Props {
    sites: SiteRow[];
    shops: ShopRow[];
    envFallback: string | null;
    callbackUrl: string;
    canManage: boolean;
}

const BASE = '/catalog/marketplace-connections/woocommerce';

function formatDateTime(iso: string | null, locale: string): string {
    if (!iso) return '—';
    return new Date(iso).toLocaleString(locale, { dateStyle: 'medium', timeStyle: 'short' });
}

/** Add / edit one site: URL, REST API key and the WordPress media login. Blank key + secret keep the stored ones. */
function SiteDialog({ site, open, onClose }: { site: SiteRow | null; open: boolean; onClose: () => void }) {
    const { t } = useTranslation('catalog');
    const { data, setData, post, put, processing, errors, reset, clearErrors } = useForm({
        name: '',
        url: '',
        consumer_key: '',
        consumer_secret: '',
        wp_username: '',
        wp_app_password: '',
    });

    useEffect(() => {
        if (!open) return;
        clearErrors();
        setData({
            name: site?.name ?? '',
            url: site?.url ?? '',
            consumer_key: '',
            consumer_secret: '',
            wp_username: site?.wp_username ?? '',
            wp_app_password: '',
        });
        // eslint-disable-next-line react-hooks/exhaustive-deps -- reset the form each time the dialog opens
    }, [open, site]);

    const submit = () => {
        const options = {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                onClose();
            },
        };
        if (site) put(`${BASE}/sites/${site.id}`, options);
        else post(`${BASE}/sites`, options);
    };

    const field = (
        name: keyof typeof data,
        label: string,
        opts: { password?: boolean; placeholder?: string; hint?: string; required?: boolean } = {},
    ) => (
        <FioriField
            label={label}
            htmlFor={`woo-site-${name}`}
            labelWidth={140}
            fullWidth
            required={opts.required}
            hint={opts.hint}
            message={errors[name]}
            valueState={errors[name] ? 'error' : 'none'}
        >
            <Input
                id={`woo-site-${name}`}
                className={styles.fullWidth}
                type={opts.password ? 'Password' : 'Text'}
                value={data[name]}
                placeholder={opts.placeholder}
                onInput={(e) => setData(name, e.target.value ?? '')}
            />
        </FioriField>
    );

    return (
        <Dialog
            open={open}
            onClose={onClose}
            style={{ width: 'min(40rem, 96vw)' }}
            header={<Bar startContent={<Title level="H5">{site ? t('wooSiteEdit') : t('wooSiteAdd')}</Title>} />}
            footer={
                <Bar
                    endContent={
                        <>
                            <Button design="Emphasized" disabled={processing} loading={processing} loadingDelay={0} onClick={submit}>
                                {t('save')}
                            </Button>
                            <Button design="Transparent" onClick={onClose}>
                                {t('cancel')}
                            </Button>
                        </>
                    }
                />
            }
        >
            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
                {field('name', t('wooSiteName'), { placeholder: 'pumpkin.co.th', required: true })}
                {field('url', t('wooConnStoreUrl'), { placeholder: 'https://shop.example.com', required: true })}
                {field('consumer_key', 'Consumer Key', {
                    placeholder: site?.consumer_key_masked ?? 'ck_…',
                    hint: site?.has_secret ? t('wooConnKeyHint') : t('wooSiteKeyHint'),
                    required: !site,
                })}
                {field('consumer_secret', 'Consumer Secret', {
                    password: true,
                    placeholder: site?.has_secret ? '••••••••' : 'cs_…',
                    required: !site,
                })}
                {field('wp_username', t('wooConnWpUser'), { hint: t('wooConnWpHint') })}
                {field('wp_app_password', t('wooConnWpPassword'), {
                    password: true,
                    placeholder: site?.has_wp_app_password ? '••••••••' : undefined,
                    hint: site?.has_wp_app_password ? t('shopeeTokenKeyKeepHint') : undefined,
                })}
            </div>
        </Dialog>
    );
}

export default function WooCommerceConnection({ sites, shops, envFallback, callbackUrl, canManage }: Props) {
    const { t, i18n } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const { confirm, confirmElement } = useFioriConfirm();
    const [copied, setCopied] = useState(false);
    const [dialog, setDialog] = useState<{ site: SiteRow | null } | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const locale = i18n.language;
    const numberFmt = new Intl.NumberFormat(locale);
    const siteById = new Map(sites.map((s) => [s.id, s]));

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

    const run = (key: string, method: 'post' | 'delete' | 'put', url: string, data: Record<string, string | number | null> = {}) => {
        setBusy(key);
        const options = { preserveScroll: true, onFinish: () => setBusy(null) };
        if (method === 'delete') router.delete(url, options);
        else router[method](url, data, options);
    };

    const makePrimary = async (site: SiteRow) => {
        const ok = await confirm({
            title: t('wooSiteMakePrimary'),
            message: t('wooSiteMakePrimaryMessage', { site: site.name }),
            severity: 'warning',
            confirmLabel: t('wooSiteMakePrimary'),
        });
        if (ok) run(`primary-${site.id}`, 'post', `${BASE}/sites/${site.id}/primary`);
    };

    const remove = async (site: SiteRow) => {
        const ok = await confirm({
            title: t('wooSiteDelete'),
            message: t('wooSiteDeleteMessage', { site: site.name }),
            severity: 'warning',
            destructive: true,
            confirmLabel: t('delete'),
        });
        if (ok) run(`delete-${site.id}`, 'delete', `${BASE}/sites/${site.id}`);
    };

    const status = (ok: boolean | null | undefined, message?: string | null): ReactNode =>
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

    // the column header sort and filters of each table
    const siteTable = useClientTable(sites, {
        site: { type: 'text', value: (row) => [row.name, row.url] },
        key: { type: 'text', value: (row) => row.consumer_key_masked },
        media: { type: 'boolean', value: (row) => Boolean(row.wp_username && row.has_wp_app_password) },
        test: { type: 'date', value: (row) => row.last_test?.at },
    });
    const shopTable = useClientTable(shops, {
        shop: { type: 'text', value: (row) => [row.name, row.code] },
        site: {
            type: 'option',
            value: (row) => row.woocommerce_site_id,
            options: sites.map((site) => ({ value: String(site.id), label: `${site.name} — ${site.url}` })),
        },
        listings: { type: 'text', value: (row) => row.listings_total },
        synced: { type: 'date', value: (row) => row.last_synced_at },
        status: { type: 'boolean', value: (row) => row.is_active },
    });
    const siteHeader = (key: string) => ({ sort: siteTable.sortFor(key), filter: siteTable.filterFor(key) });
    const shopHeader = (key: string, filter = true) => ({ sort: shopTable.sortFor(key), filter: filter ? shopTable.filterFor(key) : undefined });

    const siteColumns: SmartTableColumn<SiteRow>[] = [
        {
            key: 'site',
            ...siteHeader('site'),
            header: t('wooConnSite'),
            render: (row) => (
                <div className={`${styles.shopCell} ${styles.tableShopCell}`}>
                    <span className={styles.shopName}>
                        {row.name}{' '}
                        {row.is_primary && (
                            <Tag design="Information" hideStateIcon>
                                {t('wooSitePrimary')}
                            </Tag>
                        )}
                    </span>
                    <a href={row.url} target="_blank" rel="noopener noreferrer">
                        {row.url}
                    </a>
                    <span className={styles.muted}>{t('wooSiteShopsCount', { count: row.shops_count })}</span>
                </div>
            ),
        },
        {
            key: 'key',
            ...siteHeader('key'),
            header: t('wooConnApiKey'),
            render: (row) => (
                <div className={styles.shopCell}>
                    <span>{row.consumer_key_masked ?? '—'}</span>
                    <span className={styles.muted}>
                        {[row.key_permissions, row.connected_at && `${t('wooConnGeneratedAt')} ${formatDateTime(row.connected_at, locale)}`]
                            .filter(Boolean)
                            .join(' · ')}
                    </span>
                </div>
            ),
            priority: 'medium',
        },
        {
            key: 'media',
            ...siteHeader('media'),
            header: t('wooConnMediaLogin'),
            render: (row) => (
                <ObjectStatus state={row.wp_username && row.has_wp_app_password ? 'Positive' : 'Critical'}>
                    {row.wp_username && row.has_wp_app_password ? row.wp_username : t('wooConnNotSet')}
                </ObjectStatus>
            ),
            priority: 'medium',
        },
        {
            key: 'test',
            ...siteHeader('test'),
            header: t('wooConnLastTest'),
            render: (row) =>
                row.last_test ? (
                    <div className={styles.shopCell}>
                        <span className={styles.muted}>{formatDateTime(row.last_test.at, locale)}</span>
                        <span>REST API: {status(row.last_test.api_ok, row.last_test.api_message)}</span>
                        <span>
                            {t('wooConnMediaLogin')}: {status(row.last_test.wp_ok, row.last_test.wp_message)}
                        </span>
                    </div>
                ) : (
                    <span className={styles.muted}>{t('wooSiteNotTested')}</span>
                ),
        },
        ...(canManage
            ? [
                  {
                      key: 'actions',
                      header: '',
                      align: 'right' as const,
                      render: (row: SiteRow) => (
                          <div className={styles.rowActions}>
                              <Button
                                  design="Transparent"
                                  icon="stethoscope"
                                  tooltip={t('wooConnTest')}
                                  accessibleName={t('wooConnTest')}
                                  disabled={busy === `test-${row.id}`}
                                  onClick={() => run(`test-${row.id}`, 'post', `${BASE}/sites/${row.id}/test`)}
                              />
                              <Button
                                  design="Transparent"
                                  icon="chain-link"
                                  tooltip={t('wooConnGenerateKey')}
                                  accessibleName={t('wooConnGenerateKey')}
                                  // full-page navigation: the server redirects on to the store's key-generation page
                                  onClick={() => {
                                      window.location.href = `${BASE}/sites/${row.id}/connect`;
                                  }}
                              />
                              <Button
                                  design="Transparent"
                                  icon="edit"
                                  tooltip={t('wooSiteEdit')}
                                  accessibleName={t('wooSiteEdit')}
                                  onClick={() => setDialog({ site: row })}
                              />
                              {!row.is_primary && (
                                  <Button
                                      design="Transparent"
                                      icon="favorite"
                                      tooltip={t('wooSiteMakePrimary')}
                                      accessibleName={t('wooSiteMakePrimary')}
                                      onClick={() => makePrimary(row)}
                                  />
                              )}
                              <Button
                                  design="Transparent"
                                  icon="delete"
                                  tooltip={t('wooSiteDelete')}
                                  accessibleName={t('wooSiteDelete')}
                                  disabled={row.shops_count > 0}
                                  onClick={() => remove(row)}
                              />
                          </div>
                      ),
                  },
              ]
            : []),
    ];

    const shopColumns: SmartTableColumn<ShopRow>[] = [
        {
            key: 'shop',
            ...shopHeader('shop'),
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
            ...shopHeader('site'),
            header: t('wooConnSite'),
            render: (row) => {
                const site = row.woocommerce_site_id ? siteById.get(row.woocommerce_site_id) : undefined;
                if (!canManage) {
                    return site ? site.url : <ObjectStatus state="Critical">{t('wooConnShopNoSite')}</ObjectStatus>;
                }
                return (
                    <Select
                        accessibleName={t('wooConnSite')}
                        valueState={site ? 'None' : 'Critical'}
                        disabled={busy === `shop-${row.id}`}
                        onChange={(e) => {
                            const value = (e.detail.selectedOption as HTMLElement | null)?.dataset.value ?? '';
                            run(`shop-${row.id}`, 'put', `${BASE}/shops/${row.id}/site`, {
                                woocommerce_site_id: value === '' ? null : Number(value),
                            });
                        }}
                    >
                        <Option data-value="" selected={!site}>
                            {t('wooConnShopNoSite')}
                        </Option>
                        {sites.map((s) => (
                            <Option key={s.id} data-value={String(s.id)} selected={s.id === site?.id}>
                                {`${s.name} — ${s.url}`}
                            </Option>
                        ))}
                    </Select>
                );
            },
        },
        {
            key: 'listings',
            ...shopHeader('listings', false),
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
            ...shopHeader('synced'),
            header: t('wooConnLastSynced'),
            render: (row) => (row.last_synced_at ? formatDateTime(row.last_synced_at, locale) : t('wooConnNeverSynced')),
            priority: 'medium',
        },
        {
            key: 'status',
            header: t('wooConnShopStatus'),
            ...shopHeader('status'),
            render: (row) => (
                <ObjectStatus state={row.is_active ? 'Positive' : 'None'}>
                    {row.is_active ? t('wooConnShopActive') : t('wooConnShopInactive')}
                </ObjectStatus>
            ),
            priority: 'low',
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
                {envFallback && <FioriMessageStrip severity="warning">{t('wooSiteEnvFallback', { url: envFallback })}</FioriMessageStrip>}

                <SmartTable
                    tableId="woocommerce-sites"
                    title={t('wooSitesTitle')}
                    columns={siteColumns}
                    rows={siteTable.rows}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('wooSiteNoSites')}
                    fill={false}
                    rowHeight={88}
                    actions={
                        canManage && (
                            <Button icon="add" design="Transparent" onClick={() => setDialog({ site: null })}>
                                {t('wooSiteAdd')}
                            </Button>
                        )
                    }
                    footer={<span className={styles.muted}>{t('wooSitePrimaryHint')}</span>}
                />

                <SmartTable
                    tableId="woocommerce-shops"
                    title={t('wooConnShops')}
                    columns={shopColumns}
                    rows={shopTable.rows}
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
            <SiteDialog site={dialog?.site ?? null} open={dialog !== null} onClose={() => setDialog(null)} />
            {confirmElement}
        </AppLayout>
    );
}
