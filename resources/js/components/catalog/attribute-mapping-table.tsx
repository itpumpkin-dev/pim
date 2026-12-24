import { downloadFile } from '@/components/file-export-dialog';
import { Button, FilterGroupItem, Input, Option, Select, Tag } from '@ui5/webcomponents-react';
import { type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

import { CoverageStat, MappingCoverageSummary } from '@/components/catalog/mapping-coverage-summary';
import { MappingSyncButton, mappingStyles } from '@/components/catalog/marketplace-mapping-ui';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useClientTable } from '@/components/list-report/use-client-table';
import { MappingAttributeRow } from '@/hooks/use-attribute-mapping';
import { useLocale } from '@/hooks/use-locale';
import { encodeQueryParams } from '@/lib/query-string';

import styles from './attribute-mapping-table.module.css';

const PLATFORM_LABEL: Record<AttributeMappingTableProps['platform'], string> = {
    woocommerce: 'WooCommerce',
    shopee: 'Shopee',
    lazada: 'Lazada',
    tiktok: 'TikTok',
};

type StatusFilter = 'all' | 'mapped' | 'unmapped';

export interface AttributeMappingTableProps {
    /** แท็บของตลาดไหนอยู่ — ใช้ระบุว่าจะ export ชุดข้อมูลไหนใน `MarketplaceAttributeMappingController::export()` */
    platform: 'woocommerce' | 'shopee' | 'lazada' | 'tiktok';
    helpTextKey: string;
    syncLabelKey: string;
    coverage: { payloadFields: CoverageStat; platformAttributes: CoverageStat };

    search: string;
    onSearchChange: (value: string) => void;
    status: 'all' | 'mapped' | 'unmapped';
    onStatusChange: (value: 'all' | 'mapped' | 'unmapped') => void;

    filtered: MappingAttributeRow[];
    isMapped: (row: MappingAttributeRow) => boolean;
    hasPendingChange: (row: MappingAttributeRow) => boolean;
    /** ข้อความใต้ chip สถานะที่บอกว่าเป็น mapping แบบไหน ("Payload field" / "Shopee attribute" / ...) — ถ้าเป็น null จะไม่แสดงอะไรเลย (ฟิลด์ content ของ WooCommerce ที่ไม่ใช่ payload ไม่มีความต่างแบบนี้ให้บอก) */
    statusCaption: (row: MappingAttributeRow) => string | null;
    /** <Select> เฉพาะแต่ละแพลตฟอร์มสำหรับ cell "Map to" ของแถวนี้ — เพราะกลุ่ม/รูปแบบการเข้ารหัส prefix ต่างกันมากพอในแต่ละแพลตฟอร์ม (structured fields, content fields, ลิสต์ custom-attribute ที่มีกฎ disabled ของตัวเอง) เลยให้เป็น render prop แทนที่จะทำเป็น config กลาง */
    renderMapToCell: (row: MappingAttributeRow) => ReactNode;
    sortOrderFor: (row: MappingAttributeRow) => number;
    onSortOrderChange: (row: MappingAttributeRow, value: number) => void;

    pendingCount: number;
    saving: boolean;
    onSave: () => void;
    syncing: boolean;
    onSync: () => void;
    /** shown before the sync button (WooCommerce: the site picker) */
    extraActions?: ReactNode;
    /** extra query parameters for the export (WooCommerce: woo_site) */
    exportParams?: Record<string, unknown>;
}

/**
 * เชลล์ตารางกลางที่ใช้ร่วมกันของทุกหน้า mapping panel แบบ "จับคู่เนื้อหา <Platform>"
 * — มีตัวกรอง search/status, สรุป coverage และตัวตารางแอตทริบิวต์เอง
 * ส่วน panel component บางๆ ของแต่ละแพลตฟอร์มจะเป็นคนส่ง Select "Map to"
 * เข้ามาเอง (ผ่าน `renderMapToCell` เพราะกลุ่ม/รูปแบบการเข้ารหัส prefix ของ
 * dropdown ต่างกันจริงๆ ในแต่ละแพลตฟอร์ม) และส่วน save/sync ก็ต่อเข้ามาเอง
 * (ผ่าน `useAttributeMapping`)
 */
