import '@ui5/webcomponents-icons/dist/navigation-down-arrow.js';
import '@ui5/webcomponents-icons/dist/navigation-up-arrow.js';
import { Bar, Button, CheckBox, Dialog, Label, Text } from '@ui5/webcomponents-react';
import { useEffect, useState } from 'react';

export interface TableColumnPrefs {
    /** every column key, in display order */
    order: string[];
    hidden: string[];
    /** grid table: the columns frozen at the start (the header menu's Freeze), in the order frozen */
    frozen?: string[];
}

export interface TableSettingsColumn {
    key: string;
    label: string;
    /** can't be hidden (the row's identity / its actions) */
    required?: boolean;
}

/**
 * "Table Settings" of a SAP SmartTable (table personalisation): tick which
 * columns show and move them up / down. Changes apply on OK; Reset goes back
 * to `defaults`.
 */
export function TableSettingsDialog({
    open,
    columns,
    prefs,
    defaults,
    onClose,
    onSave,
    onResetWidths,
}: {
    open: boolean;
    columns: TableSettingsColumn[];
    prefs: TableColumnPrefs;
    defaults: TableColumnPrefs;
    onClose: () => void;
    onSave: (prefs: TableColumnPrefs) => void;
    /** shows "reset column widths" — puts every dragged column back to its own width right away */
    onResetWidths?: () => void;
}) {
    const [draft, setDraft] = useState<TableColumnPrefs>(prefs);
    useEffect(() => {
        if (open) setDraft(prefs);
    }, [open, prefs]);

    const byKey = new Map(columns.map((c) => [c.key, c]));
    const ordered = draft.order.map((k) => byKey.get(k)).filter((c): c is TableSettingsColumn => Boolean(c));
    const shownCount = ordered.filter((c) => !draft.hidden.includes(c.key)).length;

    const move = (index: number, by: -1 | 1) =>
        setDraft((d) => {
            const order = [...d.order];
            const target = index + by;
            if (target < 0 || target >= order.length) return d;
            [order[index], order[target]] = [order[target], order[index]];
            return { ...d, order };
        });
    const toggle = (key: string, shown: boolean) =>
        setDraft((d) => ({ ...d, hidden: shown ? d.hidden.filter((k) => k !== key) : [...d.hidden, key] }));

    return (
        <Dialog
            open={open}
            onClose={onClose}
            headerText="ตั้งค่าตาราง"
            style={{ width: 'min(28rem, calc(100vw - 2rem))' }}
            footer={
                <Bar
                    design="Footer"
                    startContent={
                        <>
                            <Button design="Transparent" onClick={() => setDraft(defaults)}>
                                รีเซ็ต
                            </Button>
                            {onResetWidths && (
                                <Button design="Transparent" tooltip="คืนความกว้างคอลัมน์ที่ลากปรับไว้เป็นค่าเริ่มต้น" onClick={onResetWidths}>
                                    รีเซ็ตความกว้าง
                                </Button>
                            )}
                        </>
                    }
                    endContent={
                        <>
                            <Button
                                design="Emphasized"
                                onClick={() => {
                                    onSave(draft);
                                    onClose();
                                }}
                            >
                                ตกลง
                            </Button>
                            <Button design="Transparent" onClick={onClose}>
                                ยกเลิก
                            </Button>
                        </>
                    }
                />
            }
        >
            <Label style={{ display: 'block', marginBottom: '0.5rem' }}>
                คอลัมน์ ({shownCount}/{ordered.length})
            </Label>
            <div role="list" style={{ display: 'flex', flexDirection: 'column' }}>
                {ordered.map((c, i) => (
                    <div
                        key={c.key}
                        role="listitem"
                        style={{
                            display: 'flex',
                            alignItems: 'center',
                            gap: '0.25rem',
                            padding: '0.125rem 0',
                            borderBottom: '1px solid var(--sapList_BorderColor)',
                        }}
                    >
                        <CheckBox
                            accessibleName={c.label}
                            checked={!draft.hidden.includes(c.key)}
                            disabled={c.required}
                            onChange={(e) => toggle(c.key, e.target.checked)}
                        />
                        <Text style={{ flex: 1 }}>
                            {c.label}
                            {c.required ? ' (จำเป็น)' : ''}
                        </Text>
                        <Button design="Transparent" icon="navigation-up-arrow" tooltip="เลื่อนขึ้น" disabled={i === 0} onClick={() => move(i, -1)} />
                        <Button
                            design="Transparent"
                            icon="navigation-down-arrow"
                            tooltip="เลื่อนลง"
                            disabled={i === ordered.length - 1}
                            onClick={() => move(i, 1)}
                        />
                    </div>
                ))}
            </div>
        </Dialog>
    );
}
