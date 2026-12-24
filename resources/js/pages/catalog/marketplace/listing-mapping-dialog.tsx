import { CategoryPicker, type CategoryOption } from '@/components/catalog/category-picker';
import { PimBrandPicker, type PimBrandOption } from '@/components/catalog/pim-brand-picker';
import { FioriMessageStrip } from '@/components/fiori-form';
import { xsrfToken } from '@/lib/csrf';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/undo.js';
import {
    Bar,
    BusyIndicator,
    Button,
    Dialog,
    Form,
    FormGroup,
    FormItem,
    Input,
    Label,
    MessageItem,
    MessageView,
    MessageViewButton,
    ResponsivePopover,
    Tab,
    TabContainer,
    Text,
    Title,
    type MessageViewDomRef,
} from '@ui5/webcomponents-react';
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';

import { ListingAttributeMapping, type AttributeSectionHandle, type Message, type Severity } from './listing-attribute-mapping';
import styles from './listing-mapping-dialog.module.css';
import { ProductSearch, type ProductOption } from './product-matching-link-dialog';

export interface MappingListing {
    id: number;
    name: string | null;
    seller_sku: string | null;
    item_id: string;
    platform_label: string | null;
    shop: string | null;
}

interface BoundCategory {
    id: number;
    name: string;
    path: string;
}

interface BoundBrand {
    id: number;
    name: string;
}

interface LinkedProduct {
    id: number;
    sku: string;
    name: string | null;
    /** a bundle component's quantity */
    quantity: number | null;
}

interface Mapping {
    platform: string;
    product: {
        seller_sku: string | null;
        item_id: string;
        /** '' for an item with a single SKU */
        variant_id: string;
        /** null: not linked to PIM */
        link: {
            type: 'single' | 'bundle';
            pack_quantity: number | null;
            match_method: string | null;
            products: LinkedProduct[];
        } | null;
        can_edit: boolean;
    };
    /** false: WooCommerce — its category / brand bindings are per site, edited on its own mapping page */
    editable: boolean;
    fetch_error: string | null;
    category: {
        id: string | null;
        name: string | null;
        /** the same node in PIM's copy of the platform's tree; null: not synced */
        synced: { id: string; name: string; path: string; is_leaf: boolean } | null;
        bound: BoundCategory[];
        can_edit: boolean;
    };
    brand: {
        id: string | null;
        name: string | null;
        synced: { id: string; name: string } | null;
        bound: BoundBrand[];
        can_edit: boolean;
    };
}

interface Moved {
    id: number;
    name: string;
    from: number;
}

type Part = 'product' | 'category' | 'brand';
type DialogTab = 'general' | 'attributes';

const URL_BASE = '/catalog/marketplace/listing-search';
const MAX_PACK = 9999;
const MESSAGES_BUTTON_ID = 'listing-mapping-messages';

const TABS: { value: DialogTab; label: string }[] = [
    { value: 'general', label: 'ทั่วไป' },
    { value: 'attributes', label: 'แอตทริบิวต์ / Payload' },
];

const PART_LABEL: Record<Part, string> = { product: 'รหัสสินค้า', category: 'หมวดหมู่', brand: 'แบรนด์' };
const GENERAL = 'ทั่วไป';
/** highest first — the messages button shows the highest one (Error > Warning > Success > Information) */
const SEVERITY_ORDER: Severity[] = ['Negative', 'Critical', 'Positive', 'Information'];

const MATCH_LABEL: Record<string, string> = {
    auto_sku: 'จับคู่อัตโนมัติจาก SKU',
    manual: 'ผูกเอง',
    pushed: 'ผูกตอนส่งจาก PIM',
    suggested: 'ยอมรับคำแนะนำ',
    bundle: 'ชุดรวม (ผูกเอง)',
};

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

/** the platform's "no brand" placeholder (Shopee reports it as "NoBrand", id 0) */
const isNoBrand = (name: string | null) => !!name && /^no[\s_-]*brand$/i.test(name.trim());

const sameIds = (a: { id: number }[], b: { id: number }[]) => a.length === b.length && a.every((x) => b.some((y) => y.id === x.id));

