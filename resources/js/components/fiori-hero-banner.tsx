import { Text, Title } from '@ui5/webcomponents-react';
import type { ReactNode } from 'react';

import styles from './fiori-hero-banner.module.css';

/**
 * Like sap.f.HeroBanner: a decorated welcome banner with an overline + large
 * header text, a row of action buttons and an optional end column (usually a
 * Card). Prop names follow the UI5 control so the samples map 1:1.
 */
export interface FioriHeroBannerProps {
    headerText: string;
    overlineText?: string;
    /** Buttons (or any inline controls) shown with the header block. */
    actions?: ReactNode;
    /** Right-hand column, e.g. a ui5 Card. */
    endContent?: ReactNode;
    /** Width split between the header column and endContent. */
    columnsRatio?: 'Equal' | 'StartWide' | 'EndWide';
    /** Where the actions sit: under the header (BottomStart) or top-right of the header column (TopEnd). */
    actionsPlacement?: 'BottomStart' | 'TopEnd';
    /** Vertical alignment of the header block inside the banner. */
    headerBlockPlacement?: 'Top' | 'Center' | 'Bottom';
    className?: string;
}

export function FioriHeroBanner({
    headerText,
    overlineText,
    actions,
    endContent,
    columnsRatio = 'Equal',
    actionsPlacement = 'BottomStart',
    headerBlockPlacement = 'Bottom',
    className,
}: FioriHeroBannerProps) {
    const actionsNode = actions ? <div className={styles.actions}>{actions}</div> : null;

    return (
        <section
            className={[styles.banner, className].filter(Boolean).join(' ')}
            data-columns={endContent ? columnsRatio : 'Single'}
            aria-label={headerText}
        >
            <div className={styles.decoration} aria-hidden="true" />
            <div className={styles.startColumn} data-placement={headerBlockPlacement}>
                {actionsPlacement === 'TopEnd' && actionsNode && <div className={styles.topEndActions}>{actionsNode}</div>}
                <div className={styles.headerBlock}>
                    {overlineText && <Text className={styles.overline}>{overlineText}</Text>}
                    <Title level="H1" size="H2" wrappingType="Normal" className={styles.header}>
                        {headerText}
                    </Title>
                    {actionsPlacement === 'BottomStart' && actionsNode}
                </div>
            </div>
            {endContent && <div className={styles.endColumn}>{endContent}</div>}
        </section>
    );
}
