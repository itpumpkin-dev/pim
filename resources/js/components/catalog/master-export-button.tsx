import '@ui5/webcomponents-icons/dist/download.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-down.js';
import { downloadFile } from '@/components/file-export-dialog';
import { Button, Menu, MenuItem } from '@ui5/webcomponents-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';

/**
 * "Download" (CSV / XLSX) for a master page — the same file as the import
 * wizard's "sample with existing data" for `type`, so it can be edited and
 * imported straight back (MasterExportController).
 */
export function MasterExportButton({ type }: { type: string }) {
    const { t } = useTranslation('catalog');
    const [open, setOpen] = useState(false);
    const id = `master-export-${useId().replace(/[^a-zA-Z0-9-]/g, '')}`;

    const download = (format: 'csv' | 'xlsx') => {
        setOpen(false);
        downloadFile(`/catalog/master-export/${type}?format=${format}`);
    };

    return (
        <>
            <Button id={id} icon="download" endIcon="slim-arrow-down" onClick={() => setOpen((o) => !o)}>
                {t('download')}
            </Button>
            <Menu opener={id} open={open} onClose={() => setOpen(false)}>
                <MenuItem icon="download" text="CSV" onClick={() => download('csv')} />
                <MenuItem icon="download" text="XLSX" onClick={() => download('xlsx')} />
            </Menu>
        </>
    );
}
