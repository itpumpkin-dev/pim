import { FioriMessageStrip } from '@/components/fiori-form';
import { FioriMessageBox } from '@/components/fiori-message-box';
import pickerStyles from '@/components/marketplace-category-picker.module.css';
import { xsrfToken } from '@/lib/csrf';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/sys-enter-2.js';
import { Bar, BusyIndicator, Button, Dialog, Icon, Input, Label, ObjectStatus, Option, Select, Title } from '@ui5/webcomponents-react';
import { useEffect, useState, type ReactNode } from 'react';

import { Body, Caption } from './marketplace-ui';

export type BindingPlatform = 'lazada' | 'shopee' | 'tiktok' | 'woocommerce';

export interface PlatformOption {
    value: BindingPlatform;
    label: string;
    /** edit_attribute_mapping_{platform} */
    can_edit: boolean;
    /** target_field of one of the platform's attributes (lazada_attribute, …, wc_attribute) */
    attribute_target: string;
}

/** what a PIM attribute feeds on a platform: one of its fields, or {platform}_attribute */
export interface Binding {
    target_field: string;
    /** {platform}_attribute: the platform attribute's key */
    platform_attribute: string | null;
    label: string;
}

export interface PimRef {
    id: number;
    code: string;
    name: string;
}

/** a row of the table: one platform attribute in one platform category (WooCommerce: every category) */
export interface PlatformAttributeRow {
    key: string;
    platform: BindingPlatform;
    attribute_key: string;
    attribute_name: string;
    type: string | null;
    /** mandatory in the category */
    mandatory: boolean;
    category: { id: number; name: string; parent: string | null } | null;
    /** the PIM attributes bound to it */
    pim: PimRef[];
}

export const BASE_URL = '/catalog/marketplace/attribute-binding';

/** a PIM attribute of the dialog's list, with what it feeds on the platform now */
interface PimAttribute extends PimRef {
    type: string;
    binding: Binding | null;
}

async function readError(res: Response): Promise<string> {
    try {
        const body = (await res.json()) as { message?: string; errors?: Record<string, string[]> };
        const first = body.errors ? Object.values(body.errors)[0]?.[0] : undefined;
        if (first) return first;
        if (body.message) return body.message;
    } catch {
        /* not JSON */
    }
    return res.status === 403 ? 'ไม่มีสิทธิ์แมพแอตทริบิวต์ของแพลตฟอร์มนี้' : `บันทึกไม่สำเร็จ (${res.status})`;
}

/**
 * จัดการ of ผูกแอตทริบิวต์สินค้า: the platform attribute on the left with the PIM attributes bound
 * to it, PIM attributes to pick on the right; บันทึก binds the picked one (through the platform's own
 * mapping rules — one PIM attribute feeds one thing per platform, so one bound elsewhere moves here).
 * The binding is the platform attribute's: every category of the platform with it shares it.
 */