/** why the category cannot be bound (null: it can) */
function categoryProblem(data: Mapping): string | null {
    if (!data.editable) return null;
    if (!data.category.id) return 'ไม่รู้หมวดหมู่ของสินค้านี้บนแพลตฟอร์ม';
    if (!data.category.synced) return 'หมวดหมู่นี้ยังไม่มีในระบบ — ซิงค์หมวดหมู่ของแพลตฟอร์มก่อน จึงจะผูกได้';
    if (!data.category.synced.is_leaf) return 'ไม่ใช่หมวดหมู่ย่อยสุด (leaf) — ผูกได้เฉพาะ leaf';
    return null;
}

/** why the brand cannot be bound (null: it can) */
function brandProblem(data: Mapping): string | null {
    if (!data.editable) return null;
    if (!data.brand.id && !data.brand.name) return 'ไม่รู้แบรนด์ของสินค้านี้บนแพลตฟอร์ม';
    if (!data.brand.synced && isNoBrand(data.brand.name)) return 'สินค้านี้ไม่มีแบรนด์บนแพลตฟอร์ม (No Brand) — ไม่มีแบรนด์ให้ผูก';
    if (!data.brand.synced) return 'แบรนด์นี้ยังไม่มีในระบบ — ซิงค์แบรนด์ของแพลตฟอร์มก่อน จึงจะผูกได้';
    return null;
}

/**
 * "จัดการ" of one marketplace listing (ค้นหารายการสินค้ามาร์เกตเพลส), laid out as the Fiori
 * "Dialog with Message Popover" (sap.m.sample.DialogWithMessagePopover): one two-column form per
 * part — product codes, category, brand — the marketplace on the left, the PIM product / categories /
 * brands bound to it on the right; one Save for every part changed, and its outcome (plus what cannot
 * be bound and why) in the message popover of the footer.
 *
 * The product is the listing's own link (as on the จับคู่สินค้า page); category and brand are the
 * same bindings as the per-platform category / brand mapping pages. See MarketplaceListingMappingController.
 * The แอตทริบิวต์ / Payload tab: ListingAttributeMapping.
 */
