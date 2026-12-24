import { ImportReferenceTable, monoStyle } from '@/components/import-reference-table';
import { router } from '@inertiajs/react';
import { ComboBox, ComboBoxItem, FilterGroupItem, Tag } from '@ui5/webcomponents-react';
import { useTranslation } from 'react-i18next';

interface Group {
    id: number;
    /** "หมวดสินค้า > หมวดย่อยสินค้า > กลุ่มสินค้า" */
    label: string;
    code: string;
}

interface Row {
    /** the attribute's label */
    attribute: string;
    /** the file's column (attribute code) */
    column: string;
    multiple: boolean;
    option: string;
    /** what goes in the cell */
    code: string;
}

/**
 * A product group's select / multiselect columns and the option codes they take — like Shopee's
 * "หน้ารายการเชื่อมหมวดหมู่ - ตัวเลือกสินค้า".
 */
export default function ImportReferenceOptions({ groups, category, rows }: { groups: Group[]; category: number | null; rows: Row[] }) {
    const { t } = useTranslation('import_export');
    const selected = groups.find((g) => g.id === category) ?? null;
    const pick = (id: number | null) =>
        router.get('/import-export/imports/reference/options', id ? { category: id } : {}, { preserveState: false, preserveScroll: true });

    return (
        <ImportReferenceTable
            tableId="import-reference-options"
            title={t('referenceOptionsTitle')}
            description={t('referenceOptionsDescription')}
            rows={rows}
            filters={
                <FilterGroupItem filterKey="group" label={t('referenceProductGroup')} active={selected !== null} required>
                    <ComboBox
                        accessibleName={t('referenceProductGroup')}
                        placeholder={t('referencePickGroup')}
                        filter="Contains"
                        style={{ minWidth: '24rem' }}
                        value={selected ? `${selected.label} (${selected.code})` : ''}
                        onSelectionChange={(e) => {
                            const text = e.detail.item?.text;
                            const group = groups.find((g) => `${g.label} (${g.code})` === text);
                            if (group && group.id !== category) pick(group.id);
                        }}
                    >
                        {groups.map((g) => (
                            <ComboBoxItem key={g.id} text={`${g.label} (${g.code})`} />
                        ))}
                    </ComboBox>
                </FilterGroupItem>
            }
            columns={(pageRows) => [
                {
                    key: 'attribute',
                    header: t('referenceAttribute'),
                    priority: 'always',
                    // like Shopee's page: an attribute's name only on its first row
                    render: (row) =>
                        pageRows[pageRows.indexOf(row) - 1]?.column === row.column ? null : (
                            <span style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem', alignItems: 'flex-start' }}>
                                <span>{row.attribute}</span>
                                <span style={{ ...monoStyle, fontSize: '0.8125rem', color: 'var(--sapContent_LabelColor)' }}>{row.column}</span>
                                {row.multiple && (
                                    <Tag design="Information" hideStateIcon>
                                        {t('referenceMultiple')}
                                    </Tag>
                                )}
                            </span>
                        ),
                },
                { key: 'option', header: t('referenceOption'), priority: 'always', render: (row) => row.option },
                {
                    key: 'code',
                    header: t('referenceOptionCode'),
                    priority: 'always',
                    render: (row) => <span style={monoStyle}>{row.code}</span>,
                },
            ]}
            searchText={(row) => `${row.attribute} ${row.column} ${row.option} ${row.code}`}
            headerFilters={{
                attribute: { type: 'text', value: (row) => [row.attribute, row.column] },
                option: { type: 'text' },
                code: { type: 'text' },
            }}
            getRowKey={(row) => `${row.column}:${row.code}`}
            emptyMessage={selected ? t('referenceOptionsNone') : t('referencePickGroupFirst')}
        />
    );
}