export function PlatformAttributeDialog({
    row,
    platforms,
    onClose,
    onSaved,
}: {
    row: PlatformAttributeRow | null;
    platforms: PlatformOption[];
    onClose: () => void;
    onSaved: (row: PlatformAttributeRow) => void;
}) {
    const [picked, setPicked] = useState<PimAttribute | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [unbinding, setUnbinding] = useState<PimRef | null>(null);
    const [reload, setReload] = useState(0);

    useEffect(() => {
        setPicked(null);
        setError(null);
    }, [row?.key]);

    if (!row) return null;
    const option = platforms.find((p) => p.value === row.platform);
    if (!option) return null;
    const boundHere = (a: PimAttribute) => a.binding?.target_field === option.attribute_target && a.binding.platform_attribute === row.attribute_key;

    /** binds the PIM attribute to this platform attribute, or (unbind) removes its mapping on the platform */
    const save = async (pimId: number, unbind: boolean) => {
        if (saving) return;
        setSaving(true);
        setError(null);
        try {
            const res = await fetch(`${BASE_URL}/${pimId}`, {
                method: 'PUT',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({
                    platform: row.platform,
                    target_field: unbind ? null : option.attribute_target,
                    platform_attribute: unbind ? null : row.attribute_key,
                    row_attribute: row.attribute_key,
                    row_category_id: row.category?.id ?? null,
                }),
            });
            if (!res.ok) throw new Error(await readError(res));
            const body = (await res.json()) as { row: PlatformAttributeRow | null };
            if (body.row) onSaved(body.row);
            setPicked(null);
            setReload((n) => n + 1);
        } catch (e) {
            setError(e instanceof Error ? e.message : 'บันทึกไม่สำเร็จ');
        } finally {
            setSaving(false);
            setUnbinding(null);
        }
    };

    return (
        <Dialog
            open
            onClose={onClose}
            style={{ width: 'min(1100px, calc(100vw - 2rem))' }}
            header={
                <div
                    style={{
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'space-between',
                        width: '100%',
                        gap: '0.5rem',
                        padding: '0.25rem 0',
                    }}
                >
                    <Title level="H5" size="H5" wrappingType="Normal">
                        ผูกแอตทริบิวต์สินค้า — {row.attribute_name} ({option.label})
                    </Title>
                    <Button design="Transparent" icon="decline" accessibleName="ปิด" onClick={onClose} />
                </div>
            }
            footer={
                <Bar
                    design="Footer"
                    startContent={picked ? <Caption>จะแมพ: {picked.name}</Caption> : undefined}
                    endContent={
                        <>
                            <Button
                                design="Emphasized"
                                disabled={!picked || boundHere(picked) || !option.can_edit || saving}
                                onClick={() => picked && void save(picked.id, false)}
                            >
                                {saving ? 'กำลังบันทึก…' : 'บันทึก'}
                            </Button>
                            <Button design="Transparent" onClick={onClose}>
                                ยกเลิก
                            </Button>
                        </>
                    }
                />
            }
        >
            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem' }}>
                {error && <FioriMessageStrip severity="error">{error}</FioriMessageStrip>}
                {!option.can_edit && (
                    <FioriMessageStrip severity="warning">คุณไม่มีสิทธิ์แมพแอตทริบิวต์ของ {option.label} — ดูได้อย่างเดียว</FioriMessageStrip>
                )}
                <div style={{ display: 'grid', gridTemplateColumns: 'minmax(16rem, 1fr) 2fr', gap: '1rem', minHeight: 420 }}>
                    <PlatformAttributeInfo row={row} option={option} saving={saving} onUnbind={setUnbinding} />
                    <div style={panelStyle}>
                        <PimList key={`${row.key}-${reload}`} row={row} option={option} picked={picked} onPick={setPicked} boundHere={boundHere} />
                    </div>
                </div>
                {row.pim.map((p) => (
                    <OptionPairs key={`${row.key}-${p.id}`} attributeId={p.id} option={option} targetLabel={`${row.attribute_name} ← ${p.name}`} />
                ))}
            </div>
            <FioriMessageBox
                open={!!unbinding}
                title="ยกเลิกการแมพ"
                severity="warning"
                destructive
                confirmLabel="ยกเลิกการแมพ"
                cancelLabel="ไม่ใช่"
                confirmLoading={saving}
                onConfirm={() => unbinding && void save(unbinding.id, true)}
                onCancel={() => setUnbinding(null)}
            >
                ยกเลิกการแมพ "{unbinding?.name}" กับ {row.attribute_name} ของ {option.label}? ค่าของแอตทริบิวต์ PIM นี้จะไม่ถูกส่งไป {option.label}{' '}
                (ทุกหมวดหมู่) และการจับคู่ตัวเลือกของมันจะหายไปด้วย
            </FioriMessageBox>
        </Dialog>
    );
}

interface OptionsData {
    needed: boolean;
    pim_options: { id: number; code: string; label: string }[];
    platform_options: { value: string; label: string }[];
    /** attribute option id → the platform choice's value */
    pairs: Record<string, string>;
}

const NO_PAIR = '';

/**
 * จับคู่ตัวเลือก: the PIM attribute bound to a platform attribute with its own choices — each PIM
 * option picks the platform's choice it goes up as (MarketplaceAttributeBindingController::options /
 * updateOptions, through the platform's own updateOptionMappings()).
 */
