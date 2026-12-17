import { FioriMessageStrip } from '@/components/fiori-form';
import { xsrfToken } from '@/lib/csrf';
import '@ui5/webcomponents-icons/dist/copy.js';
import '@ui5/webcomponents-icons/dist/download.js';
import '@ui5/webcomponents-icons/dist/paper-plane.js';
import '@ui5/webcomponents-icons/dist/refresh.js';
import { Bar, BusyIndicator, Button, Dialog, Label, SegmentedButton, SegmentedButtonItem, Title } from '@ui5/webcomponents-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import styles from './listing-raw-json-dialog.module.css';
import { PostmanExportDialog } from './postman-export-dialog';

export interface RawJsonTarget {
    id: number;
    item_id: string | number;
    seller_sku: string | null;
    name: string | null;
}

interface RawJsonResponse {
    listing: Record<string, unknown>;
    shop: { id: number; name: string };
    fetched_at: string | null;
    fetch_error: string | null;
    /** the marketplace API responses, keyed by endpoint */
    raw: Record<string, unknown>;
}

type View = 'raw' | 'listing' | 'all';

const dateTime = (iso: string | null) => (iso ? new Date(iso).toLocaleString('th-TH', { dateStyle: 'medium', timeStyle: 'short' }) : null);

async function readError(res: Response): Promise<string> {
    try {
        const body = (await res.json()) as { message?: string };
        if (body.message) return body.message;
    } catch {
        /* not JSON */
    }
    return res.status === 403 ? 'ไม่มีสิทธิ์ดูร้านนี้' : `โหลดข้อมูลไม่สำเร็จ (${res.status})`;
}

/**
 * "Raw JSON" of one marketplace listing: the platform's API responses as fetched for the item's
 * detail (keyed by endpoint) and the listing row the listing sync stored. Opening it fetches the
 * detail from the platform when there's none yet; "ดึงใหม่" always re-fetches (edit permission).
 */
