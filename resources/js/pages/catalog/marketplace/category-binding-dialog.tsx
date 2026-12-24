import { FioriMessageStrip } from '@/components/fiori-form';
import { FioriMessageBox } from '@/components/fiori-message-box';
import pickerStyles from '@/components/marketplace-category-picker.module.css';
import { xsrfToken } from '@/lib/csrf';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/lightbulb.js';
import '@ui5/webcomponents-icons/dist/navigation-left-arrow.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-right.js';
import '@ui5/webcomponents-icons/dist/sys-enter-2.js';
import {
    Bar,
    BusyIndicator,
    Button,
    Dialog,
    Icon,
    Input,
    Label,
    ObjectStatus,
    SegmentedButton,
    SegmentedButtonItem,
    Title,
} from '@ui5/webcomponents-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';

import { Body, Caption } from './marketplace-ui';

export type BindingPlatform = 'lazada' | 'shopee' | 'tiktok' | 'woocommerce';

export interface PlatformOption {
    value: BindingPlatform;
    label: string;
    /** edit_category_mapping_{platform} */
    can_edit: boolean;
}

export interface GroupRow {
    id: number;
    code: string;
    name: string;
    category: string | null;
    subcategory: string | null;
    products_count: number;
    is_active: boolean;
    /** per platform: the bound leaf category, null when not bound */
    bindings: Record<BindingPlatform, { id: number; name: string | null } | null>;
    updated_at: string | null;
    updated_by: string | null;
}

export const BASE_URL = '/catalog/marketplace/category-binding';

/** CategoryAttributeSync's answer */
export interface AttributesSync {
    ok: boolean;
    count: number;
    mandatory: number;
    message: string | null;
}

/** ดึงแอตทริบิวต์ of one platform category (a read from the platform) — never rejects */
export async function fetchCategoryAttributes(platform: string, categoryId: number): Promise<AttributesSync> {
    try {
        const res = await fetch(`${BASE_URL}/platform-categories/${platform}/sync-attributes`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify({ platform_category_id: categoryId }),
        });
        const body = (await res.json().catch(() => ({}))) as Partial<AttributesSync>;
        return {
            ok: res.ok && !!body.ok,
            count: body.count ?? 0,
            mandatory: body.mandatory ?? 0,
            message: body.message ?? (res.ok ? null : `(${res.status})`),
        };
    } catch (e) {
        return { ok: false, count: 0, mandatory: 0, message: e instanceof Error ? e.message : 'ดึงไม่สำเร็จ' };
    }
}

interface Node {
    id: number;
    name: string;
    is_leaf: boolean;
}

interface Picked {
    id: number;
    name: string;
    /** the parents' names, for context */
    trail: string;
}

const getJson = <T,>(url: string): Promise<T> =>
    fetch(url, { headers: { Accept: 'application/json' } }).then((res) => {
        if (!res.ok) throw new Error(`โหลดไม่สำเร็จ (${res.status})`);
        return res.json() as Promise<T>;
    });
const treeUrl = (platform: BindingPlatform, what: 'children' | 'search' | 'path') => `${BASE_URL}/platform-categories/${platform}/${what}`;

/** CategorySuggestions' answer: the platform's suggestions for a few of the group's products */
interface Suggestions {
    data: { category_id: number; name: string | null; path: string | null; hits: number }[];
    asked: number;
    answered: number;
    message: string | null;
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
    return res.status === 403 ? 'ไม่มีสิทธิ์แมพหมวดหมู่ของแพลตฟอร์มนี้' : `บันทึกไม่สำเร็จ (${res.status})`;
}

/**
 * จัดการ of ผูกหมวดหมู่สินค้า: pick the platform first, then the PIM product group's info on the
 * left and the platform's category tree on the right (browse level by level, or search a leaf);
 * บันทึก binds the group to the leaf picked.
 */