export function OptionPairs({ attributeId, option, targetLabel }: { attributeId: number; option: PlatformOption; targetLabel: string }) {
    const url = `${BASE_URL}/${attributeId}/options/${option.value}`;
    const [data, setData] = useState<OptionsData | null>(null);
    const [values, setValues] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const [message, setMessage] = useState<{ severity: 'error' | 'success'; text: string } | null>(null);

    const take = (next: OptionsData) => {
        setData(next);
        setValues({ ...next.pairs });
    };

    useEffect(() => {
        let live = true;
        fetch(url, { headers: { Accept: 'application/json' } })
            .then((res) => {
                if (!res.ok) throw new Error(`โหลดตัวเลือกไม่สำเร็จ (${res.status})`);
                return res.json() as Promise<OptionsData>;
            })
            .then((next) => live && take(next))
            .catch((e: unknown) => live && setMessage({ severity: 'error', text: e instanceof Error ? e.message : 'โหลดไม่สำเร็จ' }));
        return () => {
            live = false;
        };
    }, [url]);

    if (!data) {
        return message ? <FioriMessageStrip severity="error">{message.text}</FioriMessageStrip> : null;
    }
    if (!data.needed) {
        // a choice attribute of the platform, but the PIM one has no options to pair
        return data.platform_options.length > 0 && data.pim_options.length === 0 ? (
            <FioriMessageStrip severity="warning">
                {targetLabel} ของ {option.label} เป็นแบบตัวเลือก แต่แอตทริบิวต์ PIM นี้ไม่มีตัวเลือกให้จับคู่ — ค่าจะส่งไปไม่ได้
            </FioriMessageStrip>
        ) : null;
    }

    const paired = data.pim_options.filter((o) => values[o.id]).length;
    const dirty = data.pim_options.some((o) => (values[o.id] ?? NO_PAIR) !== (data.pairs[o.id] ?? NO_PAIR));
    const byLabel = new Map(data.platform_options.map((o) => [o.label.trim().toLowerCase(), o.value]));
    const autoMatch = () =>
        setValues((prev) => {
            const next = { ...prev };
            data.pim_options.forEach((o) => {
                const match = byLabel.get(o.label.trim().toLowerCase()) ?? byLabel.get(o.code.trim().toLowerCase());
                if (!next[o.id] && match) next[o.id] = match;
            });
            return next;
        });

    const save = async () => {
        setSaving(true);
        setMessage(null);
        try {
            const res = await fetch(url, {
                method: 'PUT',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({ mappings: data.pim_options.map((o) => ({ attribute_option_id: o.id, value: values[o.id] || null })) }),
            });
            if (!res.ok) throw new Error(await readError(res));
            take((await res.json()) as OptionsData);
            setMessage({ severity: 'success', text: 'บันทึกการจับคู่ตัวเลือกแล้ว' });
        } catch (e) {
            setMessage({ severity: 'error', text: e instanceof Error ? e.message : 'บันทึกไม่สำเร็จ' });
        } finally {
            setSaving(false);
        }
    };

    return (
        <div style={{ ...panelStyle, gap: 0 }}>
            <div
                style={{
                    display: 'flex',
                    alignItems: 'center',
                    gap: '0.75rem',
                    flexWrap: 'wrap',
                    padding: '0.75rem',
                    borderBottom: '1px solid var(--sapGroup_ContentBorderColor)',
                }}
            >
                <Title level="H6" size="H6">
                    จับคู่ตัวเลือก — {targetLabel}
                </Title>
                <ObjectStatus state={paired === data.pim_options.length ? 'Positive' : 'Critical'}>
                    จับคู่แล้ว {paired}/{data.pim_options.length}
                </ObjectStatus>
                <span style={{ flex: 1 }} />
                {option.can_edit && (
                    <>
                        <Button design="Transparent" disabled={saving} onClick={autoMatch}>
                            จับคู่ชื่อที่ตรงกันอัตโนมัติ
                        </Button>
                        <Button design="Emphasized" disabled={!dirty || saving} onClick={() => void save()}>
                            {saving ? 'กำลังบันทึก…' : 'บันทึกการจับคู่ตัวเลือก'}
                        </Button>
                    </>
                )}
            </div>
            {message && (
                <div style={{ padding: '0.5rem 0.75rem 0' }}>
                    <FioriMessageStrip severity={message.severity}>{message.text}</FioriMessageStrip>
                </div>
            )}
            <div style={{ maxHeight: 320, overflowY: 'auto', padding: '0.25rem 0' }}>
                {data.pim_options.map((o) => (
                    <div
                        key={o.id}
                        style={{
                            display: 'grid',
                            gridTemplateColumns: 'minmax(12rem, 1fr) 2fr',
                            alignItems: 'center',
                            gap: '1rem',
                            padding: '0.375rem 0.75rem',
                        }}
                    >
                        <div style={{ display: 'flex', flexDirection: 'column', minWidth: 0 }}>
                            <Body>{o.label}</Body>
                            <Caption mono>{o.code}</Caption>
                        </div>
                        <Select
                            style={{ width: '100%' }}
                            accessibleName={`ตัวเลือกของ ${option.label} สำหรับ ${o.label}`}
                            disabled={!option.can_edit || saving}
                            value={values[o.id] ?? NO_PAIR}
                            onChange={(e) => {
                                const value = e.detail.selectedOption.value ?? NO_PAIR;
                                setValues((prev) => ({ ...prev, [o.id]: value }));
                            }}
                        >
                            <Option value={NO_PAIR}>— ไม่จับคู่ —</Option>
                            {data.platform_options.map((po) => (
                                <Option key={po.value} value={po.value}>
                                    {po.label}
                                </Option>
                            ))}
                        </Select>
                    </div>
                ))}
            </div>
        </div>
    );
}

