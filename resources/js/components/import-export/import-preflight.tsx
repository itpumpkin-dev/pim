import '@ui5/webcomponents-icons/dist/message-warning.js';
import '@ui5/webcomponents-icons/dist/status-negative.js';
import '@ui5/webcomponents-icons/dist/status-positive.js';
import { BusyIndicator, Icon, Table, TableCell, TableHeaderCell, TableHeaderRow, TableRow, Text, Title } from '@ui5/webcomponents-react';
import { useEffect, useMemo, useState } from 'react';

import { ColumnResizer, useColumnWidths } from '@/components/table-column-resize';
import { useTranslation } from 'react-i18next';
import * as XLSX from 'xlsx';

/** the sheet to fill in of PIM's products template — ProductImportTemplate::DATA_SHEETS */
const DATA_SHEETS = ['ข้อมูลนำเข้า', 'Import data', '导入数据'];

// Validation scans the whole file, but caps the row count it walks so a
// pathologically large upload can't lock the tab up. The preview table only
// ever shows the first handful of rows.
const PREVIEW_ROW_LIMIT = 8;
const MAX_SCAN_ROWS = 20000;

interface ColumnSchema {
    columns: string[];
    required: string[];
    labels: Record<string, string>;
}

export interface PreflightSchema extends ColumnSchema {
    /** a second accepted file layout (categories: ERP file or one row per category) */
    alternate?: ColumnSchema;
}

interface Props {
    file: File | null;
    fileFormat: string;
    fieldSeparator: string;
    schema: PreflightSchema | null;
}

type CheckTone = 'pass' | 'warn' | 'fail';
interface CheckItem {
    tone: CheckTone;
    text: string;
}

const normalize = (value: string) => value.trim().toLowerCase();

