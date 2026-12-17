// @vitest-environment jsdom
import { fireEvent, render } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { ThumbImage, thumbnailUrl, thumbSizeFor } from './thumb-image';

const ORIGINAL = 'https://pumpkin.co.th/wp-content/uploads/17906.jpg';

describe('thumbnailUrl', () => {
    it('points a WordPress upload at its resized copy', () => {
        expect(thumbnailUrl(ORIGINAL, 150)).toBe('https://pumpkin.co.th/wp-content/uploads/17906-150x150.jpg');
        expect(thumbnailUrl('https://www.pumpkin.co.th/wp-content/uploads/2024/05/drill.PNG', 300)).toBe(
            'https://www.pumpkin.co.th/wp-content/uploads/2024/05/drill-300x300.PNG',
        );
    });

    it('replaces a size the URL already carries', () => {
        expect(thumbnailUrl('https://pumpkin.co.th/wp-content/uploads/17906-1024x768.jpg', 150)).toBe(
            'https://pumpkin.co.th/wp-content/uploads/17906-150x150.jpg',
        );
    });

    it('leaves other URLs alone', () => {
        expect(thumbnailUrl('https://images.dcpumpkin.com/images/product/500/17906.jpg', 150)).toBeNull();
        expect(thumbnailUrl('/storage/product-attributes/a.jpg', 150)).toBeNull();
        expect(thumbnailUrl('https://pumpkin.co.th/wp-content/uploads/manual.pdf', 150)).toBeNull();
        expect(thumbnailUrl(null, 150)).toBeNull();
    });
});

describe('thumbSizeFor', () => {
    it('picks the smallest copy that stays sharp on a 2x screen', () => {
        expect(thumbSizeFor(36)).toBe(150);
        expect(thumbSizeFor(75)).toBe(150);
        expect(thumbSizeFor(76)).toBe(300);
        expect(thumbSizeFor(240)).toBe(300);
    });
});

describe('ThumbImage', () => {
    it('falls back to the original when the resized copy is missing, then reports a real failure', () => {
        const onError = vi.fn();
        const { getByRole } = render(<ThumbImage src={ORIGINAL} displaySize={40} alt="drill" onError={onError} />);
        const img = getByRole('img') as HTMLImageElement;
        expect(img.getAttribute('src')).toBe('https://pumpkin.co.th/wp-content/uploads/17906-150x150.jpg');
        expect(img.getAttribute('loading')).toBe('lazy');

        fireEvent.error(img);
        expect(img.getAttribute('src')).toBe(ORIGINAL);
        expect(onError).not.toHaveBeenCalled();

        fireEvent.error(img);
        expect(onError).toHaveBeenCalledTimes(1);
    });

    it('uses a non-WordPress src as is', () => {
        const { container } = render(<ThumbImage src="/storage/a.jpg" displaySize={40} alt="" />);
        const img = container.querySelector('img')!;
        expect(img.getAttribute('src')).toBe('/storage/a.jpg');
        expect(img.hasAttribute('srcset')).toBe(false);
    });
});
