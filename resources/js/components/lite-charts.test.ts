import { describe, expect, it } from 'vitest';
import { niceTicks } from './lite-charts';

describe('niceTicks', () => {
    it('rounds the axis up to a 1/2/2.5/5 × 10ⁿ step', () => {
        expect(niceTicks(87)).toEqual([0, 25, 50, 75, 100]);
        expect(niceTicks(7)).toEqual([0, 2, 4, 6, 8]);
        expect(niceTicks(1234)).toEqual([0, 500, 1000, 1500]);
    });

    it('keeps an exact maximum as the top tick', () => {
        expect(niceTicks(100)).toEqual([0, 25, 50, 75, 100]);
    });

    it('handles small fractions without float noise', () => {
        expect(niceTicks(0.3)).toEqual([0, 0.1, 0.2, 0.3]);
    });

    it('gives a usable axis for empty or zero data', () => {
        expect(niceTicks(0)).toEqual([0, 1]);
        expect(niceTicks(Number.NaN)).toEqual([0, 1]);
    });
});
