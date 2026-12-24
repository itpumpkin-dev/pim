import { type Platform } from '../marketplace/listing-sync-ui';

/** OnlineProductController::props() — มาสเตอร์สินค้าออนไลน์ */
export interface OnlineProductProps {
    listing: {
        id: number;
        platform: Platform;
        platform_label: string;
        shop: string | null;
        item_id: string;
        variant_id: string;
        seller_sku: string | null;
        status: string | null;
        is_active: boolean;
        url: string | null;
        image_url: string | null;
        quantity: number | null;
        pack_quantity: number | null;
        last_synced_at: string | null;
        managed_on_store: boolean;
        managed_on_store_at: string | null;
        managed_on_store_by: string | null;
    };
    detail: {
        fetched_at: string | null;
        fetch_error: string | null;
        brand: string | null;
        category: string | null;
        images: string[];
        video_url: string | null;
        status: string | null;
        variants: {
            variant_id: string;
            seller_sku: string | null;
            name: string | null;
            options: Record<string, string>;
            price: number | null;
            special_price: number | null;
            quantity: number | null;
            status: string | null;
        }[];
    } | null;
    /** what the store has: name, description, images (a JSON list of URLs), price, special_price, weight, length, width, height, attr:{id} */
    store: Record<string, string | null>;
    attributes: { key: string; name: string }[];
    /** fields every variant of the item shares */
    itemLevel: string[];
    /** the most images the platform takes */
    maxImages: number;
    /** the platform's editable extra fields (OnlineProductExtras::EXTRA_FIELDS), their values in `store` / the draft */
    extraFields: ExtraField[];
    /** the rest of what the item API returned, to show */
    extraSections: { title: string; rows: { label: string; value: string }[] }[];
    /** the item API's response as stored */
    raw: unknown;
    draft: {
        values: Record<string, string | null>;
        base: Record<string, string | null>;
        /** fields the store has changed since they were edited */
        conflicts: string[];
        updated_by: string | null;
        updated_at: string | null;
    } | null;
    /**
     * where each field comes from in PIM (PimFieldSources) — the main fields, images, the extra
     * fields PIM feeds and attr:{id}; null: not bound; a key missing: nothing known
     */
    pimSources: Record<string, PimSource | null>;
    /** what the push never sends (PimFieldSources::notSent()) */
    pimNotSent: Record<string, PimNotSent>;
    pimProduct: { id: number; sku: string } | null;
    can: { edit: boolean; openPim: boolean };
}

export const NUMBER_FIELDS = ['price', 'special_price', 'weight', 'length', 'width', 'height'] as const;

/** the value the page shows: the draft's, else the store's */
export function currentValue(props: Pick<OnlineProductProps, 'store' | 'draft'>, key: string): string | null {
    if (props.draft && key in props.draft.values) return props.draft.values[key];
    return props.store[key] ?? null;
}

/** the `images` field: a JSON list of URLs (OnlineProductFields::encodeImages()) */
export function decodeImages(value: string | null | undefined): string[] {
    if (!value) return [];
    try {
        const list: unknown = JSON.parse(value);
        return Array.isArray(list) ? list.filter((u): u is string => typeof u === 'string' && u !== '') : [];
    } catch {
        return [];
    }
}

export interface ExtraField {
    key: string;
    label: string;
    type: 'html' | 'boolean' | 'number' | 'select';
    /** select: value => label */
    options: Record<string, string> | null;
}

/** an extra field's value as shown */
export function extraText(field: ExtraField, value: string | null, yes: string, no: string): string | null {
    if (value === null || value === '') return null;
    if (field.type === 'boolean') return value === '1' ? yes : no;
    if (field.type === 'select') return field.options?.[value] ?? value;
    return value;
}

/** the PIM attributes bound to a field and what the matched PIM product has there */
export interface PimSource {
    pim: { code: string; name: string }[];
    /** as the store would show it (images: a JSON list of URLs); null: PIM has no value */
    value: string | null;
    /** both have a value and the store's isn't PIM's */
    differs: boolean;
    /** no binding decides it: the push always takes it from these (the images, …) */
    rule: boolean;
}

/** why the push never sends a field: no place for it, or a platform attribute nothing can be bound to */
export type PimNotSent = 'field' | 'unbindable';

/**
 * HTML as it reads, so the editor's own reformatting isn't an edit — the same as
 * OnlineProductFields::htmlCanonical() (keep the two in step).
 */
export function htmlCanonical(html: string): string {
    // ASCII whitespace only, as PHP's \s: a no-break space stays text until it is decoded below
    const ws = /[\t\n\v\f\r ]+/g;
    let s = html.replace(ws, ' ');
    s = s.replace(/<br\s*\/?>|<\/?(?:p|div)\b[^>]*>/gi, '\n');
    s = s.replace(/<(\/?)([a-z][a-z0-9]*)\b([^>]*)>/gi, (_m, close: string, name: string, attrs: string) => {
        let tag = name.toLowerCase();
        tag = ({ b: 'strong', i: 'em' } as Record<string, string>)[tag] ?? tag;
        let kept = '';
        for (const attr of ['href', 'style']) {
            const h =
                close === ''
                    ? new RegExp(`\\b${attr}[\\t\\n\\v\\f\\r ]*=[\\t\\n\\v\\f\\r ]*("[^"]*"|'[^']*'|[^\\t\\n\\v\\f\\r >]+)`, 'i').exec(attrs)
                    : null;
            if (h) {
                const value = h[1].replace(/^["']|["']$/g, '');
                kept += ` ${attr}=${attr === 'style' ? value.replace(ws, '').toLowerCase().replace(/;+$/, '') : value}`;
            }
        }
        return `<${close}${tag}${kept}>`;
    });
    s = decodeEntities(s).replace(/\u00a0/g, ' ');
    s = s.replace(/[ \t]+/g, ' ');
    s = s.replace(/[\t\n\v\f\r ]*\n[\t\n\v\f\r ]*/g, '\n');
    return s.replace(/^[\t\n\v\f\r ]+|[\t\n\v\f\r ]+$/g, '');
}

function decodeEntities(s: string): string {
    const named: Record<string, string> = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'", nbsp: '\u00a0' };
    return s.replace(/&(#x[0-9a-f]+|#\d+|[a-z]+);/gi, (m, e: string) => {
        if (e[0] === '#') {
            const code = e[1] === 'x' || e[1] === 'X' ? parseInt(e.slice(2), 16) : parseInt(e.slice(1), 10);
            // what PHP's html_entity_decode() leaves: out of range, or a surrogate
            return code > 0 && code <= 0x10ffff && (code < 0xd800 || code > 0xdfff) ? String.fromCodePoint(code) : m;
        }
        if (named[e.toLowerCase()] !== undefined) return named[e.toLowerCase()];
        // the rest of the named entities, by the browser
        if (typeof document === 'undefined') return m;
        const box = document.createElement('textarea');
        box.innerHTML = m;
        return box.value;
    });
}

/** two values of a field the same? HTML ones as they read */
export function sameValue(html: boolean, a: string, b: string): boolean {
    return html ? htmlCanonical(a) === htmlCanonical(b) : a === b;
}
