import '@ui5/webcomponents-icons/dist/product.js';
import { Avatar } from '@ui5/webcomponents-react';
import { type CSSProperties } from 'react';

import styles from './avatar.module.css';
import { ThumbImage } from './thumb-image';

/**
 * A product's thumbnail as sap.m.Avatar shows a product (sap.m.sample.Avatar): a square with a
 * border; no image → the Placeholder background with the product icon instead of an empty box.
 */
export function ProductAvatar({ src, alt = '', style }: { src?: string | null; alt?: string; style?: CSSProperties }) {
    return src ? (
        <Avatar shape="Square" size="XS" className={`${styles.product} ${styles.bordered}`} style={style} accessibleName={alt || undefined}>
            <ThumbImage src={src} alt={alt} displaySize={32} />
        </Avatar>
    ) : (
        <Avatar
            shape="Square"
            size="XS"
            icon="product"
            colorScheme="Placeholder"
            className={`${styles.product} ${styles.bordered}`}
            style={style}
            accessibleName={alt || undefined}
        />
    );
}
