import { DynamicPage, DynamicPageHeader, DynamicPageTitle, Label, Text, Title } from '@ui5/webcomponents-react';
import type { ReactNode } from 'react';

import styles from './list-report.module.css';

export interface ListReportPageProps {
    title: ReactNode;
    /** page description under the title (hidden when the header is snapped) */
    description?: ReactNode;
    /** e.g. "ใช้ตัวกรอง 2 รายการ" — under the description; also shown when snapped */
    summary?: ReactNode;
    snappedSummary?: ReactNode;
    /** VariantManagement (saved views), next to the title */
    variant?: ReactNode;
    /** page actions (ToolbarButton / Button …) at the right of the title */
    actions?: ReactNode;
    /** the FilterBar — the collapsible page header */
    filterBar?: ReactNode;
    /** above the title (e.g. a section tab strip) */
    before?: ReactNode;
    children: ReactNode;
}

/**
 * SAP Fiori List Report page (sap.ui.comp.sample.filterbar.DynamicPageListReport):
 * a DynamicPage whose title holds the page name (+ saved views), description,
 * filter summary and page actions, whose collapsible header holds the FilterBar,
 * and whose content is the SmartTable. Goes inside <AppLayout>.
 */
export function ListReportPage({ title, description, summary, snappedSummary, variant, actions, filterBar, before, children }: ListReportPageProps) {
    const heading = (size: 'H3' | 'H4') => (
        <span className={styles.heading}>
            <Title level="H2" size={size} wrappingType="Normal" className={styles.pageTitle}>
                {title}
            </Title>
            {variant && <span className={styles.variantSlot}>{variant}</span>}
        </span>
    );

    return (
        <DynamicPage
            className={styles.dynamicPage}
            titleArea={
                <DynamicPageTitle
                    className={styles.title}
                    heading={heading('H3')}
                    snappedHeading={heading('H4')}
                    subheading={
                        description || summary ? (
                            <span className={styles.subheading}>
                                {description && <Text>{description}</Text>}
                                {summary && <Label>{summary}</Label>}
                            </span>
                        ) : undefined
                    }
                    snappedSubheading={snappedSummary || summary ? <Label>{snappedSummary ?? summary}</Label> : undefined}
                    actionsBar={actions ? <span className={styles.actions}>{actions}</span> : undefined}
                />
            }
            headerArea={filterBar ? <DynamicPageHeader className={styles.header}>{filterBar}</DynamicPageHeader> : undefined}
        >
            <div className={styles.content}>
                {before}
                {children}
            </div>
        </DynamicPage>
    );
}
