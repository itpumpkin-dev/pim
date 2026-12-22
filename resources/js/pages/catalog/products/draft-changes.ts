/**
 * What an autosaved draft (useDraftAutosave) would change if restored: each field whose value
 * in the draft differs from what the page shows now, before → after. Shown in the "พบร่างที่
 * บันทึกไว้อัตโนมัติ" strip of the product edit page, so the user can decide with the
 * changes in front of them.
 */

export interface DraftChange {
    /** the field: attribute name, or the product field's label */
    label: string;
    /** channel / language the value belongs to, when it has one */
    scope: string | null;
    before: string;
    after: string;
}

export interface DraftAttribute {
    id: number;
    name: string;
    options?: { id: number; code?: string; admin_label?: string }[];
}

export interface DraftChangesContext {
    attributes: Map<string, DraftAttribute>;
    /** attribute display name in the current UI language */
    attributeLabel: (attribute: DraftAttribute) => string;
    /** 'global' / 'default' → null; otherwise the channel / language name */
    channelName: (key: string) => string | null;
    localeName: (key: string) => string | null;
    /** a product-level field (sku, status, …) → its label */
    fieldLabel: (key: string) => string;
    /** a product-level value → text (status code → its label, booleans → yes/no …) */
    fieldValue: (key: string, value: unknown) => string;
    empty: string;
    file: string;
    /** added when a list / group reads the same on both sides (same count) but its items differ */
    edited: string;
}

type Tree = Record<string, unknown>;

/** the product-level fields compared one by one; `values` is walked attribute by attribute */
const SKIP = new Set(['values', 'updated_at']);

const isEmpty = (value: unknown) => value === undefined || value === null || value === '' || (Array.isArray(value) && value.length === 0);

/** a stable text for comparing: '' / null / [] are all "no value" */
function comparable(value: unknown): string {
    if (isEmpty(value)) return '';
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
}

function attributeText(attribute: DraftAttribute | undefined, value: unknown, ctx: DraftChangesContext): string {
    if (isEmpty(value)) return ctx.empty;
    const one = (v: unknown): string => {
        if (v === null) return ctx.file; // a File the draft could not keep (stripFiles)
        const text = String(v);
        const option = attribute?.options?.find((o) => o.code === text || String(o.id) === text);
        return option ? option.admin_label || option.code || text : text;
    };
    if (Array.isArray(value)) return value.map(one).join(', ');
    if (typeof value === 'object') return JSON.stringify(value);
    return one(value);
}

/** values: attribute id → group key → channel key → locale key → value */
function valueChanges(current: Tree, draft: Tree, ctx: DraftChangesContext): DraftChange[] {
    const out: DraftChange[] = [];
    const keys = (a: unknown, b: unknown) => [...new Set([...Object.keys((a as Tree) ?? {}), ...Object.keys((b as Tree) ?? {})])].sort();
    const at = (tree: unknown, key: string) => (tree && typeof tree === 'object' ? (tree as Tree)[key] : undefined);

    for (const attributeId of keys(current, draft)) {
        const attribute = ctx.attributes.get(attributeId);
        // per channel / locale, whichever group it was filed under (the same value is shown once)
        const seen = new Map<string, { before: unknown; after: unknown }>();
        for (const group of keys(at(current, attributeId), at(draft, attributeId))) {
            const cg = at(at(current, attributeId), group);
            const dg = at(at(draft, attributeId), group);
            for (const channel of keys(cg, dg)) {
                for (const locale of keys(at(cg, channel), at(dg, channel))) {
                    const before = at(at(cg, channel), locale);
                    const after = at(at(dg, channel), locale);
                    if (comparable(before) === comparable(after)) continue;
                    seen.set(`${channel}|${locale}`, { before, after });
                }
            }
        }
        for (const [scopeKey, { before, after }] of seen) {
            const [channel, locale] = scopeKey.split('|');
            const scope = [ctx.channelName(channel), ctx.localeName(locale)].filter(Boolean).join(' · ') || null;
            out.push({
                label: attribute ? ctx.attributeLabel(attribute) : `#${attributeId}`,
                scope,
                before: attributeText(attribute, before, ctx),
                after: attributeText(attribute, after, ctx),
            });
        }
    }
    return out;
}

export function draftChanges(current: Tree, draft: Tree, ctx: DraftChangesContext): DraftChange[] {
    const fields: DraftChange[] = [];
    for (const key of [...new Set([...Object.keys(current), ...Object.keys(draft)])]) {
        if (SKIP.has(key)) continue;
        if (comparable(current[key]) === comparable(draft[key])) continue;
        const before = isEmpty(current[key]) ? ctx.empty : ctx.fieldValue(key, current[key]);
        const after = isEmpty(draft[key]) ? ctx.empty : ctx.fieldValue(key, draft[key]);
        fields.push({ label: ctx.fieldLabel(key), scope: null, before, after: before === after ? `${after} ${ctx.edited}` : after });
    }
    return [...fields, ...valueChanges((current.values as Tree) ?? {}, (draft.values as Tree) ?? {}, ctx)];
}
