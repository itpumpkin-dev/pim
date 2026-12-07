import '@ui5/webcomponents-icons/dist/slim-arrow-left.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-right.js';
import '@ui5/webcomponents-icons/dist/sys-first-page.js';
import '@ui5/webcomponents-icons/dist/sys-last-page.js';
import { Button, Label, Option, Select } from '@ui5/webcomponents-react';

/**
 * Compact pager for the SmartTable toolbar (`toolbarEnd`): optional rows-per-page
 * select, "หน้า x / y" and first / previous / next / last buttons.
 */
export function ListPager({
    currentPage,
    lastPage,
    onPageChange,
    perPage,
    perPageOptions = [10, 15, 25, 50, 100],
    onPerPageChange,
}: {
    currentPage: number;
    lastPage: number;
    onPageChange: (page: number) => void;
    perPage?: number;
    perPageOptions?: number[];
    onPerPageChange?: (perPage: number) => void;
}) {
    const last = Math.max(1, lastPage);
    const atStart = currentPage <= 1;
    const atEnd = currentPage >= last;
    const options = perPage !== undefined && !perPageOptions.includes(perPage) ? [...perPageOptions, perPage].sort((a, b) => a - b) : perPageOptions;

    return (
        <span style={{ display: 'inline-flex', flexWrap: 'wrap', alignItems: 'center', gap: '0.5rem' }}>
            {onPerPageChange && perPage !== undefined && (
                <span style={{ display: 'inline-flex', alignItems: 'center', gap: '0.375rem' }}>
                    <Select
                        accessibleName="แถวต่อหน้า"
                        style={{ width: '5rem' }}
                        value={String(perPage)}
                        onChange={(e) => onPerPageChange(Number(e.detail.selectedOption.value))}
                    >
                        {options.map((n) => (
                            <Option key={n} value={String(n)}>
                                {n}
                            </Option>
                        ))}
                    </Select>
                    <Label>ต่อหน้า</Label>
                </span>
            )}
            <Label>
                หน้า {currentPage} / {last}
            </Label>
            <span style={{ display: 'inline-flex', gap: '0.125rem' }}>
                <Button
                    design="Transparent"
                    icon="sys-first-page"
                    tooltip="หน้าแรก"
                    accessibleName="หน้าแรก"
                    disabled={atStart}
                    onClick={() => onPageChange(1)}
                />
                <Button
                    design="Transparent"
                    icon="slim-arrow-left"
                    tooltip="หน้าก่อน"
                    accessibleName="หน้าก่อน"
                    disabled={atStart}
                    onClick={() => onPageChange(currentPage - 1)}
                />
                <Button
                    design="Transparent"
                    icon="slim-arrow-right"
                    tooltip="หน้าถัดไป"
                    accessibleName="หน้าถัดไป"
                    disabled={atEnd}
                    onClick={() => onPageChange(currentPage + 1)}
                />
                <Button
                    design="Transparent"
                    icon="sys-last-page"
                    tooltip="หน้าสุดท้าย"
                    accessibleName="หน้าสุดท้าย"
                    disabled={atEnd}
                    onClick={() => onPageChange(last)}
                />
            </span>
        </span>
    );
}
