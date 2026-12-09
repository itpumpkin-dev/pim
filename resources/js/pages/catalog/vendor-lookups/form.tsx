import { FioriField, FioriFormGroup, ui5ValueState, valueStateOf } from '@/components/fiori-form';
import { useUnsavedChangesGuard } from '@/hooks/use-unsaved-changes-guard';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import { CheckBox, Input, StepInput, TextArea } from '@ui5/webcomponents-react';
import { type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';

import { MasterFormPage } from '../master-crud';
import { type VendorLookup } from './index';

interface Props {
    lookup: VendorLookup;
    item: { id: number; code: string; name: string; description: string | null; sort_order: number; is_active: boolean } | null;
    nextSortOrder: number;
    canEditCode: boolean;
    /** vendors using this code — renaming the code rewrites it on them */
    vendorsCount?: number;
}

/** create / edit one row of a vendor settings master (VendorLookupController) */
export default function VendorLookupForm({ lookup, item, nextSortOrder, canEditCode, vendorsCount = 0 }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const k = (key: string) => t(`vendorLookups.${lookup.kind}.${key}`);
    const c = (key: string, options?: Record<string, unknown>) => t(`vendorLookups.${key}`, options);
    const title = item ? k('edit') : k('create');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('vendors'), href: '/catalog/vendors' },
        { title: k('title'), href: lookup.url },
        { title, href: '#' },
    ];

    const { data, setData, post, put, processing, errors, isDirty } = useForm({
        code: item?.code ?? '',
        name: item?.name ?? '',
        description: item?.description ?? '',
        sort_order: item?.sort_order ?? nextSortOrder,
        is_active: item?.is_active ?? true,
    });
    const skipNavigationGuardRef = useUnsavedChangesGuard(isDirty);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        skipNavigationGuardRef.current = true;
        const options = {
            onFinish: () => {
                skipNavigationGuardRef.current = false;
            },
        };
        if (item) put(`${lookup.url}/${item.id}`, options);
        else post(lookup.url, options);
    };

    const codeChanged = item !== null && data.code.trim() !== item.code;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />
            <MasterFormPage title={title} backHref={lookup.url} processing={processing} onSubmit={submit} errors={errors}>
                <FioriFormGroup title={k('title')} description={k('intro')}>
                    <FioriField
                        label={c('code')}
                        htmlFor="vl-code"
                        required
                        valueState={valueStateOf(errors.code)}
                        message={errors.code}
                        hint={
                            !canEditCode
                                ? c('codeLockedHint')
                                : codeChanged && vendorsCount > 0
                                  ? c('codeRenameHint', { count: vendorsCount })
                                  : k('codeHint')
                        }
                    >
                        <Input
                            id="vl-code"
                            value={data.code}
                            readonly={!canEditCode}
                            maxlength={50}
                            valueState={ui5ValueState(valueStateOf(errors.code))}
                            onInput={(e) => setData('code', e.target.value.replace(/\s+/g, ''))}
                        />
                    </FioriField>

                    <FioriField label={c('name')} htmlFor="vl-name" required valueState={valueStateOf(errors.name)} message={errors.name}>
                        <Input
                            id="vl-name"
                            value={data.name}
                            maxlength={255}
                            valueState={ui5ValueState(valueStateOf(errors.name))}
                            onInput={(e) => setData('name', e.target.value)}
                        />
                    </FioriField>

                    <FioriField
                        label={c('description')}
                        htmlFor="vl-description"
                        valueState={valueStateOf(errors.description)}
                        message={errors.description}
                    >
                        <TextArea
                            id="vl-description"
                            value={data.description}
                            rows={3}
                            maxlength={1000}
                            valueState={ui5ValueState(valueStateOf(errors.description))}
                            onInput={(e) => setData('description', e.target.value)}
                        />
                    </FioriField>

                    <FioriField
                        label={c('sortOrder')}
                        htmlFor="vl-sort"
                        valueState={valueStateOf(errors.sort_order)}
                        message={errors.sort_order}
                        hint={c('sortOrderHint')}
                    >
                        <StepInput
                            id="vl-sort"
                            value={data.sort_order}
                            min={0}
                            step={10}
                            valueState={ui5ValueState(valueStateOf(errors.sort_order))}
                            onChange={(e) => setData('sort_order', Number(e.target.value) || 0)}
                        />
                    </FioriField>

                    <FioriField label={c('status')} hint={c('activeHint')}>
                        <CheckBox text={c('active')} checked={data.is_active} onChange={(e) => setData('is_active', e.target.checked)} />
                    </FioriField>
                </FioriFormGroup>
            </MasterFormPage>
        </AppLayout>
    );
}
