// @vitest-environment jsdom
import { act, renderHook } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { FILTER_EMPTY, FILTER_FILLED } from './column-header-filter';
import { cellMatches, compareCells, useClientTable } from './use-client-table';

describe('cellMatches (the rules of TableQuery collection mode)', () => {
    it('text: contains, case ignored; empty / filled', () => {
        expect(cellMatches('text', 'Lazada Shop', 'shop')).toBe(true);
        expect(cellMatches('text', 'Lazada', 'shop')).toBe(false);
        expect(cellMatches('text', null, 'x')).toBe(false);
        expect(cellMatches('text', '  ', FILTER_EMPTY)).toBe(true);
        expect(cellMatches('text', 'a', FILTER_FILLED)).toBe(true);
        expect(cellMatches('text', [], FILTER_EMPTY)).toBe(true);
    });

    it('option: equal, or one of a list cell', () => {
        expect(cellMatches('option', 'shopee', 'shopee')).toBe(true);
        expect(cellMatches('option', 'shopee', 'shop')).toBe(false);
        expect(cellMatches('option', 3, '3')).toBe(true);
        expect(cellMatches('option', [1, 2], '2')).toBe(true);
        expect(cellMatches('option', [1, 2], '5')).toBe(false);
    });

    it('boolean: yes / no, a missing value is neither', () => {
        expect(cellMatches('boolean', true, '1')).toBe(true);
        expect(cellMatches('boolean', 0, '0')).toBe(true);
        expect(cellMatches('boolean', null, '0')).toBe(false);
    });

    it('date: whole local days, either end open', () => {
        expect(cellMatches('date', '2026-03-10T08:00:00', '2026-03-10..2026-03-10')).toBe(true);
        expect(cellMatches('date', '2026-03-10T08:00:00', '2026-03-11..')).toBe(false);
        expect(cellMatches('date', '2026-03-10', '..2026-03-10')).toBe(true);
        expect(cellMatches('date', null, '2026-01-01..')).toBe(false);
    });
});

describe('compareCells', () => {
    it('puts empty values last either way, numbers as numbers, text in natural order', () => {
        const sortBy = (values: unknown[], dir: 'asc' | 'desc') => [...values].sort((a, b) => compareCells(a, b, dir));
        expect(sortBy([10, null, 9, 100], 'asc')).toEqual([9, 10, 100, null]);
        expect(sortBy([10, null, 9, 100], 'desc')).toEqual([100, 10, 9, null]);
        expect(sortBy(['item10', 'item9', ''], 'asc')).toEqual(['item9', 'item10', '']);
    });
});

describe('useClientTable', () => {
    const rows = [
        { id: 1, name: 'Beta', active: true },
        { id: 2, name: 'alpha', active: false },
        { id: 3, name: 'Gamma', active: true },
    ];

    it('filters and sorts the rows from the column headers', () => {
        const { result } = renderHook(() => useClientTable(rows, { name: { type: 'text' }, active: { type: 'boolean' } }));
        expect(result.current.rows.map((r) => r.id)).toEqual([1, 2, 3]);

        act(() => result.current.filterFor('active').onChange('1'));
        expect(result.current.rows.map((r) => r.id)).toEqual([1, 3]);
        expect(result.current.filterCount).toBe(1);

        act(() => result.current.sortFor('name').onSort());
        act(() => result.current.sortFor('name').onSort());
        expect(result.current.sortFor('name')).toMatchObject({ active: true, direction: 'desc' });
        expect(result.current.rows.map((r) => r.id)).toEqual([3, 1]);

        act(() => result.current.filterFor('active').onChange(null));
        act(() => result.current.sortFor('name').onSortDirection?.('asc'));
        expect(result.current.rows.map((r) => r.id)).toEqual([2, 1, 3]);
    });

    it('reads a cell through the column value function', () => {
        const { result } = renderHook(() => useClientTable(rows, { status: { type: 'option', value: (r) => (r.active ? 'on' : 'off') } }));
        act(() => result.current.filterFor('status').onChange('off'));
        expect(result.current.rows.map((r) => r.id)).toEqual([2]);
    });
});
