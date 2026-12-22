import { FioriMessageStrip } from '@/components/fiori-form';
import { xsrfToken } from '@/lib/csrf';
import '@ui5/webcomponents-icons/dist/refresh.js';
import '@ui5/webcomponents-icons/dist/search.js';
import { BusyIndicator, Button, Icon, Input, Label, Text, Title } from '@ui5/webcomponents-react';
import { forwardRef, useCallback, useEffect, useImperativeHandle, useMemo, useRef, useState } from 'react';

import styles from './listing-mapping-dialog.module.css';

export type Severity = 'Negative' | 'Critical' | 'Positive' | 'Information';

/** one line of the dialog's message popover (sap.m.MessagePopover) */
export interface Message {
    type: Severity;
    title: string;
    /** the form section it is about */
    group: string;
    description?: string;
}

type Platform = 'lazada' | 'shopee' | 'tiktok';

interface PimAttr {
    id: number;
    name: string;
    type?: string | null;
}

interface PlatformAttribute {
    /** Lazada: the field name; Shopee / TikTok: the attribute id */
    key: string;
    label: string;
    code: string;
    type: string;
    mandatory: boolean;
    /** false: the platform takes no PIM value here */
    mappable: boolean;
    /** filled by a push from a fixed field (ฟิลด์หลัก), not from a mapping */
    fixed: boolean;
    select: boolean;
    multi: boolean;
    /** the PIM attribute types the platform takes here; null: any */
    pim_types: string[] | null;
    options: { value: string; label: string }[];
    mapped: PimAttr | null;
    mapping_id: number | null;
    option_mappings: { attribute_option_id: number; value: string }[];
    /** what a push would send now */
    value: string | null;
}

interface PayloadField {
    field: string;
    label: string;
    /** in order: the first one with a value is sent */
    mapped: PimAttr[];
    value: string | null;
}

interface AttributeData {
    platform: string;
    /** false: WooCommerce — mapped per site on its own pages */
    supported: boolean;
    can_edit?: boolean;
    category?: { id: string; name: string } | null;
    listing_category_id?: string | null;
    attributes?: PlatformAttribute[];
    payload_fields?: PayloadField[];
    /** PIM attribute id => where it is mapped on this platform now */
    taken?: Record<string, string>;
    pim_options?: Record<string, { id: number; label: string }[]>;
    preview?: {
        product: { id: number; sku: string };
        category_source: 'pim' | 'listing';
        problems: string[];
        payload: unknown;
    } | null;
    preview_error?: string | null;
}

export interface AttributeSectionHandle {
    /** saves what was changed; resolves to its outcome for the message popover */
    save: () => Promise<Message[]>;
    /** loads again if loaded (the product link changed: the values a push would send change too) */
    reload: () => void;
}

export const ATTRIBUTE_GROUP = 'แอตทริบิวต์';
export const PAYLOAD_GROUP = 'Payload';

const URL_BASE = '/catalog/marketplace/listing-search';

const headers = () => ({
    Accept: 'application/json',
    'Content-Type': 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
    'X-XSRF-TOKEN': xsrfToken(),
});

async function readError(res: Response): Promise<string> {
    try {
        const body = (await res.json()) as { message?: string; errors?: Record<string, string[]> };
        const first = body.errors ? Object.values(body.errors)[0]?.[0] : undefined;
        if (first) return first;
        if (body.message) return body.message;
    } catch {
        /* not JSON */
    }
    return res.status === 403 ? 'ไม่มีสิทธิ์ทำรายการนี้' : `ทำรายการไม่สำเร็จ (${res.status})`;
}

/**
 * The "แอตทริบิวต์ / Payload" tab of the "จัดการ" dialog — information only: the fields a push
 * of the platform has (ฟิลด์หลัก) and the attributes of the listing's category on the platform
 * (code, type, mandatory). No PIM attribute bindings and no values to send here: a listing's own
 * values are edited on its online product page (OnlineProductController); the platform-wide
 * attribute mappings stay on the category mapping pages. See MarketplaceListingAttributeController.
 */
