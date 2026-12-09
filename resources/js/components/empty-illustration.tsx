import '@ui5/webcomponents-fiori/dist/illustrations/NoData.js';
import '@ui5/webcomponents-fiori/dist/illustrations/NoEntries.js';
import '@ui5/webcomponents-fiori/dist/illustrations/NoFilterResults.js';
import '@ui5/webcomponents-fiori/dist/illustrations/NoSearchResults.js';
import '@ui5/webcomponents-fiori/dist/illustrations/SuccessScreen.js';
import { IllustratedMessage } from '@ui5/webcomponents-react';
import { type CSSProperties, type ReactNode } from 'react';

/** the sapIllus illustrations loaded for empty states — import another one above before using it */
export type EmptyIllustrationName = 'NoData' | 'NoEntries' | 'NoFilterResults' | 'NoSearchResults' | 'SuccessScreen';

/**
 * A message that says nothing matched the search / filters ("ไม่พบ…ที่ตรงตามเงื่อนไข",
 * "No … found") gets NoSearchResults; anything else ("ยังไม่มี…", no message) NoData.
 */
export function emptyIllustrationFor(message: ReactNode): EmptyIllustrationName {
    return typeof message === 'string' && /ไม่พบ|ตรงตาม|ค้นหา|not found|no .* found|match/i.test(message) ? 'NoSearchResults' : 'NoData';
}

export interface EmptyIllustrationProps {
    /** the message — a plain string, or a node (e.g. with a link); empty = UI5's own text for the illustration */
    title?: ReactNode;
    subtitle?: ReactNode;
    /** @default emptyIllustrationFor(title) */
    name?: EmptyIllustrationName;
    /**
     * Auto (default) picks Scene / Dialog / Spot / Dot from the space it gets, both width and
     * height — the "Illustration Size: Auto" + "Enable Vertical Responsiveness" of the sample
     */
    design?: 'Auto' | 'Base' | 'Dot' | 'Spot' | 'Dialog' | 'Scene' | 'Large' | 'Medium' | 'Small' | 'ExtraSmall';
    /** additional content below the texts — action buttons */
    children?: ReactNode;
    style?: CSSProperties;
}

/**
 * Illustrated Message in a page (sap.m.sample.IllustratedMessageInPage): the empty state of
 * every table and list — a sapIllus illustration, a title, an optional subtitle and actions,
 * sized automatically to its container. FioriResponsiveTable and SmartTable (both table types)
 * show it for `emptyMessage`; a page with its own empty state uses it directly.
 */
export function EmptyIllustration({ title, subtitle, name, design = 'Auto', children, style }: EmptyIllustrationProps) {
    return (
        <IllustratedMessage
            name={name ?? emptyIllustrationFor(title)}
            design={design}
            titleText={typeof title === 'string' ? title : undefined}
            title={title && typeof title !== 'string' ? <div>{title}</div> : undefined}
            subtitleText={typeof subtitle === 'string' ? subtitle : undefined}
            subtitle={subtitle && typeof subtitle !== 'string' ? <div>{subtitle}</div> : undefined}
            style={{ width: '100%', ...style }}
        >
            {children}
        </IllustratedMessage>
    );
}

/**
 * AnalyticalTable's `NoDataComponent`: its `noDataText` as an EmptyIllustration —
 * `<AnalyticalTable noDataText="…" NoDataComponent={loading ? undefined : AnalyticalTableNoData} />`
 */
export function AnalyticalTableNoData({ noDataText, className }: { noDataText: string; className: string }) {
    return (
        <div className={className} role="gridcell" style={{ display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
            <EmptyIllustration title={noDataText} />
        </div>
    );
}
