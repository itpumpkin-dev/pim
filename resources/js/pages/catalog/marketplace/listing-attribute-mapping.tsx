import { PimAttributeBrowserDialog, type PimAttributeOption } from '@/components/catalog/pim-attribute-picker';
import { FioriMessageStrip } from '@/components/fiori-form';
import { xsrfToken } from '@/lib/csrf';
import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/navigation-down-arrow.js';
import '@ui5/webcomponents-icons/dist/navigation-right-arrow.js';
import '@ui5/webcomponents-icons/dist/refresh.js';
import '@ui5/webcomponents-icons/dist/search.js';
import { BusyIndicator, Button, Icon, Input, Label, Option, Select, Text, Title } from '@ui5/webcomponents-react';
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

/** the push fields only a certain PIM attribute type can feed (the mapping endpoints check the same) */
const FIELD_TYPES: Record<string, string[]> = { video: ['video'] };

const PLATFORM_KEY_FIELD: Record<Platform, string> = {
    lazada: 'lazada_attribute_name',
    shopee: 'shopee_attribute_id',
    tiktok: 'tiktok_attribute_id',
};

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

const sameAttrs = (a: PimAttr[], b: PimAttr[]) => a.length === b.length && a.every((x, i) => x.id === b[i].id);

/**
 * The "แอตทริบิวต์ / Payload" tab of the "จัดการ" dialog: the attributes of the listing's
 * category on the platform, with the PIM attribute mapped to each (and, for a select, which PIM
 * option is which platform option); the platform's fixed push fields with the PIM attributes that
 * feed them; and next to each, what a push of the linked product would send now.
 *
 * These mappings are the platform's, shared by every category and product — the same ones as the
 * category mapping pages, saved through their endpoints (attributes/{platform}-mapping, …/options).
 * See MarketplaceListingAttributeController.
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
    // ---- edits not saved yet ----
    // platform attribute key => the PIM attribute chosen (null: unmapped)
    const [attrEdits, setAttrEdits] = useState<Record<string, PimAttr | null>>({});
    // platform attribute key => PIM option id => platform option value ('' = none)
    const [optionEdits, setOptionEdits] = useState<Record<string, Record<number, string>>>({});
    // payload field => its PIM attributes, in order
    const [fieldEdits, setFieldEdits] = useState<Record<string, PimAttr[]>>({});
    const [expanded, setExpanded] = useState<Set<string>>(new Set());
    const [search, setSearch] = useState('');
    // what the PIM attribute list is open for: a platform attribute or a payload field
    const [addFor, setAddFor] = useState<{ kind: 'attribute' | 'field'; key: string } | null>(null);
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
            const body = (await res.json()) as AttributeData;
            setData(body);
            setAttrEdits({});
            setOptionEdits({});
            setFieldEdits({});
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
        setExpanded(new Set());
        setSearch('');
        setAttrEdits({});
        setOptionEdits({});
        setFieldEdits({});
        return () => controller.current?.abort();
    }, [listingId]);
    useEffect(() => {
        if (tab && !data && !loading && !error) void load();
    }, [tab, data, loading, error, load]);

    const platform = (data?.platform ?? '') as Platform;
    const canEdit = !!data?.supported && !!data.can_edit;
    const attributes = useMemo(() => data?.attributes ?? [], [data]);
    const fields = useMemo(() => data?.payload_fields ?? [], [data]);

    const changedAttrs = attributes.filter((a) => a.key in attrEdits && (attrEdits[a.key]?.id ?? null) !== (a.mapped?.id ?? null));
    const changedFields = fields.filter((f) => f.field in fieldEdits && !sameAttrs(fieldEdits[f.field], f.mapped));
    const changedOptions = attributes.flatMap((a) => {
        const edits = optionEdits[a.key];
        if (!edits || !a.mapping_id || changedAttrs.includes(a)) return [];
        return Object.entries(edits)
            .filter(([optionId, value]) => (a.option_mappings.find((m) => m.attribute_option_id === Number(optionId))?.value ?? '') !== value)
            .map(([optionId, value]) => ({ attribute: a, optionId: Number(optionId), value }));
    });
    const dirty = changedAttrs.length > 0 || changedFields.length > 0 || changedOptions.length > 0;

    useEffect(() => onDirtyChange(dirty), [dirty, onDirtyChange]);

    useEffect(() => {
        const list: Message[] = [];
        if (data && !data.supported) {
            list.push({ type: 'Information', group: ATTRIBUTE_GROUP, title: 'การจับคู่แอตทริบิวต์ของ WooCommerce แก้ที่หน้าจับคู่ของ WooCommerce' });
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
                list.push({ type: 'Critical', group: ATTRIBUTE_GROUP, title: 'ยังไม่ได้ซิงค์แอตทริบิวต์ของหมวดหมู่นี้' });
            }
            // a mandatory one sent anyway (from a payload field, e.g. Lazada's name / price) is not missing
            const unmapped = attributes.filter((a) => a.mandatory && a.mappable && !a.fixed && !a.mapped && !a.value);
            if (unmapped.length > 0) {
                list.push({
                    type: 'Critical',
                    group: ATTRIBUTE_GROUP,
                    title: `แอตทริบิวต์ที่บังคับยังไม่ได้ผูก ${unmapped.length} รายการ`,
                    description: unmapped.map((a) => a.label).join(', '),
                });
            }
            if (!data.can_edit) {
                list.push({ type: 'Information', group: ATTRIBUTE_GROUP, title: 'ไม่มีสิทธิ์แก้การจับคู่แอตทริบิวต์ของแพลตฟอร์มนี้' });
            }
            for (const problem of data.preview?.problems ?? []) {
                list.push({ type: 'Critical', group: PAYLOAD_GROUP, title: 'ส่งไม่ได้ถ้ากดส่งตอนนี้', description: problem });
            }
            if (data.preview_error) list.push({ type: 'Information', group: PAYLOAD_GROUP, title: data.preview_error });
        }
        onMessages(list);
    }, [data, attributes, onMessages]);

    const post = async (url: string, body: unknown) => {
        const res = await fetch(url, { method: 'POST', headers: headers(), body: JSON.stringify(body) });
        if (!res.ok) throw new Error(await readError(res));
    };

    useImperativeHandle(ref, () => ({
        save: async () => {
            if (!data || !dirty) return [];
            const out: Message[] = [];

            // ---- attribute + payload-field mappings: one request, deletes first ----
            const saves: Record<string, unknown>[] = [];
            const removes = new Set<number>();
            const chosen = new Map<number, string>();
            for (const a of changedAttrs) {
                const next = attrEdits[a.key];
                if (a.mapped) removes.add(a.mapped.id);
                if (next) {
                    if (chosen.has(next.id)) {
                        return [
                            {
                                type: 'Negative',
                                group: ATTRIBUTE_GROUP,
                                title: `เลือก ${next.name} ให้หลายที่`,
                                description: `PIM attribute หนึ่งตัวผูกได้ที่เดียว — ${chosen.get(next.id)} และ ${a.label}`,
                            },
                        ];
                    }
                    chosen.set(next.id, a.label);
                    saves.push({
                        attribute_id: next.id,
                        target_field: `${platform}_attribute`,
                        [PLATFORM_KEY_FIELD[platform]]: platform === 'shopee' ? Number(a.key) : a.key,
                        sort_order: 0,
                    });
                }
            }
            for (const f of changedFields) {
                const next = fieldEdits[f.field];
                f.mapped.forEach((m) => removes.add(m.id));
                for (const [i, attr] of next.entries()) {
                    if (chosen.has(attr.id)) {
                        return [
                            {
                                type: 'Negative',
                                group: PAYLOAD_GROUP,
                                title: `เลือก ${attr.name} ให้หลายที่`,
                                description: `PIM attribute หนึ่งตัวผูกได้ที่เดียว — ${chosen.get(attr.id)} และ ${f.label}`,
                            },
                        ];
                    }
                    chosen.set(attr.id, f.label);
                    saves.push({ attribute_id: attr.id, target_field: f.field, sort_order: i });
                }
            }
            const entries = [...[...removes].filter((id) => !chosen.has(id)).map((id) => ({ attribute_id: id, target_field: null })), ...saves];
            let anySaved = false;
            if (entries.length > 0) {
                try {
                    await post(`/catalog/attributes/${platform}-mapping`, { mappings: entries });
                    anySaved = true;
                    if (changedAttrs.length > 0) {
                        out.push({ type: 'Positive', group: ATTRIBUTE_GROUP, title: `บันทึกการผูกแอตทริบิวต์แล้ว ${changedAttrs.length} รายการ` });
                    }
                    if (changedFields.length > 0) {
                        out.push({ type: 'Positive', group: PAYLOAD_GROUP, title: `บันทึกการผูกฟิลด์ Payload แล้ว ${changedFields.length} รายการ` });
                    }
                } catch (e) {
                    out.push({
                        type: 'Negative',
                        group: changedAttrs.length > 0 ? ATTRIBUTE_GROUP : PAYLOAD_GROUP,
                        title: 'บันทึกการผูกแอตทริบิวต์ไม่สำเร็จ',
                        description: e instanceof Error ? e.message : undefined,
                    });
                }
            }

            // ---- option mappings of attributes whose PIM attribute stays ----
            if (changedOptions.length > 0) {
                try {
                    await post(`/catalog/attributes/${platform}-mapping/options`, {
                        mappings: changedOptions.map(({ attribute, optionId, value }) => ({
                            [`${platform}_attribute_mapping_id`]: attribute.mapping_id,
                            attribute_option_id: optionId,
                            [`${platform}_option_value`]: value || null,
                            [`${platform}_option_label`]: value ? (attribute.options.find((o) => o.value === value)?.label ?? null) : null,
                        })),
                    });
                    anySaved = true;
                    out.push({ type: 'Positive', group: ATTRIBUTE_GROUP, title: `บันทึกการผูกตัวเลือกแล้ว ${changedOptions.length} รายการ` });
                } catch (e) {
                    out.push({
                        type: 'Negative',
                        group: ATTRIBUTE_GROUP,
                        title: 'บันทึกการผูกตัวเลือกไม่สำเร็จ',
                        description: e instanceof Error ? e.message : undefined,
                    });
                }
            }

            // what the server has now, and the values a push would send with it (edits that failed are lost on reload,
            // so reload only when everything saved)
            if (anySaved && !out.some((m) => m.type === 'Negative')) await load();
            return out;
        },
        reload: () => {
            if (data) void load();
        },
    }));

    const syncAttributes = async () => {
        if (!data?.category || syncing) return;
        setSyncing(true);
        try {
            await post(`/catalog/categories/${platform}-mapping/sync-attributes`, { [`${platform}_category_id`]: Number(data.category.id) });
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
            <FioriMessageStrip severity="information">
                การจับคู่แอตทริบิวต์ของ WooCommerce แยกตามเว็บไซต์ — แก้ที่หน้าจับคู่ของ WooCommerce
            </FioriMessageStrip>
        );
    }

    const disabled = !canEdit || saving;
    const attrOf = (key: string) => {
        const a = attributes.find((x) => x.key === key);
        return a ? (key in attrEdits ? attrEdits[key] : a.mapped) : null;
    };
    const takenNote = (attr: PimAttr | null, ownIds: number[]) => {
        if (!attr || ownIds.includes(attr.id)) return null;
        const where = data.taken?.[String(attr.id)];
        return where ? `ตอนนี้ผูกอยู่ที่ ${where} — บันทึกแล้วจะย้ายมาที่นี่` : null;
    };

    return (
        <div className={styles.stack}>
            {error && <FioriMessageStrip severity="error">{error}</FioriMessageStrip>}
            {data.preview?.category_source === 'listing' && (
                <FioriMessageStrip severity="information">
                    สินค้า PIM ยังไม่ได้ผูกหมวดหมู่ของแพลตฟอร์ม — ค่าที่จะส่งคิดจากหมวดหมู่ของรายการนี้บนแพลตฟอร์ม
                </FioriMessageStrip>
            )}

            <Title level="H5">ฟิลด์หลัก</Title>
            <div className={styles.grid} role="table" aria-label="ฟิลด์ Payload">
                <div className={styles.gridHead} role="row">
                    <Label role="columnheader">ฟิลด์</Label>
                    <Label role="columnheader">PIM attribute ที่ใช้ผูก (ตามลำดับ)</Label>
                    <Label role="columnheader">ค่าที่จะส่ง</Label>
                </div>
                {fields.map((f) => {
                    const list = fieldEdits[f.field] ?? f.mapped;
                    const ownIds = f.mapped.map((m) => m.id);
                    const setList = (next: PimAttr[]) => setFieldEdits((prev) => ({ ...prev, [f.field]: next }));
                    return (
                        <div key={f.field} className={`${styles.gridRow} ${changedFields.includes(f) ? styles.changed : ''}`} role="row">
                            <div className={styles.itemText} role="cell">
                                <Label wrappingType="Normal">
                                    <b>{f.label}</b>
                                </Label>
                                <Label wrappingType="Normal">
                                    <span className={styles.mono}>{f.field}</span>
                                </Label>
                            </div>
                            <div className={styles.itemText} role="cell">
                                <div className={styles.fieldLine}>
                                    <div className={styles.chips}>
                                        {list.length === 0 && <Text className={styles.muted}>ยังไม่ได้ผูก</Text>}
                                        {list.map((attr, i) => (
                                            <span key={attr.id} className={styles.chip}>
                                                <Text>
                                                    {list.length > 1 ? `${i + 1}. ` : ''}
                                                    {attr.name}
                                                </Text>
                                                {canEdit && (
                                                    <Button
                                                        design="Transparent"
                                                        icon="decline"
                                                        disabled={disabled}
                                                        tooltip="เอาออก"
                                                        accessibleName={`เอา ${attr.name} ออก`}
                                                        onClick={() => setList(list.filter((_, j) => j !== i))}
                                                    />
                                                )}
                                            </span>
                                        ))}
                                    </div>
                                    {canEdit && (
                                        <Button
                                            design="Transparent"
                                            icon="add"
                                            disabled={disabled}
                                            onClick={() => setAddFor({ kind: 'field', key: f.field })}
                                        >
                                            เพิ่ม
                                        </Button>
                                    )}
                                </div>
                                {list.map((attr) => {
                                    const note = takenNote(attr, ownIds);
                                    return note ? (
                                        <Label key={attr.id} wrappingType="Normal">
                                            {attr.name}: {note}
                                        </Label>
                                    ) : null;
                                })}
                            </div>
                            <div role="cell">
                                <Text className={`${styles.value} ${f.value ? '' : styles.muted}`}>{f.value || '—'}</Text>
                            </div>
                        </div>
                    );
                })}
            </div>
            <Label wrappingType="Normal">ฟิลด์ที่ผูกหลาย attribute จะส่งค่าแรกที่มีค่า ตามลำดับ</Label>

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
                    {canEdit && data.category && (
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
                    <div className={styles.gridHead} role="row">
                        <Label role="columnheader">มาร์เก็ตเพลส</Label>
                        <Label role="columnheader">PIM attribute ที่ใช้ผูก</Label>
                        <Label role="columnheader">ค่าที่จะส่ง</Label>
                    </div>
                    {attributes
                        .filter((a) => {
                            const needle = search.trim().toLowerCase();
                            return !needle || a.label.toLowerCase().includes(needle) || a.code.toLowerCase().includes(needle);
                        })
                        .map((a) => {
                            const current = a.key in attrEdits ? attrEdits[a.key] : a.mapped;
                            const attrChanged = changedAttrs.includes(a);
                            const pimOptions = a.mapped ? (data.pim_options?.[String(a.mapped.id)] ?? []) : [];
                            const optionValue = (optionId: number) =>
                                optionEdits[a.key]?.[optionId] ?? a.option_mappings.find((m) => m.attribute_option_id === optionId)?.value ?? '';
                            const mappedCount = pimOptions.filter((o) => optionValue(o.id) !== '').length;
                            const open = expanded.has(a.key);
                            const note = takenNote(current, a.mapped ? [a.mapped.id] : []);
                            return (
                                <div key={a.key} className={`${styles.gridRow} ${attrChanged ? styles.changed : ''}`} role="row">
                                    <div className={styles.itemText} role="cell">
                                        <Label required={a.mandatory} wrappingType="Normal">
                                            <b>{a.label}</b>
                                        </Label>
                                        <Label wrappingType="Normal">
                                            <span className={styles.mono}>{a.code}</span> · {a.type}
                                        </Label>
                                    </div>
                                    <div className={styles.itemText} role="cell">
                                        <div className={styles.fieldLine}>
                                            <div className={styles.chips}>
                                                {current ? (
                                                    <span className={styles.chip}>
                                                        <Text>{current.name}</Text>
                                                        {canEdit && (
                                                            <Button
                                                                design="Transparent"
                                                                icon="decline"
                                                                disabled={disabled}
                                                                tooltip="เอาออก"
                                                                accessibleName={`เอา ${current.name} ออก`}
                                                                onClick={() => setAttrEdits((prev) => ({ ...prev, [a.key]: null }))}
                                                            />
                                                        )}
                                                    </span>
                                                ) : (
                                                    <Text className={styles.muted}>
                                                        {a.fixed ? 'ส่งจากฟิลด์หลัก' : a.mappable ? 'ยังไม่ได้ผูก' : 'ผูกกับ PIM ไม่ได้'}
                                                    </Text>
                                                )}
                                            </div>
                                            {canEdit && ((a.mappable && !a.fixed) || current) && (
                                                <Button
                                                    design="Transparent"
                                                    icon={current ? 'edit' : 'add'}
                                                    disabled={disabled}
                                                    onClick={() => setAddFor({ kind: 'attribute', key: a.key })}
                                                >
                                                    {current ? 'เปลี่ยน' : 'เพิ่ม'}
                                                </Button>
                                            )}
                                        </div>
                                        {note && <Label wrappingType="Normal">{note}</Label>}
                                        {a.select && a.mapped && !attrChanged && (
                                            <span>
                                                <Button
                                                    design="Transparent"
                                                    icon={open ? 'navigation-down-arrow' : 'navigation-right-arrow'}
                                                    onClick={() =>
                                                        setExpanded((prev) => {
                                                            const next = new Set(prev);
                                                            if (next.has(a.key)) next.delete(a.key);
                                                            else next.add(a.key);
                                                            return next;
                                                        })
                                                    }
                                                >
                                                    ตัวเลือก {mappedCount}/{pimOptions.length}
                                                </Button>
                                            </span>
                                        )}
                                        {a.select && attrChanged && current && <Label wrappingType="Normal">บันทึกก่อน จึงจะผูกตัวเลือกได้</Label>}
                                    </div>
                                    <div role="cell">
                                        <Text className={a.value ? undefined : styles.muted}>{a.value || '—'}</Text>
                                    </div>
                                    {open && a.select && a.mapped && !attrChanged && (
                                        <div className={styles.options}>
                                            {pimOptions.length === 0 ? (
                                                <Text>PIM attribute นี้ยังไม่มีตัวเลือก</Text>
                                            ) : (
                                                pimOptions.map((o) => (
                                                    <div key={o.id} className={styles.optionRow}>
                                                        <Text>{o.label}</Text>
                                                        <Select
                                                            accessibleName={`ตัวเลือกของ ${o.label}`}
                                                            disabled={disabled}
                                                            value={optionValue(o.id)}
                                                            onChange={(e) => {
                                                                const value = e.detail.selectedOption.value ?? '';
                                                                setOptionEdits((prev) => ({
                                                                    ...prev,
                                                                    [a.key]: { ...prev[a.key], [o.id]: value },
                                                                }));
                                                            }}
                                                        >
                                                            <Option value="">— ไม่ผูก —</Option>
                                                            {a.options.map((p) => (
                                                                <Option key={p.value} value={p.value}>
                                                                    {p.label}
                                                                </Option>
                                                            ))}
                                                        </Select>
                                                    </div>
                                                ))
                                            )}
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                </div>
            )}
            <Label wrappingType="Normal">
                การผูกแอตทริบิวต์เป็นของทั้งแพลตฟอร์ม — ใช้กับทุกหมวดหมู่และทุกสินค้าที่มีแอตทริบิวต์นี้ PIM attribute หนึ่งตัวผูกได้ที่เดียว
            </Label>

            {data.preview ? (
                <details className={styles.json}>
                    <summary>
                        Payload ทั้งหมดของ {data.preview.product.sku} (
                        {data.preview.problems.length > 0 ? `ติดปัญหา ${data.preview.problems.length} ข้อ` : 'ส่งได้'})
                    </summary>
                    <pre>{JSON.stringify(data.preview.payload, null, 2)}</pre>
                </details>
            ) : (
                data.preview_error && <FioriMessageStrip severity="information">{data.preview_error}</FioriMessageStrip>
            )}

            <PimAttributeBrowserDialog
                open={addFor !== null}
                onClose={() => setAddFor(null)}
                typeFilter={
                    addFor?.kind === 'field' ? FIELD_TYPES[addFor.key] : (attributes.find((a) => a.key === addFor?.key)?.pim_types ?? undefined)
                }
                selectedId={addFor?.kind === 'attribute' ? (attrOf(addFor.key)?.id ?? null) : null}
                listUrl={`${URL_BASE}/pim-attributes`}
                onSelect={(next: PimAttributeOption) => {
                    if (!addFor) return;
                    const picked = { id: next.id, name: next.name };
                    if (addFor.kind === 'attribute') {
                        setAttrEdits((prev) => ({ ...prev, [addFor.key]: picked }));
                        return;
                    }
                    const field = fields.find((f) => f.field === addFor.key);
                    if (!field) return;
                    const list = fieldEdits[field.field] ?? field.mapped;
                    if (!list.some((x) => x.id === next.id)) {
                        setFieldEdits((prev) => ({ ...prev, [field.field]: [...list, picked] }));
                    }
                }}
            />
        </div>
    );
});