export const ListingAttributeMapping = forwardRef<
    AttributeSectionHandle,
    {
        listingId: number;
        /** which tab is showing: loads on first show */
        tab: 'attributes' | null;
        saving: boolean;
        onDirtyChange: (dirty: boolean) => void;
        /** what cannot be done here and why */
        onMessages: (messages: Message[]) => void;
    }
>(function ListingAttributeMapping({ listingId, tab, saving, onDirtyChange, onMessages }, ref) {
    const [data, setData] = useState<AttributeData | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [syncing, setSyncing] = useState(false);
    const [search, setSearch] = useState('');
    const controller = useRef<AbortController | null>(null);

    const load = useCallback(async () => {
        controller.current?.abort();
        const ctrl = new AbortController();
        controller.current = ctrl;
        setLoading(true);
        setError(null);
        try {
            const res = await fetch(`${URL_BASE}/listings/${listingId}/attributes`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: ctrl.signal,
            });
            if (!res.ok) throw new Error(await readError(res));
            setData((await res.json()) as AttributeData);
        } catch (e) {
            if (e instanceof DOMException && e.name === 'AbortError') return;
            setError(e instanceof Error ? e.message : 'โหลดข้อมูลไม่สำเร็จ');
        } finally {
            if (controller.current === ctrl) setLoading(false);
        }
    }, [listingId]);

    // a new listing starts over; the data loads when the tab is first shown
    useEffect(() => {
        controller.current?.abort();
        setData(null);
        setError(null);
        setSearch('');
        return () => controller.current?.abort();
    }, [listingId]);
    useEffect(() => {
        if (tab && !data && !loading && !error) void load();
    }, [tab, data, loading, error, load]);

    const platform = (data?.platform ?? '') as Platform;
    const attributes = useMemo(() => data?.attributes ?? [], [data]);
    const fields = useMemo(() => data?.payload_fields ?? [], [data]);

    // nothing to save on this tab
    useEffect(() => onDirtyChange(false), [onDirtyChange]);

    useEffect(() => {
        const list: Message[] = [];
        if (data && !data.supported) {
            list.push({
                type: 'Information',
                group: ATTRIBUTE_GROUP,
                title: 'แอตทริบิวต์ของ WooCommerce แยกตามเว็บไซต์ — ดูที่หน้าจับคู่ของ WooCommerce',
            });
        } else if (data) {
            if (!data.category) {
                list.push({
                    type: 'Critical',
                    group: ATTRIBUTE_GROUP,
                    title: data.listing_category_id
                        ? 'หมวดหมู่ของสินค้านี้ยังไม่มีในระบบ — ซิงค์หมวดหมู่ของแพลตฟอร์มก่อน'
                        : 'ไม่รู้หมวดหมู่ของสินค้านี้บนแพลตฟอร์ม',
                });
            } else if (attributes.length === 0) {
                list.push({ type: 'Information', group: ATTRIBUTE_GROUP, title: 'ยังไม่ได้ซิงค์แอตทริบิวต์ของหมวดหมู่นี้' });
            }
        }
        onMessages(list);
    }, [data, attributes, onMessages]);

    useImperativeHandle(ref, () => ({
        save: async () => [],
        reload: () => {
            if (data) void load();
        },
    }));

    const syncAttributes = async () => {
        if (!data?.category || syncing) return;
        setSyncing(true);
        try {
            const res = await fetch(`/catalog/categories/${platform}-mapping/sync-attributes`, {
                method: 'POST',
                headers: headers(),
                body: JSON.stringify({ [`${platform}_category_id`]: Number(data.category.id) }),
            });
            if (!res.ok) throw new Error(await readError(res));
            await load();
        } catch (e) {
            setError(e instanceof Error ? e.message : 'ซิงค์แอตทริบิวต์ไม่สำเร็จ');
        } finally {
            setSyncing(false);
        }
    };

    if (!tab) return null;
    if (loading && !data) {
        return (
            <div className={styles.loading}>
                <BusyIndicator active size="M" text="กำลังโหลด…" />
            </div>
        );
    }
    if (error && !data) {
        return (
            <div className={styles.stack}>
                <FioriMessageStrip severity="error">{error}</FioriMessageStrip>
                <span>
                    <Button icon="refresh" onClick={() => setError(null)}>
                        ลองอีกครั้ง
                    </Button>
                </span>
            </div>
        );
    }
    if (!data) return null;
    if (!data.supported) {
        return (
            <FioriMessageStrip severity="information">แอตทริบิวต์ของ WooCommerce แยกตามเว็บไซต์ — ดูที่หน้าจับคู่ของ WooCommerce</FioriMessageStrip>
        );
    }

    const needle = search.trim().toLowerCase();
    const shown = attributes.filter((a) => !needle || a.label.toLowerCase().includes(needle) || a.code.toLowerCase().includes(needle));

    return (
        <div className={styles.stack}>
            {error && <FioriMessageStrip severity="error">{error}</FioriMessageStrip>}
            <FioriMessageStrip severity="information">
                ข้อมูลอย่างเดียว — ค่าของสินค้านี้บนหน้าร้านแก้ที่หน้า &quot;แก้ไขสินค้าบนหน้าร้าน&quot; (กด SKU ในตารางงาน E-Commerce)
            </FioriMessageStrip>

            <Title level="H5">ฟิลด์หลัก</Title>
            <div className={styles.grid} role="table" aria-label="ฟิลด์หลัก">
                <div className={`${styles.gridHead} ${styles.infoRow}`} role="row">
                    <Label role="columnheader">ฟิลด์</Label>
                    <Label role="columnheader">รหัส</Label>
                    <span role="columnheader" />
                </div>
                {fields.map((f) => (
                    <div key={f.field} className={`${styles.gridRow} ${styles.infoRow}`} role="row">
                        <Text role="cell">{f.label}</Text>
                        <Text role="cell" className={styles.mono}>
                            {f.field}
                        </Text>
                        <span role="cell" />
                    </div>
                ))}
            </div>

            <Title level="H5" className={styles.sectionTitle}>
                แอตทริบิวต์ของหมวดหมู่
            </Title>
            <div className={styles.toolbar}>
                <Title level="H5">
                    {data.category ? `${data.category.name} (${data.category.id})` : 'ไม่มีหมวดหมู่'} · {attributes.length} แอตทริบิวต์
                </Title>
                <div className={styles.toolbarEnd}>
                    <Input
                        icon={<Icon name="search" />}
                        placeholder="ค้นหาแอตทริบิวต์…"
                        accessibleName="ค้นหาแอตทริบิวต์"
                        value={search}
                        onInput={(e) => setSearch(e.target.value)}
                    />
                    {data.can_edit && data.category && (
                        <Button
                            icon="refresh"
                            disabled={syncing || saving}
                            onClick={() => void syncAttributes()}
                            tooltip="ดึงรายการแอตทริบิวต์ของหมวดหมู่นี้จากแพลตฟอร์มใหม่"
                        >
                            {syncing ? 'กำลังซิงค์…' : 'ซิงค์แอตทริบิวต์'}
                        </Button>
                    )}
                </div>
            </div>

            {attributes.length === 0 ? (
                <Text>
                    {data.category
                        ? 'ยังไม่ได้ซิงค์แอตทริบิวต์ของหมวดหมู่นี้ — กด "ซิงค์แอตทริบิวต์"'
                        : 'หมวดหมู่ของสินค้านี้ยังไม่มีในระบบ — ซิงค์หมวดหมู่ของแพลตฟอร์มก่อน'}
                </Text>
            ) : (
                <div className={styles.grid} role="table" aria-label="แอตทริบิวต์">
                    <div className={`${styles.gridHead} ${styles.infoRow}`} role="row">
                        <Label role="columnheader">แอตทริบิวต์</Label>
                        <Label role="columnheader">รหัส</Label>
                        <Label role="columnheader">ประเภท</Label>
                    </div>
                    {shown.map((a) => (
                        <div key={a.key} className={`${styles.gridRow} ${styles.infoRow}`} role="row">
                            <div role="cell">
                                <Label required={a.mandatory} wrappingType="Normal">
                                    <b>{a.label}</b>
                                </Label>
                            </div>
                            <Text role="cell" className={styles.mono}>
                                {a.code}
                            </Text>
                            <Text role="cell">
                                {a.type}
                                {a.mandatory ? ' · บังคับ' : ''}
                            </Text>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
});
