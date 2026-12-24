import { ImportReferenceTable, NameWithCode } from '@/components/import-reference-table';
import { useTranslation } from 'react-i18next';

interface Level {
    code: string;
    name: string;
}

interface Row {
    id: number;
    /** root first: หมวดสินค้า, หมวดย่อยสินค้า, กลุ่มสินค้า */
    levels: Level[];
}

/** The category tree with the codes of a product file's pcatname / psubcatname / productgroupname columns. */
export default function ImportReferenceCategories({ rows }: { rows: Row[] }) {
    const { t } = useTranslation('import_export');
    const level = (index: number, header: string, column: string) => ({
        key: column,
        header: `${header} (${column})`,
        priority: 'always' as const,
        render: (row: Row) => (row.levels[index] ? <NameWithCode name={row.levels[index].name} code={row.levels[index].code} /> : '—'),
    });

    return (
        <ImportReferenceTable
            tableId="import-reference-categories"
            title={t('referenceCategoriesTitle')}
            description={t('referenceCategoriesDescription')}
            rows={rows}
            columns={() => [
                level(0, t('referenceLevel1'), 'pcatname'),
                level(1, t('referenceLevel2'), 'psubcatname'),
                level(2, t('referenceLevel3'), 'productgroupname'),
            ]}
            searchText={(row) => row.levels.map((l) => `${l.code} ${l.name}`).join(' ')}
            headerFilters={Object.fromEntries(
                ['pcatname', 'psubcatname', 'productgroupname'].map((column, index) => [
                    column,
                    { type: 'text' as const, value: (row: Row) => (row.levels[index] ? [row.levels[index].name, row.levels[index].code] : null) },
                ]),
            )}
            getRowKey={(row) => row.id}
            emptyMessage={t('referenceEmpty')}
        />
    );
}
