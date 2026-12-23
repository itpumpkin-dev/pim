import { SearchablePicker } from '@/components/manage-columns-dialog';
import { Bar, Button, Dialog, MessageStrip, Text } from '@ui5/webcomponents-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

/** above this many shown columns the grid gets slow again — say so */
const MANY = 60;

/**
 * Which of a work grid's columns show (for this user, in this browser). A grid can have hundreds
 * of columns; drawing them all at once makes the table slow, so it shows a few and this picks.
 */
export function ColumnFilterDialog({
    open,
    columns,
    shownIds,
    defaultIds,
    onClose,
    onApply,
}: {
    open: boolean;
    columns: { id: number; code: string; name: string }[];
    shownIds: number[];
    defaultIds: number[];
    onClose: () => void;
    onApply: (ids: number[]) => void;
}) {
    const { t } = useTranslation('catalog');
    const [draft, setDraft] = useState<number[]>(shownIds);
    useEffect(() => {
        if (open) setDraft(shownIds);
    }, [open, shownIds]);
    const items = useMemo(() => columns.map((c) => ({ id: c.id, text: c.name, description: c.name === c.code ? undefined : c.code })), [columns]);

    return (
        <Dialog
            open={open}
            onClose={onClose}
            headerText={t('workGrids.columnFilterTitle')}
            // drag the corner to make it bigger: the list of columns grows with it
            resizable
            draggable
            style={{
                width: 'min(34rem, calc(100vw - 2rem))',
                height: 'min(36rem, calc(100vh - 4rem))',
                minWidth: 'min(24rem, calc(100vw - 2rem))',
                minHeight: 'min(24rem, calc(100vh - 4rem))',
            }}
            footer={
                <Bar
                    design="Footer"
                    startContent={
                        <Button design="Transparent" onClick={() => setDraft(defaultIds)}>
                            {t('workGrids.columnFilterReset', { count: defaultIds.length })}
                        </Button>
                    }
                    endContent={
                        <>
                            <Button
                                design="Emphasized"
                                onClick={() => {
                                    // keep the grid's own column order
                                    const picked = new Set(draft);
                                    onApply(columns.filter((c) => picked.has(c.id)).map((c) => c.id));
                                    onClose();
                                }}
                            >
                                {t('workGrids.columnFilterApply')}
                            </Button>
                            <Button design="Transparent" onClick={onClose}>
                                {t('cancel')}
                            </Button>
                        </>
                    }
                />
            }
        >
            <div style={{ display: 'flex', flexDirection: 'column', height: '100%', minHeight: 0 }}>
                <Text style={{ display: 'block', marginBottom: '0.5rem', color: 'var(--sapContent_LabelColor)' }}>
                    {t('workGrids.columnFilterHelp')}
                </Text>
                {draft.length > MANY && (
                    <MessageStrip design="Critical" hideCloseButton style={{ marginBottom: '0.5rem' }}>
                        {t('workGrids.columnFilterMany', { count: draft.length })}
                    </MessageStrip>
                )}
                {open && (
                    <SearchablePicker
                        items={items}
                        selectedIds={draft}
                        onPick={setDraft}
                        searchPlaceholder={t('workGrids.columnFilterSearch')}
                        selectedText={(count) => t('workGrids.columnFilterSelected', { count })}
                        moreText={(count) => t('manageColumnsMoreFamilies', { count })}
                        noDataText={t('workGrids.columnFilterNone')}
                        clearText={t('manageColumnsClearFamilies')}
                        selectAllText={(count) => t('manageColumnsSelectAll', { count })}
                        fill
                    />
                )}
            </div>
        </Dialog>
    );
}