const panelStyle = {
    border: '1px solid var(--sapGroup_ContentBorderColor)',
    borderRadius: 'var(--sapElement_BorderCornerRadius)',
    minWidth: 0,
    display: 'flex',
    flexDirection: 'column' as const,
};

/** the left side: the platform attribute, and the PIM attributes bound to it */
function PlatformAttributeInfo({
    row,
    option,
    saving,
    onUnbind,
}: {
    row: PlatformAttributeRow;
    option: PlatformOption;
    saving: boolean;
    onUnbind: (pim: PimRef) => void;
}) {
    const field = (label: string, value: ReactNode) => (
        <div style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem' }}>
            <Label showColon={false}>{label}</Label>
            {value}
        </div>
    );
    return (
        <div style={{ ...panelStyle, padding: '1rem', gap: '0.875rem' }}>
            <Title level="H6" size="H6">
                แอตทริบิวต์มาร์เกตเพลส
            </Title>
            {field(
                'ชื่อ',
                <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', flexWrap: 'wrap' }}>
                    <Body style={{ fontWeight: 600 }}>{row.attribute_name}</Body>
                    {row.mandatory && <ObjectStatus state="Critical">บังคับ</ObjectStatus>}
                </div>,
            )}
            {field('รหัส', <Caption mono>{row.attribute_key}</Caption>)}
            {field('แพลตฟอร์ม', <Body>{option.label}</Body>)}
            {field('ประเภท', <Body>{row.type ?? '—'}</Body>)}
            {field(
                'หมวดหมู่มาร์เกตเพลส',
                row.category ? (
                    <Body>{`${row.category.parent ? `${row.category.parent} > ` : ''}${row.category.name}`}</Body>
                ) : (
                    <Body>ทุกหมวดหมู่</Body>
                ),
            )}
            <div
                style={{
                    display: 'flex',
                    flexDirection: 'column',
                    gap: '0.375rem',
                    borderTop: '1px solid var(--sapGroup_ContentBorderColor)',
                    paddingTop: '0.75rem',
                }}
            >
                <Label showColon={false} style={{ fontWeight: 600 }}>
                    แอตทริบิวต์ PIM ที่แมพไว้
                </Label>
                {row.pim.length === 0 ? (
                    <ObjectStatus state="Critical">ยังไม่แมพ</ObjectStatus>
                ) : (
                    row.pim.map((p) => (
                        <div key={p.id} style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
                            <div style={{ display: 'flex', flexDirection: 'column', minWidth: 0, flex: 1 }}>
                                <ObjectStatus state="Positive" icon={<Icon name="sys-enter-2" />}>
                                    {p.name}
                                </ObjectStatus>
                                <Caption mono>{p.code}</Caption>
                            </div>
                            {option.can_edit && (
                                <Button design="Transparent" disabled={saving} onClick={() => onUnbind(p)}>
                                    ยกเลิกการแมพ
                                </Button>
                            )}
                        </div>
                    ))
                )}
                <Caption>การแมพเป็นของแอตทริบิวต์นี้ — ใช้กับทุกหมวดหมู่ของ {option.label} ที่มีแอตทริบิวต์นี้</Caption>
            </div>
        </div>
    );
}