export function ListingRawJsonDialog({
    listing,
    pageUrl,
    canRefresh,
    canExportPostman = false,
    onClose,
}: {
    listing: RawJsonTarget | null;
    /** the Product Matching page URL its JSON endpoints hang off */
    pageUrl: string;
    canRefresh: boolean;
    /** Administrators: "Postman" download of the signed calls (password asked each time) */
    canExportPostman?: boolean;
    onClose: () => void;
}) {
    const [data, setData] = useState<RawJsonResponse | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [view, setView] = useState<View>('raw');
    const [copied, setCopied] = useState(false);
    const [postmanOpen, setPostmanOpen] = useState(false);
    const controller = useRef<AbortController | null>(null);

    const load = useCallback(
        (id: number, refresh: boolean) => {
            controller.current?.abort();
            const ctrl = new AbortController();
            controller.current = ctrl;
            setError(null);
            setLoading(true);
            fetch(`${pageUrl}/listings/${id}/raw${refresh ? '/refresh' : ''}`, {
                method: refresh ? 'POST' : 'GET',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...(refresh ? { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrfToken() } : {}),
                },
                signal: ctrl.signal,
            })
                .then(async (res) => {
                    if (!res.ok) throw new Error(await readError(res));
                    return res.json() as Promise<RawJsonResponse>;
                })
                .then(setData)
                .catch((e: unknown) => {
                    if (e instanceof DOMException && e.name === 'AbortError') return;
                    setError(e instanceof Error ? e.message : 'โหลดข้อมูลไม่สำเร็จ');
                })
                .finally(() => {
                    if (controller.current === ctrl) setLoading(false);
                });
        },
        [pageUrl],
    );

    useEffect(() => {
        if (!listing) {
            controller.current?.abort();
            return;
        }
        setData(null);
        setPostmanOpen(false);
        setView('raw');
        load(listing.id, false);
    }, [listing, load]);

    useEffect(() => () => controller.current?.abort(), []);

    const json = useMemo(() => {
        if (!data) return '';
        const value = view === 'raw' ? data.raw : view === 'listing' ? data.listing : { listing: data.listing, raw: data.raw };
        return JSON.stringify(value, null, 2);
    }, [data, view]);

    const copy = () => {
        const done = () => {
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1500);
        };
        // navigator.clipboard exists only on secure origins (https / localhost) — fall back to a
        // hidden textarea + execCommand on plain-http LAN addresses
        if (navigator.clipboard && window.isSecureContext) {
            void navigator.clipboard.writeText(json).then(done, () => undefined);
            return;
        }
        const area = document.createElement('textarea');
        area.value = json;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        if (document.execCommand('copy')) done();
        area.remove();
    };

    const download = () => {
        if (!listing) return;
        const blob = new Blob([json], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `listing-${listing.item_id}-${view}.json`;
        a.click();
        URL.revokeObjectURL(url);
    };

    const rawEmpty = data !== null && Object.keys(data.raw).length === 0;
    const subtitle = listing ? [listing.seller_sku, `Item ${listing.item_id}`, data?.shop.name].filter(Boolean).join(' · ') : '';

    return (
        <>
            <Dialog
                open={listing !== null}
                onClose={onClose}
                className={styles.dialog}
                header={
                    <Bar
                        startContent={
                            <div className={styles.heading}>
                                <Title level="H5">Raw JSON</Title>
                                <Label>{subtitle}</Label>
                            </div>
                        }
                        endContent={
                            canRefresh && (
                                <Button
                                    design="Transparent"
                                    icon="refresh"
                                    disabled={loading || !listing}
                                    onClick={() => listing && load(listing.id, true)}
                                >
                                    ดึงใหม่จาก API
                                </Button>
                            )
                        }
                    />
                }
                footer={
                    <Bar
                        startContent={<Label>{data?.fetched_at ? `ดึงจาก API เมื่อ ${dateTime(data.fetched_at)}` : ''}</Label>}
                        endContent={
                            <>
                                {canExportPostman && (
                                    <Button icon="paper-plane" disabled={!listing} onClick={() => setPostmanOpen(true)}>
                                        Postman
                                    </Button>
                                )}
                                <Button icon="copy" disabled={!json} onClick={copy}>
                                    {copied ? 'คัดลอกแล้ว' : 'คัดลอก'}
                                </Button>
                                <Button icon="download" disabled={!json} onClick={download}>
                                    ดาวน์โหลด .json
                                </Button>
                                <Button design="Emphasized" onClick={onClose}>
                                    ปิด
                                </Button>
                            </>
                        }
                    />
                }
            >
                <div className={styles.body}>
                    <SegmentedButton
                        accessibleName="ข้อมูลที่แสดง"
                        onSelectionChange={(e) => setView(((e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.view as View) ?? 'raw')}
                    >
                        <SegmentedButtonItem data-view="raw" selected={view === 'raw'}>
                            API response
                        </SegmentedButtonItem>
                        <SegmentedButtonItem data-view="listing" selected={view === 'listing'}>
                            ข้อมูลจากการซิงค์
                        </SegmentedButtonItem>
                        <SegmentedButtonItem data-view="all" selected={view === 'all'}>
                            ทั้งหมด
                        </SegmentedButtonItem>
                    </SegmentedButton>

                    {error && <FioriMessageStrip severity="error">{error}</FioriMessageStrip>}
                    {data?.fetch_error && (
                        <FioriMessageStrip severity="warning">
                            ดึงข้อมูลล่าสุดจาก API ไม่สำเร็จ: {data.fetch_error}
                            {rawEmpty ? '' : ' — แสดงข้อมูลที่ดึงได้ครั้งก่อน'}
                        </FioriMessageStrip>
                    )}
                    {rawEmpty && view === 'raw' && !data?.fetch_error && (
                        <FioriMessageStrip severity="information">ยังไม่มี response จาก API ของสินค้านี้</FioriMessageStrip>
                    )}

                    {loading && !data ? (
                        <div className={styles.loading}>
                            <BusyIndicator active size="M" text="กำลังดึงข้อมูลจาก API…" />
                        </div>
                    ) : (
                        <pre className={styles.code} aria-busy={loading}>
                            {json}
                        </pre>
                    )}
                </div>
            </Dialog>
            {/* a sibling, not a child: a nested dialog's close event would bubble up and close this one too */}
            {canExportPostman && (
                <PostmanExportDialog listing={postmanOpen ? listing : null} pageUrl={pageUrl} onClose={() => setPostmanOpen(false)} />
            )}
        </>
    );
}
