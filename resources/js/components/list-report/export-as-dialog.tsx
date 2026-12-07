import { Bar, Button, Dialog, Label, Option, Select, Title } from '@ui5/webcomponents-react';
import { useEffect, useState } from 'react';

export type ExportFormat = 'xlsx' | 'csv';

const FORMAT_LABEL: Record<ExportFormat, string> = {
    xlsx: 'Microsoft Excel (.xlsx)',
    csv: 'CSV (.csv)',
};

/**
 * SmartTable "Export As…" (sap.ui.export ExportDialog, trimmed down): choose the file format,
 * then export. Opened from the table's export menu.
 */
export function ExportAsDialog({
    open,
    formats,
    onClose,
    onExport,
}: {
    open: boolean;
    formats: ExportFormat[];
    onClose: () => void;
    onExport: (format: ExportFormat) => void;
}) {
    const [format, setFormat] = useState<ExportFormat>(formats[0] ?? 'xlsx');
    useEffect(() => {
        if (open) setFormat(formats[0] ?? 'xlsx');
    }, [open, formats]);

    return (
        <Dialog
            open={open}
            onClose={onClose}
            style={{ width: 'min(28rem, calc(100vw - 2rem))' }}
            header={<Bar startContent={<Title level="H5">ส่งออกเป็น</Title>} />}
            footer={
                <Bar
                    design="Footer"
                    endContent={
                        <>
                            <Button
                                design="Emphasized"
                                onClick={() => {
                                    onClose();
                                    onExport(format);
                                }}
                            >
                                ส่งออก
                            </Button>
                            <Button design="Transparent" onClick={onClose}>
                                ยกเลิก
                            </Button>
                        </>
                    }
                />
            }
        >
            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem', padding: '0.5rem 0' }}>
                <Label for="export-as-format" showColon>
                    รูปแบบไฟล์
                </Label>
                <Select id="export-as-format" value={format} onChange={(e) => setFormat(e.detail.selectedOption.value as ExportFormat)}>
                    {formats.map((f) => (
                        <Option key={f} value={f}>
                            {FORMAT_LABEL[f]}
                        </Option>
                    ))}
                </Select>
            </div>
        </Dialog>
    );
}
