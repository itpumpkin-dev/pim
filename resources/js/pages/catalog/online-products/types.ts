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
