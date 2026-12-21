import { ManageColumnsDialog } from '@/components/manage-columns-dialog';
import { router } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';

const URL = '/catalog/work-grids';

export interface AttributeOption {
    id: number;
    code: string;
    name: string;
}

/**
 * Customize Field: a grid's attribute columns, picked one by one, by attribute family or by
 * product group. Saves at once (PUT work-grids/{id}/columns), apart from any other dialog's Save.
 */
export function WorkGridColumnsDialog({
    open,
    gridId,
    selected,
    attributeOptions,
    attributeFamilies,
    onClose,
    onSaved,
    onError,
}: {
    open: boolean;
    gridId: number;
    selected: number[];
    attributeOptions: AttributeOption[];
    attributeFamilies: AttributeOption[];
    onClose: () => void;
    onSaved?: (columns: number[]) => void;
    onError: (message: string) => void;
}) {
    const { t } = useTranslation('catalog');

    return (
        <ManageColumnsDialog
            open={open}
            size="large"
            onClose={onClose}
            columns={attributeOptions.map((a) => ({ key: String(a.id), label: a.name === a.code ? a.code : `${a.name} (${a.code})` }))}
            families={attributeFamilies}
            loadProductGroups={() =>
                fetch(`${URL}/product-groups`, { headers: { Accept: 'application/json' } })
                    .then((res) => res.json() as Promise<{ groups: { id: number; code: string; name: string; family_ids: number[] }[] }>)
                    .then((body) => body.groups.map((g) => ({ id: g.id, code: g.code, name: g.name, familyIds: g.family_ids })))
            }
            loadFamilyGroups={(familyIds) =>
                fetch(`${URL}/family-groups?${familyIds.map((id) => `ids[]=${id}`).join('&')}`, { headers: { Accept: 'application/json' } })
                    .then(
                        (res) =>
                            res.json() as Promise<{
                                families: Record<string, { id: number | null; code: string | null; name: string | null; attribute_ids: number[] }[]>;
                            }>,
                    )
                    .then((body) =>
                        Object.fromEntries(
                            Object.entries(body.families).map(([familyId, groups]) => [
                                Number(familyId),
                                groups.map((g) => ({
                                    key: String(g.id ?? 'none'),
                                    label: g.code ? (g.name && g.name !== g.code ? `${g.name} (${g.code})` : g.code) : '',
                                    columnKeys: g.attribute_ids.map(String),
                                })),
                            ]),
                        ),
                    )
            }
            selected={selected.map(String)}
            onApply={(picked) => {
                const columns = picked.map(Number);
                router.put(
                    `${URL}/${gridId}/columns`,
                    { columns },
                    {
                        preserveScroll: true,
                        preserveState: true,
                        onSuccess: () => onSaved?.(columns),
                        onError: (errors) => onError(Object.values(errors)[0] ?? t('workGrids.columnsSaveFailed')),
                    },
                );
            }}
        />
    );
}
