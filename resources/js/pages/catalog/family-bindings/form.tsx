import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/navigation-down-arrow.js';
import '@ui5/webcomponents-icons/dist/navigation-up-arrow.js';
import '@ui5/webcomponents-icons/dist/vertical-grip.js';
import { Button, ComboBox, ComboBoxItemCustom, Icon, MessageStrip, Tag } from '@ui5/webcomponents-react';
import { type DragEvent, type FormEvent, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { FioriField, FioriFormGroup, ui5ValueState, valueStateOf } from '@/components/fiori-form';
import { TwoLineListItem } from '@/components/two-line-list-item';
import { useUnsavedChangesGuard } from '@/hooks/use-unsaved-changes-guard';

import { MasterFormPage } from '../master-crud';

interface FamilyRef {
    id: number;
    code: string;
    name: string;
}

interface GroupOption {
    id: number;
    code: string;
    name: string;
    /** "category › subcategory" */
    path: string;
    /** families already bound, in order */
    family_ids: number[];
}

interface Props {
    /** edit mode: the group being edited (fixed); create mode: null */
    group: GroupOption | null;
    /** create mode: every product group */
    groupOptions: GroupOption[];
    families: FamilyRef[];
    preselectedGroupId: number | null;
}

const URL = '/catalog/family-bindings';

const familyLabel = (f: FamilyRef) => (f.name && f.name !== f.code ? `${f.name} (${f.code})` : f.code);
const groupLabel = (g: GroupOption) => (g.name && g.name !== g.code ? `${g.code} — ${g.name}` : g.code);

export default function FamilyBindingForm({ group, groupOptions, families, preselectedGroupId }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const isEdit = group !== null;

    const preselected = !isEdit && preselectedGroupId ? (groupOptions.find((g) => g.id === preselectedGroupId) ?? null) : null;
    const initialGroup = group ?? preselected;

    const { data, setData, post, put, processing, errors, setError, clearErrors, isDirty } = useForm({
        group_id: (initialGroup?.id ?? '') as number | '',
        family_ids: (initialGroup?.family_ids ?? []) as number[],
    });
    const skipNavigationGuardRef = useUnsavedChangesGuard(isDirty);

    const selectedGroup = isEdit ? group : (groupOptions.find((g) => g.id === data.group_id) ?? null);
    const [familyPickerKey, setFamilyPickerKey] = useState(0);
    const [dragIndex, setDragIndex] = useState<number | null>(null);

    const familyById = useMemo(() => new Map(families.map((f) => [f.id, f])), [families]);
    const bound = data.family_ids.map((id) => familyById.get(id)).filter((f): f is FamilyRef => !!f);
    const unbound = families.filter((f) => !data.family_ids.includes(f.id));

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: t('familyBindings.title'), href: URL },
        { title: isEdit ? t('familyBindings.editTitle') : t('familyBindings.create'), href: '#' },
    ];

    const chooseGroup = (id: number | '') => {
        const next = id === '' ? null : (groupOptions.find((g) => g.id === id) ?? null);
        // a group that already has families → load its current set to continue from
        setData({ group_id: id, family_ids: next?.family_ids ?? [] });
        clearErrors('group_id', 'family_ids');
    };

    const setFamilies = (ids: number[]) => {
        setData('family_ids', ids);
        if (ids.length > 0) clearErrors('family_ids');
    };
    const move = (from: number, to: number) => {
        if (to < 0 || to >= data.family_ids.length || from === to) return;
        const next = [...data.family_ids];
        const [item] = next.splice(from, 1);
        next.splice(to, 0, item);
        setFamilies(next);
    };

    const onDragOver = (event: DragEvent<HTMLDivElement>, index: number) => {
        if (dragIndex === null) return;
        event.preventDefault();
        if (index !== dragIndex) {
            move(dragIndex, index);
            setDragIndex(index);
        }
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();
        let invalid = false;
        if (!isEdit && data.group_id === '') {
            setError('group_id', t('familyBindings.groupRequired'));
            invalid = true;
        }
        if (data.family_ids.length === 0) {
            setError('family_ids', t('familyBindings.familyRequired'));
            invalid = true;
        }
        if (invalid) return;

        skipNavigationGuardRef.current = true;
        const options = {
            onSuccess: () => router.visit(URL, { replace: true }),
            onFinish: () => {
                skipNavigationGuardRef.current = false;
            },
        };
        if (isEdit) put(`${URL}/${group.id}`, options);
        else post(URL, options);
    };

    const familyError = errors.family_ids ?? Object.entries(errors).find(([k]) => k.startsWith('family_ids.'))?.[1];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={isEdit ? t('familyBindings.editTitle') : t('familyBindings.create')} />
            <MasterFormPage
                title={isEdit ? t('familyBindings.editTitle') : t('familyBindings.create')}
                backHref={URL}
                processing={processing}
                onSubmit={submit}
                errors={errors}
                maxWidth={860}
            >
                <FioriFormGroup title={t('familyBindings.stepGroup')} description={t('familyBindings.stepGroupHelp')}>
                    <FioriField
                        label={t('familyBindings.productGroup')}
                        required
                        valueState={valueStateOf(errors.group_id)}
                        message={errors.group_id}
                        fieldMaxWidth={560}
                    >
                        {isEdit ? (
                            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem', paddingTop: '0.375rem' }}>
                                <span style={{ fontWeight: 600 }}>{groupLabel(group)}</span>
                                {group.path && (
                                    <span style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}>{group.path}</span>
                                )}
                            </div>
                        ) : (
                            <ComboBox
                                style={{ width: '100%' }}
                                placeholder={t('familyBindings.groupPlaceholder')}
                                filter="Contains"
                                showClearIcon
                                valueState={ui5ValueState(valueStateOf(errors.group_id))}
                                selectedValue={data.group_id === '' ? undefined : String(data.group_id)}
                                value={selectedGroup ? groupLabel(selectedGroup) : ''}
                                onInput={(e) => {
                                    if ((e.target.value ?? '') === '' && data.group_id !== '') chooseGroup('');
                                }}
                                onSelectionChange={(e) => {
                                    const id = e.detail.item?.value;
                                    chooseGroup(id ? Number(id) : '');
                                }}
                            >
                                {groupOptions.map((g) => (
                                    // text = what the field shows / filters on; the row itself is title + description
                                    <ComboBoxItemCustom key={g.id} value={String(g.id)} text={groupLabel(g)}>
                                        <TwoLineListItem title={g.name || g.code} description={[g.code, g.path].filter(Boolean).join(' · ')} />
                                    </ComboBoxItemCustom>
                                ))}
                            </ComboBox>
                        )}
                    </FioriField>
                    {!isEdit && selectedGroup && selectedGroup.family_ids.length > 0 && (
                        <MessageStrip design="Information" hideCloseButton style={{ marginTop: '0.5rem' }}>
                            {t('familyBindings.alreadyBound', { count: selectedGroup.family_ids.length })}
                        </MessageStrip>
                    )}
                </FioriFormGroup>

                <FioriFormGroup title={t('familyBindings.stepFamilies')} description={t('familyBindings.stepFamiliesHelp')}>
                    <FioriField label="" valueState={valueStateOf(familyError)} message={familyError} fullWidth>
                        {!selectedGroup ? (
                            <span style={{ color: 'var(--sapContent_LabelColor)', fontStyle: 'italic' }}>{t('familyBindings.selectGroupFirst')}</span>
                        ) : (
                            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem' }}>
                                <ComboBox
                                    key={familyPickerKey}
                                    style={{ width: '100%' }}
                                    // typeahead fires selection-change while typing — adding then would remount the field mid-typing
                                    noTypeahead
                                    filter="Contains"
                                    placeholder={t('addAttributeFamilyPlaceholder')}
                                    valueState={ui5ValueState(valueStateOf(familyError))}
                                    onSelectionChange={(e) => {
                                        const id = e.detail.item?.value;
                                        if (!id || e.detail.trigger === 'Typeahead') return;
                                        setFamilies([...data.family_ids, Number(id)]);
                                        // remount empty, ready for the next pick
                                        setFamilyPickerKey((k) => k + 1);
                                    }}
                                >
                                    {unbound.map((f) => (
                                        <ComboBoxItemCustom key={f.id} value={String(f.id)} text={familyLabel(f)}>
                                            <TwoLineListItem
                                                title={f.name || f.code}
                                                description={f.name && f.name !== f.code ? f.code : undefined}
                                            />
                                        </ComboBoxItemCustom>
                                    ))}
                                </ComboBox>

                                {bound.length === 0 ? (
                                    <span style={{ color: 'var(--sapContent_LabelColor)', fontStyle: 'italic' }}>
                                        {t('noAttributeFamiliesBound')}
                                    </span>
                                ) : (
                                    <>
                                        {bound.length > 1 && (
                                            <span style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}>
                                                {t('familyBindings.dragHint')}
                                            </span>
                                        )}
                                        <div style={{ display: 'flex', flexDirection: 'column', gap: '0.5rem' }}>
                                            {bound.map((family, index) => (
                                                <div
                                                    key={family.id}
                                                    draggable
                                                    onDragStart={(e) => {
                                                        e.dataTransfer.effectAllowed = 'move';
                                                        setDragIndex(index);
                                                    }}
                                                    onDragOver={(e) => onDragOver(e, index)}
                                                    onDrop={(e) => e.preventDefault()}
                                                    onDragEnd={() => setDragIndex(null)}
                                                    style={{
                                                        display: 'flex',
                                                        alignItems: 'center',
                                                        gap: '0.5rem',
                                                        padding: '0.25rem 0.5rem',
                                                        border: '1px solid var(--sapGroup_ContentBorderColor)',
                                                        borderRadius: 'var(--sapElement_BorderCornerRadius)',
                                                        background:
                                                            dragIndex === index
                                                                ? 'var(--sapList_SelectionBackgroundColor)'
                                                                : 'var(--sapList_Background)',
                                                        cursor: 'grab',
                                                    }}
                                                >
                                                    <Icon
                                                        name="vertical-grip"
                                                        style={{ width: '0.875rem', height: '0.875rem', color: 'var(--sapContent_IconColor)' }}
                                                    />
                                                    <span
                                                        style={{
                                                            minWidth: '1.5rem',
                                                            textAlign: 'right',
                                                            color: 'var(--sapContent_LabelColor)',
                                                            fontVariantNumeric: 'tabular-nums',
                                                        }}
                                                    >
                                                        {index + 1}.
                                                    </span>
                                                    <span style={{ flex: 1, display: 'flex', flexDirection: 'column' }}>
                                                        <span style={{ fontWeight: 600 }}>{family.name || family.code}</span>
                                                        {family.name && family.name !== family.code && (
                                                            <span
                                                                style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}
                                                            >
                                                                {family.code}
                                                            </span>
                                                        )}
                                                    </span>
                                                    {index === 0 && <Tag design="Information">{t('defaultFamilyBadge')}</Tag>}
                                                    <Button
                                                        design="Transparent"
                                                        icon="navigation-up-arrow"
                                                        disabled={index === 0}
                                                        tooltip={t('moveFamilyUp')}
                                                        accessibleName={t('moveFamilyUp')}
                                                        onClick={() => move(index, index - 1)}
                                                    />
                                                    <Button
                                                        design="Transparent"
                                                        icon="navigation-down-arrow"
                                                        disabled={index === bound.length - 1}
                                                        tooltip={t('moveFamilyDown')}
                                                        accessibleName={t('moveFamilyDown')}
                                                        onClick={() => move(index, index + 1)}
                                                    />
                                                    <Button
                                                        design="Transparent"
                                                        icon="delete"
                                                        tooltip={t('removeFamily')}
                                                        accessibleName={t('removeFamily')}
                                                        onClick={() => setFamilies(data.family_ids.filter((id) => id !== family.id))}
                                                    />
                                                </div>
                                            ))}
                                        </div>
                                    </>
                                )}
                            </div>
                        )}
                    </FioriField>
                </FioriFormGroup>
            </MasterFormPage>
        </AppLayout>
    );
}