export default function ImportPreflight({ file, fileFormat, fieldSeparator, schema: givenSchema }: Props) {
    const { t } = useTranslation('import_export');
    const [rows, setRows] = useState<string[][]>([]);
    const { widths: previewWidths, setWidth: setPreviewWidth } = useColumnWidths();
    const [truncated, setTruncated] = useState(false);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!file) {
            setRows([]);
            setError(null);
            setLoading(false);
            setTruncated(false);
            return;
        }

        let cancelled = false;
        setLoading(true);
        setError(null);

        (async () => {
            try {
                const workbook =
                    fileFormat === 'csv'
                        ? XLSX.read(await file.text(), { type: 'string', FS: fieldSeparator || ',' })
                        : XLSX.read(await file.arrayBuffer(), { type: 'array' });

                // PIM's products template: its sheet to fill in, whichever sheet it was saved on (ProductImportTemplate::DATA_SHEETS)
                const sheetName = workbook.SheetNames.find((name) => DATA_SHEETS.includes(name)) ?? workbook.SheetNames[0];
                const sheet = workbook.Sheets[sheetName];
                const data = XLSX.utils.sheet_to_json<unknown[]>(sheet, { header: 1, blankrows: false, defval: '' });
                const capped = data.slice(0, MAX_SCAN_ROWS + 1);
                const parsed = capped.map((row) => (row as unknown[]).map((cell) => (cell === undefined || cell === null ? '' : String(cell))));

                if (!cancelled) {
                    setRows(parsed);
                    setTruncated(data.length > capped.length);
                }
            } catch {
                if (!cancelled) {
                    setError(t('previewError'));
                }
            } finally {
                if (!cancelled) {
                    setLoading(false);
                }
            }
        })();

        return () => {
            cancelled = true;
        };
    }, [file, fileFormat, fieldSeparator, t]);

    const headers = useMemo(() => rows[0] ?? [], [rows]);
    const dataRows = useMemo(() => rows.slice(1), [rows]);

    // When two layouts are accepted, check the file against the one its
    // header row matches best.
    const schema = useMemo<ColumnSchema | null>(() => {
        if (!givenSchema?.alternate) return givenSchema;
        const hits = (s: ColumnSchema) => {
            const known = new Set(s.columns.flatMap((code) => [normalize(code), normalize(s.labels[code] ?? code)]));
            return headers.filter((h) => known.has(normalize(h))).length;
        };
        return hits(givenSchema.alternate) > hits(givenSchema) ? givenSchema.alternate : givenSchema;
    }, [givenSchema, headers]);

    // Which schema column (by code) each file header maps to — a header
    // matches either the raw code or its localized label, same rule the
    // server's RowHeaderNormalizer applies when the file is actually read.
    const headerCodeByIndex = useMemo(() => {
        if (!schema) return [];
        const bySlug = new Map<string, string>();
        for (const code of schema.columns) {
            bySlug.set(normalize(code), code);
            const label = schema.labels[code];
            if (label) bySlug.set(normalize(label), code);
        }
        return headers.map((header) => bySlug.get(normalize(header)) ?? null);
    }, [headers, schema]);

    const checks = useMemo<CheckItem[]>(() => {
        if (!schema || rows.length === 0) return [];

        const items: CheckItem[] = [];
        const mappedCodes = new Set(headerCodeByIndex.filter((code): code is string => code !== null));
        const labelFor = (code: string) => schema.labels[code] ?? code;

        // Required columns present?
        const missingRequired = schema.required.filter((code) => !mappedCodes.has(code));
        if (missingRequired.length === 0) {
            items.push({ tone: 'pass', text: t('preflightRequiredPresent') });
        } else {
            items.push({
                tone: 'fail',
                text: t('preflightRequiredMissing', { columns: missingRequired.map(labelFor).join(', ') }),
            });
        }

        // Unknown columns (ignored on import).
        const unknown = headers.filter((_, idx) => headerCodeByIndex[idx] === null && headers[idx].trim() !== '');
        if (unknown.length > 0) {
            items.push({ tone: 'warn', text: t('preflightUnknownColumns', { columns: unknown.join(', ') }) });
        }

        // Row count.
        if (dataRows.length === 0) {
            items.push({ tone: 'fail', text: t('preflightNoRows') });
        } else {
            items.push({
                tone: 'pass',
                text: truncated ? t('preflightRowCountCapped', { count: dataRows.length }) : t('preflightRowCount', { count: dataRows.length }),
            });
        }

        // Empty cells in a required column.
        schema.required.forEach((code) => {
            const idx = headerCodeByIndex.indexOf(code);
            if (idx === -1 || dataRows.length === 0) return;
            const blank = dataRows.filter((row) => (row[idx] ?? '').trim() === '').length;
            if (blank > 0) {
                items.push({ tone: 'fail', text: t('preflightEmptyCells', { column: labelFor(code), count: blank }) });
            }
        });

        // Duplicate SKU (products).
        const skuIdx = headerCodeByIndex.indexOf('sku');
        if (skuIdx !== -1 && dataRows.length > 0) {
            const seen = new Set<string>();
            const dupes = new Set<string>();
            for (const row of dataRows) {
                const sku = (row[skuIdx] ?? '').trim();
                if (sku === '') continue;
                if (seen.has(sku)) dupes.add(sku);
                else seen.add(sku);
            }
            if (dupes.size > 0) {
                items.push({ tone: 'warn', text: t('preflightDuplicateSku', { count: dupes.size }) });
            }
        }

        if (items.every((item) => item.tone === 'pass')) {
            items.push({ tone: 'pass', text: t('preflightAllGood') });
        }

        return items;
    }, [schema, rows, headers, headerCodeByIndex, dataRows, truncated, t]);

    if (!file) return null;

    const toneColor: Record<CheckTone, string> = {
        pass: 'var(--sapPositiveColor)',
        warn: 'var(--sapCriticalColor)',
        fail: 'var(--sapNegativeColor)',
    };
    const toneIcon: Record<CheckTone, string> = {
        pass: 'status-positive',
        warn: 'message-warning',
        fail: 'status-negative',
    };
    const secondary = { color: 'var(--sapContent_LabelColor)' };
    const border = '1px solid var(--sapList_BorderColor)';

    return (
        <div style={{ marginTop: '1rem' }}>
            <Title level="H6" size="H6" style={{ marginBottom: '0.5rem' }}>
                {t('preflightTitle')}
            </Title>

            {loading && (
                <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
                    <BusyIndicator active delay={0} size="S" />
                    <Text style={secondary}>{t('previewLoading')}</Text>
                </div>
            )}

            {!loading && error && <Text style={{ color: 'var(--sapNegativeTextColor, var(--sapNegativeColor))' }}>{error}</Text>}

            {!loading && !error && rows.length === 0 && <Text style={secondary}>{t('previewEmpty')}</Text>}

            {!loading && !error && rows.length > 0 && (
                <div style={{ display: 'flex', flexDirection: 'column', gap: '1rem' }}>
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '0.375rem' }}>
                        {checks.map((item, idx) => (
                            <div key={idx} style={{ display: 'flex', alignItems: 'flex-start', gap: '0.5rem' }}>
                                <Icon
                                    name={toneIcon[item.tone]}
                                    style={{ width: 18, height: 18, color: toneColor[item.tone], marginTop: 1, flexShrink: 0 }}
                                />
                                <Text>{item.text}</Text>
                            </div>
                        ))}
                    </div>

                    <div style={{ border, borderRadius: 'var(--sapElement_BorderCornerRadius)', overflow: 'hidden' }}>
                        <Table
                            overflowMode="Scroll"
                            headerRow={
                                <TableHeaderRow>
                                    {headers.map((header, idx) => (
                                        <TableHeaderCell
                                            key={idx}
                                            minWidth="8rem"
                                            width={previewWidths[idx]}
                                            style={
                                                headerCodeByIndex[idx] === null && header.trim() !== ''
                                                    ? { color: 'var(--sapCriticalTextColor, var(--sapCriticalColor))' }
                                                    : undefined
                                            }
                                        >
                                            {header || '\u00a0'}
                                            <ColumnResizer onResize={(width, done) => setPreviewWidth(String(idx), width, done)} />
                                        </TableHeaderCell>
                                    ))}
                                </TableHeaderRow>
                            }
                        >
                            {dataRows.slice(0, PREVIEW_ROW_LIMIT).map((row, rIdx) => (
                                <TableRow key={rIdx} rowKey={String(rIdx)}>
                                    {headers.map((_, cIdx) => (
                                        <TableCell key={cIdx}>
                                            <Text maxLines={1}>{String(row[cIdx] ?? '')}</Text>
                                        </TableCell>
                                    ))}
                                </TableRow>
                            ))}
                        </Table>
                    </div>
                    <Text style={{ ...secondary, fontSize: 'var(--sapFontSmallSize)' }}>
                        {t('previewRowsNote', { count: Math.min(dataRows.length, PREVIEW_ROW_LIMIT) })}
                    </Text>
                </div>
            )}
        </div>
    );
}
