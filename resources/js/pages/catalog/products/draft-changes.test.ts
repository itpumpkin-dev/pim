import { describe, expect, it } from 'vitest';
import { draftChanges, type DraftChangesContext } from './draft-changes';

const ctx: DraftChangesContext = {
    attributes: new Map([
        ['1', { id: 1, name: 'Name' }],
        ['2', { id: 2, name: 'Brand', options: [{ id: 9, code: 'acme', admin_label: 'ACME' }] }],
        ['3', { id: 3, name: 'Gallery' }],
    ]),
    attributeLabel: (a) => a.name,
    channelName: (key) => (key === 'global' ? null : `Shop ${key}`),
    localeName: (key) => (key === 'default' ? null : key === '2' ? 'English' : key),
    fieldLabel: (key) => key.toUpperCase(),
    fieldValue: (_key, value) => String(value),
    empty: '(empty)',
    file: '(file)',
    edited: '(edited)',
};

const value = (v: unknown, channel = 'global', locale = 'default', group = 'ungrouped') => ({ [group]: { [channel]: { [locale]: v } } });

describe('draftChanges', () => {
    it('flags a list whose items changed but whose summary reads the same', () => {
        const summary: DraftChangesContext = { ...ctx, fieldValue: (_key, v) => `${(v as unknown[]).length} items` };

        expect(draftChanges({ variants: [{ sku: 'A' }] }, { variants: [{ sku: 'B' }] }, summary)).toEqual([
            { label: 'VARIANTS', scope: null, before: '1 items', after: '1 items (edited)' },
        ]);
    });

    it('lists only what differs, before → after, with option labels and the channel / language', () => {
        const current = { sku: 'A1', status: 'hold', values: { 1: value('Old', 'global', '2'), 2: value('') } };
        const draft = { sku: 'A1', status: 'active', values: { 1: value('New', 'global', '2'), 2: value('acme') } };

        expect(draftChanges(current, draft, ctx)).toEqual([
            { label: 'STATUS', scope: null, before: 'hold', after: 'active' },
            { label: 'Name', scope: 'English', before: 'Old', after: 'New' },
            { label: 'Brand', scope: null, before: '(empty)', after: 'ACME' },
        ]);
    });

    it('treats empty string, null, missing and [] as the same "no value"', () => {
        const current = { category_ids: [], values: { 1: value('') } };
        const draft = { values: { 1: value(null), 3: value([]) } };

        expect(draftChanges(current, draft, ctx)).toEqual([]);
    });

    it('marks a file the draft could not keep', () => {
        const current = { values: { 3: value(['a.jpg'], '5') } };
        const draft = { values: { 3: value(['a.jpg', null], '5') } };

        expect(draftChanges(current, draft, ctx)).toEqual([{ label: 'Gallery', scope: 'Shop 5', before: 'a.jpg', after: 'a.jpg, (file)' }]);
    });
});