/** the right side: PIM attributes by name / code, each with what it feeds on the platform now */
function PimList({
    row,
    option,
    picked,
    onPick,
    boundHere,
}: {
    row: PlatformAttributeRow;
    option: PlatformOption;
    picked: PimAttribute | null;
    onPick: (attribute: PimAttribute) => void;
    boundHere: (attribute: PimAttribute) => boolean;
}) {
    const [search, setSearch] = useState('');
    const [rows, setRows] = useState<PimAttribute[] | null>(null);
    const [loadError, setLoadError] = useState<string | null>(null);

    useEffect(() => {
        let live = true;
        const timer = setTimeout(
            () => {
                setLoadError(null);
                fetch(`${BASE_URL}/pim-attributes?platform=${row.platform}&q=${encodeURIComponent(search.trim())}`, {
                    headers: { Accept: 'application/json' },
                })
                    .then((res) => {
                        if (!res.ok) throw new Error(`โหลดแอตทริบิวต์ PIM ไม่สำเร็จ (${res.status})`);
                        return res.json() as Promise<PimAttribute[]>;
                    })
                    .then((next) => live && setRows(next))
                    .catch((e: unknown) => live && setLoadError(e instanceof Error ? e.message : 'โหลดไม่สำเร็จ'));
            },
            search ? 300 : 0,
        );
        return () => {
            live = false;
            clearTimeout(timer);
        };
    }, [row.platform, search]);

    return (
        <div style={{ display: 'flex', flexDirection: 'column', height: '100%', minHeight: 0 }}>
            <div
                style={{
                    padding: '0.75rem',
                    borderBottom: '1px solid var(--sapGroup_ContentBorderColor)',
                    display: 'flex',
                    flexDirection: 'column',
                    gap: '0.5rem',
                }}
            >
                <Title level="H6" size="H6">
                    เลือกแอตทริบิวต์ PIM
                </Title>
                <Input
                    style={{ width: '100%' }}
                    placeholder="ค้นหาแอตทริบิวต์ PIM / รหัส"
                    value={search}
                    onInput={(e) => setSearch(e.target.value ?? '')}
                    icon={<Icon name="search" />}
                />
            </div>
            <div style={{ flex: 1, minHeight: 0, maxHeight: 420, overflowY: 'auto' }}>
                {loadError ? (
                    <div style={{ padding: '0.75rem' }}>
                        <FioriMessageStrip severity="error">{loadError}</FioriMessageStrip>
                    </div>
                ) : rows === null ? (
                    <div style={{ display: 'flex', justifyContent: 'center', padding: '1.5rem' }}>
                        <BusyIndicator active delay={0} size="M" />
                    </div>
                ) : rows.length === 0 ? (
                    <div style={{ padding: '1rem' }}>
                        <Caption>ไม่พบ "{search.trim()}"</Caption>
                    </div>
                ) : (
                    <>
                        {rows.map((a) => {
                            const here = boundHere(a);
                            return (
                                <div
                                    key={a.id}
                                    className={[pickerStyles.searchResult, picked?.id === a.id ? pickerStyles.nodeSelected : '']
                                        .filter(Boolean)
                                        .join(' ')}
                                    onClick={() => onPick(a)}
                                >
                                    <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', flexWrap: 'wrap' }}>
                                        <Body>{a.name}</Body>
                                        <Caption mono>{a.code}</Caption>
                                        <Caption>· {a.type}</Caption>
                                        {here && (
                                            <ObjectStatus state="Positive" icon={<Icon name="sys-enter-2" />}>
                                                แมพกับแอตทริบิวต์นี้แล้ว
                                            </ObjectStatus>
                                        )}
                                    </div>
                                    {a.binding && !here && (
                                        <Caption block>
                                            ตอนนี้ส่งไป {option.label}: {a.binding.label} — บันทึกแล้วจะย้ายมาแมพกับ {row.attribute_name}
                                        </Caption>
                                    )}
                                </div>
                            );
                        })}
                        {rows.length >= 50 && (
                            <div style={{ padding: '0.5rem 1rem' }}>
                                <Caption>แสดง 50 รายการแรก — พิมพ์ค้นหาเพื่อหาตัวอื่น</Caption>
                            </div>
                        )}
                    </>
                )}
            </div>
        </div>
    );
}