export function CategoryBindingDialog({
    group,
    platforms,
    onClose,
    onSaved,
}: {
    group: GroupRow | null;
    platforms: PlatformOption[];
    onClose: () => void;
    onSaved: (group: GroupRow) => void;
}) {
    const [platform, setPlatform] = useState<BindingPlatform | null>(null);
    const [picked, setPicked] = useState<Picked | null>(null);
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [confirmUnbind, setConfirmUnbind] = useState(false);
    /** ดึงแอตทริบิวต์ of the category just saved (Lazada / Shopee / TikTok) */
    const [fetched, setFetched] = useState<{ platform: BindingPlatform; categoryId: number; name: string; result: AttributesSync } | null>(null);
    const [refetching, setRefetching] = useState(false);

    // a new group: start over, the platform not chosen yet
    useEffect(() => {
        setPlatform(null);
        setPicked(null);
        setError(null);
        setFetched(null);
    }, [group?.id]);

    if (!group) return null;

    const option = platforms.find((p) => p.value === platform) ?? null;
    const current = platform ? group.bindings[platform] : null;
    const changed = !!picked && picked.id !== current?.id;

    /** binds the picked leaf, or (null) ยกเลิกการแมพ */
    const save = async (categoryId: number | null) => {
        if (!platform || saving) return;
        setSaving(true);
        setError(null);
        try {
            const res = await fetch(`${BASE_URL}/${group.id}`, {
                method: 'PUT',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({ platform, platform_category_id: categoryId }),
            });
            if (!res.ok) throw new Error(await readError(res));
            const body = (await res.json()) as { group: GroupRow; attributes_sync: AttributesSync | null };
            onSaved(body.group);
            setFetched(
                body.attributes_sync && categoryId !== null
                    ? { platform, categoryId, name: picked?.name ?? `#${categoryId}`, result: body.attributes_sync }
                    : null,
            );
            setPicked(null);
        } catch (e) {
            setError(e instanceof Error ? e.message : 'บันทึกไม่สำเร็จ');
        } finally {
            setSaving(false);
            setConfirmUnbind(false);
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
                        ผูกหมวดหมู่สินค้า — {group.name}
                    </Title>
                    <Button design="Transparent" icon="decline" accessibleName="ปิด" onClick={onClose} />
                </div>
            }
            footer={
                <Bar
                    design="Footer"
                    startContent={
                        picked && changed ? (
                            <Caption>
                                จะแมพเป็น: {picked.trail ? `${picked.trail} > ` : ''}
                                {picked.name}
                            </Caption>
                        ) : undefined
                    }
                    endContent={
                        <>
                            {current && option?.can_edit && (
                                <Button design="Negative" disabled={saving} onClick={() => setConfirmUnbind(true)}>
                                    ยกเลิกการแมพ
                                </Button>
                            )}
                            <Button
                                design="Emphasized"
                                disabled={!changed || !option?.can_edit || saving}
                                onClick={() => picked && void save(picked.id)}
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
                <div style={{ display: 'flex', alignItems: 'center', gap: '0.75rem', flexWrap: 'wrap' }}>
                    <Label showColon={false} style={{ fontWeight: 600 }}>
                        แพลตฟอร์ม
                    </Label>
                    <SegmentedButton
                        accessibleName="แพลตฟอร์ม"
                        onSelectionChange={(e) => {
                            const value = (e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.value as BindingPlatform | undefined;
                            if (!value || value === platform) return;
                            setPlatform(value);
                            setPicked(null);
                            setError(null);
                            setFetched(null);
                        }}
                    >
                        {platforms.map((p) => (
                            <SegmentedButtonItem key={p.value} data-value={p.value} selected={platform === p.value}>
                                {p.label}
                            </SegmentedButtonItem>
                        ))}
                    </SegmentedButton>
                </div>
                {error && <FioriMessageStrip severity="error">{error}</FioriMessageStrip>}
                {fetched && fetched.platform === platform && (
                    <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
                        <div style={{ flex: 1 }}>
                            <FioriMessageStrip severity={fetched.result.ok ? 'success' : 'warning'}>
                                {fetched.result.ok
                                    ? `ดึงแอตทริบิวต์ของหมวด ${fetched.name} มาแล้ว ${fetched.result.count} ตัว (บังคับ ${fetched.result.mandatory}) — ไปแมพต่อได้ที่หน้า ผูกแอตทริบิวต์สินค้า`
                                    : `บันทึกหมวดหมู่แล้ว แต่ดึงแอตทริบิวต์ของหมวด ${fetched.name} ไม่สำเร็จ — ${fetched.result.message ?? ''}`}
                            </FioriMessageStrip>
                        </div>
                        {!fetched.result.ok && (
                            <Button
                                design="Transparent"
                                disabled={refetching}
                                onClick={() => {
                                    setRefetching(true);
                                    void fetchCategoryAttributes(fetched.platform, fetched.categoryId)
                                        .then((result) => setFetched((prev) => (prev ? { ...prev, result } : prev)))
                                        .finally(() => setRefetching(false));
                                }}
                            >
                                {refetching ? 'กำลังดึง…' : 'ดึงอีกครั้ง'}
                            </Button>
                        )}
                    </div>
                )}
                {option && !option.can_edit && (
                    <FioriMessageStrip severity="warning">คุณไม่มีสิทธิ์แมพหมวดหมู่ของ {option.label} — ดูได้อย่างเดียว</FioriMessageStrip>
                )}
                <div style={{ display: 'grid', gridTemplateColumns: 'minmax(16rem, 1fr) 2fr', gap: '1rem', minHeight: 420 }}>
                    <GroupInfo group={group} platforms={platforms} />
                    <div style={panelStyle}>
                        {platform && option ? (
                            <PlatformTree
                                key={`${group.id}-${platform}-${current?.id ?? 0}`}
                                platform={platform}
                                label={option.label}
                                groupId={group.id}
                                canSuggest={option.can_edit && platform !== 'woocommerce' && group.products_count > 0}
                                currentId={current?.id ?? null}
                                picked={picked}
                                onPick={setPicked}
                            />
                        ) : (
                            <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', height: '100%', padding: '2rem' }}>
                                <Caption>เลือกแพลตฟอร์มด้านบนก่อน แล้วเลือกหมวดหมู่ของแพลตฟอร์มนั้นที่นี่</Caption>
                            </div>
                        )}
                    </div>
                </div>
            </div>
            <FioriMessageBox
                open={confirmUnbind}
                title="ยกเลิกการแมพ"
                severity="warning"
                destructive
                confirmLabel="ยกเลิกการแมพ"
                cancelLabel="ไม่ใช่"
                confirmLoading={saving}
                onConfirm={() => void save(null)}
                onCancel={() => setConfirmUnbind(false)}
            >
                ยกเลิกการแมพ "{group.name}" กับหมวดหมู่ {option?.label} ({current?.name ?? `#${current?.id}`})? สินค้าในกลุ่มนี้จะไม่มีหมวดหมู่ของ{' '}
                {option?.label} จนกว่าจะแมพใหม่
            </FioriMessageBox>
        </Dialog>
    );
}

const panelStyle = {
    border: '1px solid var(--sapGroup_ContentBorderColor)',
    borderRadius: 'var(--sapElement_BorderCornerRadius)',
    minWidth: 0,
    display: 'flex',
    flexDirection: 'column' as const,
};

/** the left side: what the PIM product group is, and where it is bound already */
function GroupInfo({ group, platforms }: { group: GroupRow; platforms: PlatformOption[] }) {
    const field = (label: string, value: ReactNode) => (
        <div style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem' }}>
            <Label showColon={false}>{label}</Label>
            {value}
        </div>
    );
    return (
        <div style={{ ...panelStyle, padding: '1rem', gap: '0.875rem' }}>
            <Title level="H6" size="H6">
                กลุ่มสินค้า PIM
            </Title>
            {field('กลุ่มสินค้า', <Body style={{ fontWeight: 600 }}>{group.name}</Body>)}
            {field('รหัส', <Caption mono>{group.code}</Caption>)}
            {field('หมวดหมู่ / หมวดหมู่ย่อย', <Body>{[group.category, group.subcategory].filter(Boolean).join(' > ') || '—'}</Body>)}
            {field('จำนวนสินค้า', <Body>{group.products_count.toLocaleString('th-TH')}</Body>)}
            {field('สถานะ', <ObjectStatus state={group.is_active ? 'Positive' : 'None'}>{group.is_active ? 'ใช้งาน' : 'ไม่ใช้งาน'}</ObjectStatus>)}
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
                    ผูกไว้แล้ว
                </Label>
                {platforms.map((p) => {
                    const bound = group.bindings[p.value];
                    return (
                        <div key={p.value} style={{ display: 'flex', flexDirection: 'column' }}>
                            <Caption>{p.label}</Caption>
                            {bound ? <Body>{bound.name ?? `#${bound.id}`}</Body> : <ObjectStatus state="Critical">ยังไม่แมพ</ObjectStatus>}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}

/**
 * The right side: the platform's category tree a level at a time (its trail above it), or a search
 * of its leaf categories. Only a leaf can be picked — a product goes up under a leaf category.
 */
function PlatformTree({
    platform,
    label,
    groupId,
    canSuggest,
    currentId,
    picked,
    onPick,
}: {
    platform: BindingPlatform;
    label: string;
    groupId: number;
    /** แนะนำหมวดหมู่ asks the platform (Lazada / Shopee / TikTok) about a few of the group's products */
    canSuggest: boolean;
    currentId: number | null;
    picked: Picked | null;
    onPick: (picked: Picked) => void;
}) {
    const [trail, setTrail] = useState<{ id: number; name: string }[]>([]);
    const [nodes, setNodes] = useState<Node[]>([]);
    const [loading, setLoading] = useState(true);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [search, setSearch] = useState('');
    const [results, setResults] = useState<{ id: number; name: string; parent_name: string | null }[]>([]);
    const [searching, setSearching] = useState(false);
    const [currentPath, setCurrentPath] = useState<string | null>(null);
    const [suggesting, setSuggesting] = useState(false);
    const [suggestions, setSuggestions] = useState<Suggestions | null>(null);
    const request = useRef(0);

    const suggest = async () => {
        setSuggesting(true);
        try {
            const res = await fetch(`${BASE_URL}/${groupId}/suggestions/${platform}`, { headers: { Accept: 'application/json' } });
            if (res.ok) {
                setSuggestions((await res.json()) as Suggestions);
            } else {
                const message = await readError(res);
                setSuggestions({ data: [], asked: 0, answered: 0, message: res.status === 403 ? `ไม่มีสิทธิ์แมพหมวดหมู่ของ ${label}` : message });
            }
        } catch {
            setSuggestions({ data: [], asked: 0, answered: 0, message: 'เชื่อมต่อไม่สำเร็จ' });
        } finally {
            setSuggesting(false);
        }
    };

    const open = async (path: { id: number; name: string }[]) => {
        const ticket = ++request.current;
        setLoading(true);
        setLoadError(null);
        try {
            const parent = path[path.length - 1]?.id;
            const kids = await getJson<Node[]>(`${treeUrl(platform, 'children')}${parent ? `?parent_id=${parent}` : ''}`);
            if (ticket !== request.current) return;
            setTrail(path);
            setNodes(kids);
        } catch (e) {
            if (ticket === request.current) setLoadError(e instanceof Error ? e.message : 'โหลดไม่สำเร็จ');
        } finally {
            if (ticket === request.current) setLoading(false);
        }
    };

    // start where the group is bound (its leaf's level), else at the top
    useEffect(() => {
        let live = true;
        (async () => {
            if (!currentId) {
                setCurrentPath(null);
                await open([]);
                return;
            }
            try {
                const path = await getJson<{ id: number; name: string }[]>(`${treeUrl(platform, 'path')}?id=${currentId}`);
                if (!live) return;
                setCurrentPath(path.map((n) => n.name).join(' > ') || null);
                await open(path.slice(0, -1));
            } catch {
                if (live) await open([]);
            }
        })();
        return () => {
            live = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps -- once per platform / group (the parent keys it)
    }, []);

    useEffect(() => {
        const q = search.trim();
        if (q === '') {
            setResults([]);
            setSearching(false);
            return;
        }
        setSearching(true);
        const timer = setTimeout(() => {
            getJson<{ id: number; name: string; parent_name: string | null }[]>(`${treeUrl(platform, 'search')}?q=${encodeURIComponent(q)}`)
                .then(setResults)
                .catch(() => setResults([]))
                .finally(() => setSearching(false));
        }, 300);
        return () => clearTimeout(timer);
    }, [platform, search]);

    const selectedId = picked?.id ?? currentId;
    const trailText = trail.map((n) => n.name).join(' > ');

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
                <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', flexWrap: 'wrap' }}>
                    <Title level="H6" size="H6">
                        หมวดหมู่ {label}
                    </Title>
                    {currentId ? (
                        <ObjectStatus state="Positive" icon={<Icon name="sys-enter-2" />}>
                            แมพแล้ว{currentPath ? `: ${currentPath}` : ''}
                        </ObjectStatus>
                    ) : (
                        <ObjectStatus state="Critical">ยังไม่แมพ</ObjectStatus>
                    )}
                    {canSuggest && (
                        <Button
                            design="Transparent"
                            icon="lightbulb"
                            style={{ marginInlineStart: 'auto' }}
                            disabled={suggesting}
                            tooltip={`ให้ ${label} แนะนำหมวดหมู่จากชื่อ (และรูป) ของสินค้าในกลุ่มนี้ สูงสุด 3 ตัว`}
                            onClick={() => void suggest()}
                        >
                            {suggesting ? 'กำลังขอคำแนะนำ…' : 'แนะนำหมวดหมู่'}
                        </Button>
                    )}
                </div>
                {suggestions && (
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
                        <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
                            <Caption>
                                {suggestions.data.length > 0
                                    ? `หมวดหมู่ที่ ${label} แนะนำ (จากสินค้า ${suggestions.answered} ตัวในกลุ่ม) — กดเพื่อเลือก`
                                    : `${label} ไม่ได้แนะนำหมวดหมู่`}
                            </Caption>
                            <Button
                                design="Transparent"
                                icon="decline"
                                tooltip="ปิดคำแนะนำ"
                                style={{ marginInlineStart: 'auto' }}
                                onClick={() => setSuggestions(null)}
                            />
                        </div>
                        {suggestions.data.length === 0 ? (
                            <FioriMessageStrip severity="warning">{suggestions.message ?? 'ไม่มีหมวดหมู่แนะนำ'}</FioriMessageStrip>
                        ) : (
                            <div
                                style={{ maxHeight: 160, overflowY: 'auto', border: '1px solid var(--sapGroup_ContentBorderColor)', borderRadius: 8 }}
                            >
                                {suggestions.data.map((s) => {
                                    const trail = s.path?.split(' > ').slice(0, -1).join(' > ') ?? '';
                                    return (
                                        <div
                                            key={s.category_id}
                                            className={[pickerStyles.searchResult, s.category_id === selectedId ? pickerStyles.nodeSelected : '']
                                                .filter(Boolean)
                                                .join(' ')}
                                            onClick={() => onPick({ id: s.category_id, name: s.name ?? `#${s.category_id}`, trail })}
                                        >
                                            <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
                                                <Body>{s.name ?? `#${s.category_id}`}</Body>
                                                {suggestions.answered > 1 && (
                                                    <ObjectStatus state={s.hits === suggestions.answered ? 'Positive' : 'None'}>
                                                        {s.hits}/{suggestions.answered} สินค้า
                                                    </ObjectStatus>
                                                )}
                                            </div>
                                            {trail && <Caption block>{trail}</Caption>}
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                )}
                <Input
                    style={{ width: '100%' }}
                    placeholder={`ค้นหาหมวดหมู่ย่อยสุดของ ${label}`}
                    value={search}
                    onInput={(e) => setSearch(e.target.value ?? '')}
                    icon={<Icon name="search" />}
                />
            </div>
            <div style={{ flex: 1, minHeight: 0, maxHeight: 360, overflowY: 'auto' }}>
                {search.trim() !== '' ? (
                    searching ? (
                        <Centered>
                            <BusyIndicator active delay={0} size="M" />
                        </Centered>
                    ) : results.length === 0 ? (
                        <Centered>
                            <Caption>ไม่พบหมวดหมู่ "{search.trim()}"</Caption>
                        </Centered>
                    ) : (
                        results.map((r) => (
                            <div
                                key={r.id}
                                className={[pickerStyles.searchResult, r.id === selectedId ? pickerStyles.nodeSelected : '']
                                    .filter(Boolean)
                                    .join(' ')}
                                onClick={() => onPick({ id: r.id, name: r.name, trail: r.parent_name ?? '' })}
                            >
                                <Body>{r.name}</Body>
                                {r.parent_name && <Caption block>{r.parent_name}</Caption>}
                            </div>
                        ))
                    )
                ) : (
                    <>
                        {trail.length > 0 && (
                            <div
                                style={{
                                    display: 'flex',
                                    alignItems: 'center',
                                    gap: '0.25rem',
                                    padding: '0.25rem 0.5rem',
                                    borderBottom: '1px solid var(--sapGroup_ContentBorderColor)',
                                }}
                            >
                                <Button
                                    design="Transparent"
                                    icon="navigation-left-arrow"
                                    disabled={loading}
                                    onClick={() => void open(trail.slice(0, -1))}
                                >
                                    ย้อนกลับ
                                </Button>
                                <Caption>{trailText}</Caption>
                            </div>
                        )}
                        {loading ? (
                            <Centered>
                                <BusyIndicator active delay={0} size="M" />
                            </Centered>
                        ) : loadError ? (
                            <div style={{ padding: '0.75rem' }}>
                                <FioriMessageStrip severity="error">{loadError}</FioriMessageStrip>
                            </div>
                        ) : nodes.length === 0 ? (
                            <Centered>
                                <Caption>ไม่มีหมวดหมู่ — ซิงค์หมวดหมู่ของ {label} ก่อน</Caption>
                            </Centered>
                        ) : (
                            nodes.map((node) => (
                                <div
                                    key={node.id}
                                    className={[pickerStyles.node, node.id === selectedId ? pickerStyles.nodeSelected : ''].filter(Boolean).join(' ')}
                                    onClick={() =>
                                        node.is_leaf
                                            ? onPick({ id: node.id, name: node.name, trail: trailText })
                                            : void open([...trail, { id: node.id, name: node.name }])
                                    }
                                >
                                    <span>{node.name}</span>
                                    {!node.is_leaf && <Icon name="slim-arrow-right" style={{ width: '1rem', height: '1rem', flexShrink: 0 }} />}
                                </div>
                            ))
                        )}
                    </>
                )}
            </div>
        </div>
    );
}

function Centered({ children }: { children: ReactNode }) {
    return <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'center', padding: '2rem' }}>{children}</div>;
}