export function AttributeMappingTable({
    platform,
    helpTextKey,
    syncLabelKey,
    coverage,
    search,
    onSearchChange,
    status,
    onStatusChange,
    filtered,
    isMapped,
    hasPendingChange,
    statusCaption,
    renderMapToCell,
    sortOrderFor,
    onSortOrderChange,
    pendingCount,
    saving,
    onSave,
    syncing,
    onSync,
    extraActions,
    exportParams,
}: AttributeMappingTableProps) {
    const { t } = useTranslation('catalog');
    const { locale } = useLocale();

    // ลำดับความสำคัญของคอลัมน์ตอนจอเล็ก (SAP Fiori responsive table): คอลัมน์
    // ที่ใช้ระบุตัวตน กับ select "Map to" — ฟิลด์ที่กำลังแก้ไขจริงๆ ตรงนี้ — จะ
    // ยังคงแสดงอยู่แม้จอเล็กระดับมือถือ ส่วน Status กับ Sort order จะไหลไป
    // อยู่ในพื้นที่ label/value ใต้แต่ละแถวเมื่อพื้นที่ไม่พอ
    // the column header sort and filters, over the rows the search / status filters keep
    const table = useClientTable(filtered, {
        attribute: { type: 'text', value: (row) => [row.label, row.code, row.type] },
        status: { type: 'boolean', value: (row) => isMapped(row) },
        sortOrder: { type: 'text', value: (row) => (isMapped(row) ? sortOrderFor(row) : null) },
    });

    const columns: SmartTableColumn<MappingAttributeRow>[] = [
        {
            key: 'attribute',
            header: t('attributeColumn'),
            sort: table.sortFor('attribute'),
            filter: table.filterFor('attribute'),
            priority: 'always',
            minWidth: 220,
            render: (row) => (
                <div className={mappingStyles.stack}>
                    <span className={mappingStyles.primary}>{row.label}</span>
                    <span className={styles.code}>
                        {row.code} · {row.type}
                    </span>
                </div>
            ),
        },
        {
            key: 'status',
            header: t('status'),
            sort: table.sortFor('status'),
            filter: table.filterFor('status'),
            priority: 'medium',
            render: (row) => {
                const mapped = isMapped(row);
                const caption = statusCaption(row);
                return (
                    <div className={mappingStyles.stack}>
                        <Tag design={mapped ? 'Positive' : 'Neutral'} hideStateIcon>
                            {mapped ? t('statusMapped') : t('statusUnmapped')}
                        </Tag>
                        {mapped && caption && <span className={mappingStyles.caption}>{caption}</span>}
                    </div>
                );
            },
        },
        {
            key: 'mapTo',
            header: t('mapToColumn'),
            priority: 'high',
            minWidth: 260,
            render: (row) => renderMapToCell(row),
        },
        {
            key: 'sortOrder',
            header: t('sortOrder'),
            sort: table.sortFor('sortOrder'),
            priority: 'low',
            align: 'right',
            width: 110,
            render: (row) =>
                isMapped(row) ? (
                    <Input
                        type="Number"
                        style={{ width: 90 }}
                        value={String(sortOrderFor(row))}
                        accessibleName={t('sortOrder')}
                        onInput={(e) => onSortOrderChange(row, Number(e.target.value) || 0)}
                    />
                ) : null,
        },
    ];

    const handleExport = (format: 'csv' | 'xlsx') => {
        // ส่ง search/status ตรงๆ แบบนี้เพราะตัวกรองของแท็บนี้เป็น state ฝั่ง
        // client ล้วนๆ (ดู useAttributeMapping) ปกติจะไม่ถูกส่งไปเซิร์ฟเวอร์เลย
        // ส่วน locale ก็ด้วยเหตุผลเดียวกับ AttributeController::export() —
        // ดูคอมเมนต์ที่นั่น
        const params = encodeQueryParams({ platform, format, search, status, locale, ...exportParams });
        downloadFile(`/catalog/marketplace/attribute-mapping/export?${params.join('&')}`);
    };

    const platformLabel = PLATFORM_LABEL[platform];

    return (
        <ListReportPage
            title={`${t('marketplaceAttributeMapping')} — ${platformLabel}`}
            description={t('marketplaceAttributeMappingHelp')}
            actions={
                <>
                    {extraActions}
                    <MappingSyncButton busy={syncing} onClick={onSync}>
                        {t(syncLabelKey)}
                    </MappingSyncButton>

                    <Button design="Emphasized" disabled={pendingCount === 0 || saving} loading={saving} loadingDelay={0} onClick={onSave}>
                        {t('saveChanges')}
                        {pendingCount > 0 ? ` (${pendingCount})` : ''}
                    </Button>
                </>
            }
            filterBar={
                <SearchFilterBar
                    id={`attribute-mapping-${platform}`}
                    search={search}
                    onSearchChange={onSearchChange}
                    searchPlaceholder={t('searchAttributes')}
                    activeCount={status !== 'all' ? 1 : 0}
                    onClear={() => {
                        onSearchChange('');
                        onStatusChange('all');
                    }}
                    variantValue={{ status }}
                    variantStandard={{ status: 'mapped' }}
                    onApplyVariant={(v) => onStatusChange((v.status as StatusFilter) ?? 'mapped')}
                    filters={
                        <FilterGroupItem filterKey="status" label={t('status')} active={status !== 'all'}>
                            <Select
                                className={styles.statusSelect}
                                value={status}
                                accessibleName={t('status')}
                                onChange={(e) => onStatusChange(e.detail.selectedOption.value as StatusFilter)}
                            >
                                <Option value="all">{t('statusAll')}</Option>
                                <Option value="mapped">{t('statusMapped')}</Option>
                                <Option value="unmapped">{t('statusUnmapped')}</Option>
                            </Select>
                        </FilterGroupItem>
                    }
                />
            }
        >
            <SmartTable<MappingAttributeRow>
                tableId={`attribute-mapping-${platform}`}
                defaultType="responsive"
                export={{ formats: ['xlsx', 'csv'], onExport: (format) => handleExport(format) }}
                title={t('attributeColumn')}
                header={
                    <div className={styles.header}>
                        <span className={styles.helpText}>{t(helpTextKey)}</span>
                        <MappingCoverageSummary payloadFields={coverage.payloadFields} platformAttributes={coverage.platformAttributes} />
                    </div>
                }
                columns={columns}
                rows={table.rows}
                getRowKey={(row) => row.id}
                rowHighlight={(row) => (hasPendingChange(row) ? 'Critical' : 'None')}
                emptyMessage={t('noAttributesFound')}
            />
        </ListReportPage>
    );
}
