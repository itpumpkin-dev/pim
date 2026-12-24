import { ImportReferenceTable, monoStyle } from '@/components/import-reference-table';
import { useTranslation } from 'react-i18next';

interface Brand {
    code: string;
    name: string;
}

/** Brands with the codes a product file's brand column takes. */
export default function ImportReferenceBrands({ column, brands }: { column: string; brands: Brand[] }) {
    const { t } = useTranslation('import_export');

    return (
        <ImportReferenceTable
            tableId="import-reference-brands"
            title={t('referenceBrandsTitle')}
            description={t('referenceBrandsDescription', { column })}
            rows={brands}
            columns={() => [
                { key: 'name', header: t('referenceBrandName'), priority: 'always', render: (row) => row.name },
                {
                    key: 'code',
                    header: `${t('referenceBrandCode')} (${column})`,
                    priority: 'always',
                    render: (row) => <span style={monoStyle}>{row.code}</span>,
                },
            ]}
            searchText={(row) => `${row.code} ${row.name}`}
            headerFilters={{ name: { type: 'text' }, code: { type: 'text' } }}
            getRowKey={(row) => row.code}
            emptyMessage={t('referenceEmpty')}
        />
    );
}
