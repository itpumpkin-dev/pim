import { downloadFile } from '@/components/file-export-dialog';
import type { SmartTableExport } from '@/components/list-report/smart-table';

/**
 * Export of a master page, for its SmartTable's Export / Export As… — the same file as the
 * import wizard's "sample with existing data" for `type`, so it can be edited and imported
 * straight back (MasterExportController). "Export" makes XLSX; "Export As…" offers CSV too.
 */
export function masterTableExport(type: string): SmartTableExport {
    return {
        formats: ['xlsx', 'csv'],
        tooltip: 'ส่งออกข้อมูล (นำเข้ากลับได้)',
        onExport: (format) => downloadFile(`/catalog/master-export/${type}?format=${format}`),
    };
}
