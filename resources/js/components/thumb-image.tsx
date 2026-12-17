import { useState, type ImgHTMLAttributes, type SyntheticEvent } from 'react';

// Product images are mostly full-size WordPress uploads (pumpkin.co.th/wp-content/uploads/…, often
// 300–500 KB each) shown as 36–240 px thumbnails. WordPress keeps resized copies next to each
// upload: "-150x150" (cropped square, ~5 KB) and, for square originals, "-300x300" (~12 KB).
const WP_UPLOAD = /^(https?:\/\/(?:www\.)?pumpkin\.co\.th\/wp-content\/uploads\/.+?)(?:-\d+x\d+)?\.(jpe?g|png|gif|webp)$/i;

export type ThumbSize = 150 | 300;

const ORIGINAL_WIDTH_HINT = 1200;

/** The WordPress resized copy of an upload URL, or null when the URL isn't a WordPress upload. */
export function thumbnailUrl(url: string | null | undefined, size: ThumbSize): string | null {
    const match = url ? WP_UPLOAD.exec(url) : null;
    return match ? `${match[1]}-${size}x${size}.${match[2]}` : null;
}

/** The smallest copy that still looks sharp at `px` CSS pixels on a 2× screen. */
export function thumbSizeFor(px: number): ThumbSize {
    return px * 2 <= 150 ? 150 : 300;
}

type ThumbImageProps = Omit<ImgHTMLAttributes<HTMLImageElement>, 'src'> & {
    src: string;
    /** the rendered size in CSS px — picks the resized copy */
    displaySize: number;
};

/**
 * <img> for a product thumbnail: loads the WordPress resized copy when there is one and falls back
 * to the original if that copy doesn't exist (an upload smaller than the size, or a non-square
 * original without a "-300x300"). Lazy and async-decoded by default. The caller's onError only
 * fires once the original has failed too.
 */
export function ThumbImage({ src, displaySize, onError, loading = 'lazy', decoding = 'async', ...rest }: ThumbImageProps) {
    const thumb = thumbnailUrl(src, thumbSizeFor(displaySize));
    // keyed on the src it was set for, so a new src starts over with its own thumbnail
    const [failedFor, setFailedFor] = useState<string | null>(null);
    const useThumb = thumb !== null && failedFor !== src;

    const handleError = (event: SyntheticEvent<HTMLImageElement, Event>) => {
        if (useThumb) {
            setFailedFor(src);
            return;
        }
        onError?.(event);
    };

    // srcset: the copy for 1× screens, the original for denser ones that need more than the copy has
    // (the original's real width is unknown — any width above the copy's makes the browser pick it then)
    const size = thumbSizeFor(displaySize);
    const srcSet = useThumb ? `${thumb} ${size}w, ${src} ${ORIGINAL_WIDTH_HINT}w` : undefined;

    return (
        <img
            {...rest}
            src={useThumb ? thumb : src}
            srcSet={srcSet}
            sizes={srcSet ? `${displaySize}px` : undefined}
            loading={loading}
            decoding={decoding}
            onError={handleError}
        />
    );
}