export function ListingMappingDialog({
    listing,
    onClose,
    onSaved,
}: {
    listing: MappingListing | null;
    onClose: () => void;
    /** after any successful save (the page may show stale data) */
    onSaved?: () => void;
}) {
    const [data, setData] = useState<Mapping | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    // ---- the right side as edited, not saved yet ----
    const [categories, setCategories] = useState<BoundCategory[]>([]);
    const [brands, setBrands] = useState<BoundBrand[]>([]);
    // the product to link (null: none chosen) — saved as one product, a pack of `pack`
    const [product, setProduct] = useState<ProductOption | null>(null);
    const [pack, setPack] = useState(1);
    // the link is to be removed on Save
    const [unlinking, setUnlinking] = useState(false);
    const [saving, setSaving] = useState(false);
    // the dialog opens on what is bound (Info); the pencil turns on editing, Save / Cancel turn it off
    const [editing, setEditing] = useState(false);
    // what the last Save did (and what stopped it)
    const [saveMessages, setSaveMessages] = useState<Message[]>([]);
    const [messagesOpen, setMessagesOpen] = useState(false);
    // remounts a picker after an option is added, so it is empty again
    const [pickerKey, setPickerKey] = useState(0);
    const controller = useRef<AbortController | null>(null);
    const messageView = useRef<MessageViewDomRef>(null);
    // ---- the แอตทริบิวต์ / Payload tabs (their own data and edits) ----
    const [tab, setTab] = useState<DialogTab>('general');
    const [attrDirty, setAttrDirty] = useState(false);
    const [attrMessages, setAttrMessages] = useState<Message[]>([]);
    const attributeSection = useRef<AttributeSectionHandle>(null);

    const resetProduct = useCallback((mapping: Mapping) => {
        const link = mapping.product.link;
        const single = link?.type === 'single' ? link.products[0] : undefined;
        setProduct(single ? { id: single.id, sku: single.sku, name: single.name } : null);
        setPack(link?.type === 'single' ? (link.pack_quantity ?? 1) : 1);
        setUnlinking(false);
    }, []);

    useEffect(() => {
        controller.current?.abort();
        setData(null);
        setError(null);
        setSaveMessages([]);
        setMessagesOpen(false);
        setSaving(false);
        setEditing(false);
        setTab('general');
        setAttrDirty(false);
        setAttrMessages([]);
        if (!listing) return;
        const ctrl = new AbortController();
        controller.current = ctrl;
        setLoading(true);
        fetch(`${URL_BASE}/listings/${listing.id}/mapping`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            signal: ctrl.signal,
        })
            .then(async (res) => {
                if (!res.ok) throw new Error(await readError(res));
                return res.json() as Promise<Mapping>;
            })
            .then((mapping) => {
                setData(mapping);
                resetProduct(mapping);
                setCategories(mapping.category.bound);
                setBrands(mapping.brand.bound);
            })
            .catch((e: unknown) => {
                if (e instanceof DOMException && e.name === 'AbortError') return;
                setError(e instanceof Error ? e.message : 'โหลดข้อมูลไม่สำเร็จ');
            })
            .finally(() => {
                if (controller.current === ctrl) setLoading(false);
            });
        return () => ctrl.abort();
    }, [listing, resetProduct]);

    const link = data?.product.link ?? null;
    const linkedSingle = link?.type === 'single' ? link.products[0] : undefined;
    const packValid = Number.isInteger(pack) && pack >= 1 && pack <= MAX_PACK;
    const dirty: Record<Part, boolean> = {
        product: unlinking
            ? link !== null
            : product !== null && (!linkedSingle || linkedSingle.id !== product.id || (link?.pack_quantity ?? 1) !== pack),
        category: data ? !sameIds(categories, data.category.bound) : false,
        brand: data ? !sameIds(brands, data.brand.bound) : false,
    };
    const anyDirty = dirty.product || dirty.category || dirty.brand || attrDirty;

    // what cannot be done here and why — shown in the popover with the last Save's outcome
    const stateMessages = useMemo<Message[]>(() => {
        if (!data) return [];
        const list: Message[] = [];
        if (data.fetch_error) {
            list.push({ type: 'Critical', group: GENERAL, title: 'ดึงรายละเอียดของสินค้าจากแพลตฟอร์มไม่สำเร็จ', description: data.fetch_error });
        }
        if (!data.editable) {
            list.push({
                type: 'Information',
                group: GENERAL,
                title: 'การผูกหมวดหมู่ / แบรนด์ของ WooCommerce แยกตามเว็บไซต์',
                description: 'แก้ที่หน้าจับคู่หมวดหมู่ / แบรนด์ WooCommerce',
            });
        }
        const category = categoryProblem(data);
        if (category) list.push({ type: 'Critical', group: PART_LABEL.category, title: category });
        const brand = brandProblem(data);
        // No Brand: nothing to bind, not a problem
        if (brand)
            list.push({ type: !data.brand.synced && isNoBrand(data.brand.name) ? 'Information' : 'Critical', group: PART_LABEL.brand, title: brand });
        if (!data.product.can_edit) {
            list.push({
                type: 'Information',
                group: PART_LABEL.product,
                title: 'ไม่มีสิทธิ์แก้การผูกสินค้า',
                description: 'ต้องมีสิทธิ์แก้ไขสินค้า',
            });
        }
        if (data.editable && !category && !data.category.can_edit) {
            list.push({ type: 'Information', group: PART_LABEL.category, title: 'ไม่มีสิทธิ์แก้การจับคู่หมวดหมู่ของแพลตฟอร์มนี้' });
        }
        if (data.editable && !brand && !data.brand.can_edit) {
            list.push({ type: 'Information', group: PART_LABEL.brand, title: 'ไม่มีสิทธิ์แก้การจับคู่แบรนด์ของแพลตฟอร์มนี้' });
        }
        return list;
    }, [data]);

    const messages = [...saveMessages, ...stateMessages, ...attrMessages];
    const highest = SEVERITY_ORDER.find((type) => messages.some((m) => m.type === type));
    const highestCount = messages.filter((m) => m.type === highest).length;

    const put = async (part: Part) => {
        if (!listing) throw new Error('ไม่มีรายการ');
        const body =
            part === 'product'
                ? { product_id: unlinking ? null : (product?.id ?? null), pack_quantity: unlinking ? null : pack }
                : part === 'category'
                  ? { category_ids: categories.map((c) => c.id) }
                  : { brand_ids: brands.map((b) => b.id) };
        const res = await fetch(`${URL_BASE}/listings/${listing.id}/mapping/${part}`, {
            method: 'PUT',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify(body),
        });
        if (!res.ok) throw new Error(await readError(res));
        return (await res.json()) as Mapping & { moved?: Moved[] };
    };

    /** every part changed, one after another; each part's outcome goes to the message popover */
    const save = async () => {
        if (!anyDirty || saving) return;
        if (dirty.product && !unlinking && !packValid) {
            setSaveMessages([
                { type: 'Negative', group: PART_LABEL.product, title: `จำนวนต่อแพ็กต้องเป็นจำนวนเต็ม 1–${MAX_PACK.toLocaleString('th-TH')}` },
            ]);
            setMessagesOpen(true);
            return;
        }
        setSaving(true);
        setMessagesOpen(false);
        const outcome: Message[] = [];
        let latest: Mapping | null = null;
        const saved = new Set<Part>();
        for (const part of (['product', 'category', 'brand'] as Part[]).filter((p) => dirty[p])) {
            try {
                const result = await put(part);
                latest = result;
                saved.add(part);
                const moved = result.moved ?? [];
                outcome.push({
                    type: 'Positive',
                    group: PART_LABEL[part],
                    title:
                        part === 'product'
                            ? unlinking
                                ? 'ยกเลิกการผูกสินค้าแล้ว'
                                : 'บันทึกการผูกสินค้าแล้ว'
                            : `บันทึกการผูก${PART_LABEL[part]}แล้ว`,
                    description:
                        part === 'product' && unlinking
                            ? 'การซิงค์ครั้งถัดไปอาจจับคู่อัตโนมัติอีกถ้า SKU ตรงกับ PIM'
                            : moved.length > 0
                              ? `ย้ายมาจากที่ผูกเดิม: ${moved.map((m) => `${m.name} (เดิม ${m.from})`).join(', ')}`
                              : undefined,
                });
            } catch (e) {
                outcome.push({
                    type: 'Negative',
                    group: PART_LABEL[part],
                    title: `บันทึก${PART_LABEL[part]}ไม่สำเร็จ`,
                    description: e instanceof Error ? e.message : undefined,
                });
            }
        }
        if (attrDirty && attributeSection.current) {
            const result = await attributeSection.current.save();
            outcome.push(...result);
            if (result.some((m) => m.type === 'Positive')) onSaved?.();
        } else if (saved.has('product')) {
            // another product: other values to send
            attributeSection.current?.reload();
        }
        if (latest) {
            onSaved?.();
            // the parts saved take what the server now has; a part that failed keeps its edit
            setData(latest);
            if (saved.has('product')) resetProduct(latest);
            if (saved.has('category')) setCategories(latest.category.bound);
            if (saved.has('brand')) setBrands(latest.brand.bound);
        }
        setSaveMessages(outcome);
        setSaving(false);
        if (outcome.some((m) => m.type === 'Negative')) setMessagesOpen(true);
        // all saved: back to the Info view
        else setEditing(false);
    };

    /** Cancel while editing: the edits go, back to the Info view */
    const cancelEdit = () => {
        if (saving || !data) return;
        resetProduct(data);
        setCategories(data.category.bound);
        setBrands(data.brand.bound);
        setEditing(false);
    };

    const close = () => {
        if (saving) return;
        setMessagesOpen(false);
        onClose();
    };

    const canEditCategory = !!data && data.editable && !categoryProblem(data) && data.category.can_edit;
    const canEditBrand = !!data && data.editable && !brandProblem(data) && data.brand.can_edit;
    // something here the user may change: the pencil shows
    const canEdit = !!data && (data.product.can_edit || canEditCategory || canEditBrand);
    const editProduct = editing && !!data?.product.can_edit;
    const editCategory = editing && canEditCategory;
    const editBrand = editing && canEditBrand;

    return (
        <Dialog
            open={listing !== null}
            onClose={close}
            onBeforeClose={(e) => {
                // Esc while a save is running
                if (saving) e.preventDefault();
            }}
            className={styles.dialog}
            header={
                <Bar
                    startContent={<Title level="H5">{editing ? 'แก้ไขการผูกกับ PIM' : 'จัดการการผูกกับ PIM'}</Title>}
                    endContent={
                        canEdit &&
                        !editing &&
                        tab === 'general' && (
                            <Button design="Transparent" icon="edit" tooltip="แก้ไข" accessibleName="แก้ไข" onClick={() => setEditing(true)} />
                        )
                    }
                />
            }
            footer={
                <Bar
                    design="Footer"
                    startContent={
                        messages.length > 0 &&
                        highest && (
                            <MessageViewButton
                                id={MESSAGES_BUTTON_ID}
                                type={highest}
                                counter={highestCount}
                                accessibleName="ข้อความ"
                                tooltip="ข้อความ"
                                onClick={() => setMessagesOpen((open) => !open)}
                            />
                        )
                    }
                    endContent={
                        editing ? (
                            <>
                                <Button design="Emphasized" disabled={!anyDirty || saving || !data} onClick={() => void save()}>
                                    {saving ? 'กำลังบันทึก…' : 'บันทึก'}
                                </Button>
                                <Button design="Transparent" disabled={saving} onClick={cancelEdit}>
                                    ยกเลิก
                                </Button>
                            </>
                        ) : (
                            <Button design="Transparent" onClick={close}>
                                ปิด
                            </Button>
                        )
                    }
                />
            }
        >
            {error && <FioriMessageStrip severity="error">{error}</FioriMessageStrip>}

            {listing && (
                <TabContainer
                    collapsed
                    className={styles.tabs}
                    onTabSelect={(e) => {
                        const next = TABS[e.detail.tabIndex]?.value;
                        if (next) setTab(next);
                    }}
                >
                    {TABS.map((t) => (
                        <Tab key={t.value} text={t.label} selected={t.value === tab} />
                    ))}
                </TabContainer>
            )}

            {listing && (
                <div hidden={tab === 'general'}>
                    <ListingAttributeMapping
                        ref={attributeSection}
                        listingId={listing.id}
                        tab={tab === 'general' ? null : tab}
                        saving={saving}
                        onDirtyChange={setAttrDirty}
                        onMessages={setAttrMessages}
                    />
                </div>
            )}

            {tab !== 'general' ? null : loading ? (
                <div className={styles.loading}>
                    <BusyIndicator active size="M" text="กำลังโหลด…" />
                </div>
            ) : (
                data && (
                    <div className={styles.body}>
                        {/* ---- รหัสสินค้า ---- */}
                        <Form headerText={PART_LABEL.product} layout="S1 M2 L2 XL2" labelSpan="S12 M4 L4 XL4" className={styles.form}>
                            <FormGroup headerText="มาร์เก็ตเพลส">
                                <FormItem labelContent={<Label>ชื่อสินค้า</Label>}>
                                    <Text>{listing?.name || '—'}</Text>
                                </FormItem>
                                <FormItem labelContent={<Label>ร้านค้า</Label>}>
                                    <Text>{[listing?.platform_label, listing?.shop].filter(Boolean).join(' · ') || '—'}</Text>
                                </FormItem>
                                <FormItem labelContent={<Label>Seller SKU</Label>}>
                                    <Text className={styles.mono}>{data.product.seller_sku || '—'}</Text>
                                </FormItem>
                                <FormItem labelContent={<Label>itemId</Label>}>
                                    <Text className={styles.mono}>{data.product.item_id}</Text>
                                </FormItem>
                                <FormItem labelContent={<Label>modelId / skuId</Label>}>
                                    <Text className={styles.mono}>{data.product.variant_id || '—'}</Text>
                                </FormItem>
                            </FormGroup>
                            <FormGroup headerText="PIM ที่ใช้ผูก">
                                <FormItem labelContent={<Label>รหัสสินค้าใน PIM</Label>}>
                                    <div className={styles.stack}>
                                        {link === null ? (
                                            <Text>ยังไม่ได้ผูก</Text>
                                        ) : (
                                            <>
                                                <ul className={styles.list}>
                                                    {link.products.map((p) => (
                                                        <li key={p.id} className={`${styles.item} ${unlinking ? styles.removed : ''}`}>
                                                            <span className={styles.itemText}>
                                                                <Text className={styles.mono}>
                                                                    {p.sku}
                                                                    {link.type === 'bundle' && p.quantity ? ` × ${p.quantity}` : ''}
                                                                    {link.type === 'single' && link.pack_quantity && link.pack_quantity > 1
                                                                        ? ` (แพ็ก ${link.pack_quantity})`
                                                                        : ''}
                                                                </Text>
                                                                {p.name && p.name !== p.sku && <Label wrappingType="Normal">{p.name}</Label>}
                                                            </span>
                                                        </li>
                                                    ))}
                                                </ul>
                                                <Label wrappingType="Normal">
                                                    {link.type === 'bundle' ? 'ชุดรวม · ' : ''}
                                                    {(link.match_method && MATCH_LABEL[link.match_method]) ?? link.match_method ?? ''}
                                                </Label>
                                            </>
                                        )}
                                        {editProduct && link !== null && (
                                            <span>
                                                {unlinking ? (
                                                    <Button design="Transparent" icon="undo" disabled={saving} onClick={() => setUnlinking(false)}>
                                                        ไม่ยกเลิกการผูก
                                                    </Button>
                                                ) : (
                                                    <Button design="Transparent" icon="decline" disabled={saving} onClick={() => setUnlinking(true)}>
                                                        ยกเลิกการผูก
                                                    </Button>
                                                )}
                                            </span>
                                        )}
                                        {unlinking && <Label wrappingType="Normal">จะยกเลิกการผูกเมื่อกดบันทึก</Label>}
                                    </div>
                                </FormItem>
                                {editProduct && !unlinking && (
                                    <>
                                        <FormItem labelContent={<Label>สินค้า PIM</Label>}>
                                            <div className={styles.stack}>
                                                <ProductSearch
                                                    value={product}
                                                    onChange={setProduct}
                                                    placeholder="ค้นหา SKU หรือชื่อสินค้า (อย่างน้อย 2 ตัวอักษร)"
                                                />
                                                {link?.type === 'bundle' && (
                                                    <Label wrappingType="Normal">เลือกสินค้าแล้วบันทึก จะเปลี่ยนจากชุดรวมเป็นสินค้าเดียว</Label>
                                                )}
                                            </div>
                                        </FormItem>
                                        <FormItem labelContent={<Label>จำนวนต่อแพ็ก</Label>}>
                                            <Input
                                                type="Number"
                                                className={styles.pack}
                                                value={String(pack)}
                                                accessibleName="จำนวนต่อแพ็ก"
                                                title="จำนวนชิ้นของสินค้า PIM ต่อ 1 รายการบนมาร์เก็ตเพลส — 1 = ขายชิ้นเดียว"
                                                valueState={packValid ? 'None' : 'Negative'}
                                                valueStateMessage={<div>ต้องเป็นจำนวนเต็ม 1–{MAX_PACK.toLocaleString('th-TH')}</div>}
                                                onInput={(e) => setPack(Number(e.target.value))}
                                            />
                                        </FormItem>
                                    </>
                                )}
                            </FormGroup>
                        </Form>

                        {/* ---- หมวดหมู่ ---- */}
                        <Form headerText={PART_LABEL.category} layout="S1 M2 L2 XL2" labelSpan="S12 M4 L4 XL4" className={styles.form}>
                            <FormGroup headerText="มาร์เก็ตเพลส">
                                <FormItem labelContent={<Label>หมวดหมู่</Label>}>
                                    <Text>{data.category.synced?.name ?? data.category.name ?? '—'}</Text>
                                </FormItem>
                                <FormItem labelContent={<Label>ID</Label>}>
                                    <Text className={styles.mono}>{data.category.id ?? '—'}</Text>
                                </FormItem>
                                {data.category.synced?.path && (
                                    <FormItem labelContent={<Label>เส้นทาง</Label>}>
                                        <Text>{data.category.synced.path}</Text>
                                    </FormItem>
                                )}
                            </FormGroup>
                            <FormGroup headerText="PIM ที่ใช้ผูก">
                                <FormItem labelContent={<Label>หมวดหมู่ PIM</Label>}>
                                    <BoundList
                                        items={categories}
                                        emptyText={categoryProblem(data) ?? 'ยังไม่ได้ผูก'}
                                        removable={editCategory && !saving}
                                        onRemove={(id) => setCategories((prev) => prev.filter((c) => c.id !== id))}
                                        render={(c) => (
                                            <>
                                                <Text>{c.name}</Text>
                                                <Label wrappingType="Normal">{c.path}</Label>
                                            </>
                                        )}
                                    />
                                </FormItem>
                                {editCategory && (
                                    <FormItem labelContent={<Label>เพิ่ม</Label>}>
                                        <CategoryPicker
                                            key={`category-${pickerKey}`}
                                            value={null}
                                            searchUrl={`${URL_BASE}/pim-categories`}
                                            placeholder="ค้นหาหมวดหมู่ PIM…"
                                            onChange={(option: CategoryOption | null) => {
                                                if (!option) return;
                                                setCategories((prev) => (prev.some((c) => c.id === option.id) ? prev : [...prev, option]));
                                                setPickerKey((k) => k + 1);
                                            }}
                                        />
                                    </FormItem>
                                )}
                            </FormGroup>
                        </Form>

                        {/* ---- แบรนด์ ---- */}
                        <Form headerText={PART_LABEL.brand} layout="S1 M2 L2 XL2" labelSpan="S12 M4 L4 XL4" className={styles.form}>
                            <FormGroup headerText="มาร์เก็ตเพลส">
                                <FormItem labelContent={<Label>แบรนด์</Label>}>
                                    <Text>{data.brand.synced?.name ?? data.brand.name ?? '—'}</Text>
                                </FormItem>
                                <FormItem labelContent={<Label>ID</Label>}>
                                    <Text className={styles.mono}>{data.brand.synced?.id ?? data.brand.id ?? '—'}</Text>
                                </FormItem>
                            </FormGroup>
                            <FormGroup headerText="PIM ที่ใช้ผูก">
                                <FormItem labelContent={<Label>แบรนด์ PIM</Label>}>
                                    <BoundList
                                        items={brands}
                                        emptyText={brandProblem(data) ?? 'ยังไม่ได้ผูก'}
                                        removable={editBrand && !saving}
                                        onRemove={(id) => setBrands((prev) => prev.filter((b) => b.id !== id))}
                                        render={(b) => <Text>{b.name}</Text>}
                                    />
                                </FormItem>
                                {editBrand && (
                                    <FormItem labelContent={<Label>เพิ่ม</Label>}>
                                        <PimBrandPicker
                                            key={`brand-${pickerKey}`}
                                            value={null}
                                            searchUrl={`${URL_BASE}/pim-brands`}
                                            placeholder="ค้นหาแบรนด์ PIM…"
                                            onChange={(option: PimBrandOption | null) => {
                                                if (!option) return;
                                                setBrands((prev) => (prev.some((b) => b.id === option.id) ? prev : [...prev, option]));
                                                setPickerKey((k) => k + 1);
                                            }}
                                        />
                                    </FormItem>
                                )}
                            </FormGroup>
                        </Form>
                    </div>
                )
            )}

            <ResponsivePopover
                opener={MESSAGES_BUTTON_ID}
                open={messagesOpen && messages.length > 0}
                placement="Top"
                className={styles.messages}
                onClose={() => {
                    setMessagesOpen(false);
                    messageView.current?.navigateBack();
                }}
            >
                <MessageView ref={messageView} groupItems showDetailsPageHeader>
                    {messages.map((m, i) => (
                        <MessageItem key={`${m.group}-${i}`} titleText={m.title} subtitleText={m.description} groupName={m.group} type={m.type}>
                            {m.description}
                        </MessageItem>
                    ))}
                </MessageView>
            </ResponsivePopover>
        </Dialog>
    );
}

function BoundList<T extends { id: number }>({
    items,
    emptyText,
    removable,
    onRemove,
    render,
}: {
    items: T[];
    emptyText: string;
    removable: boolean;
    onRemove: (id: number) => void;
    render: (item: T) => ReactNode;
}) {
    if (items.length === 0) return <Text>{emptyText}</Text>;
    return (
        <ul className={styles.list}>
            {items.map((item) => (
                <li key={item.id} className={styles.item}>
                    <span className={styles.itemText}>{render(item)}</span>
                    {removable && (
                        <Button design="Transparent" icon="decline" tooltip="เอาออก" accessibleName="เอาออก" onClick={() => onRemove(item.id)} />
                    )}
                </li>
            ))}
        </ul>
    );
}
