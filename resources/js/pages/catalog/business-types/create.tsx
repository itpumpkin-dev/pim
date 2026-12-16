import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { CheckBox, Input, TextArea } from '@ui5/webcomponents-react';
import { FormEvent } from 'react';
import { useTranslation } from 'react-i18next';

import LocaleLabelFields from '@/components/catalog/locale-label-fields';
import { FioriField, FioriFormGroup, ui5ValueState, valueStateOf } from '@/components/fiori-form';
import { useUnsavedChangesGuard } from '@/hooks/use-unsaved-changes-guard';
import { normalizeCodeInput } from '@/lib/code-field';

import { MasterFormPage } from '../master-crud';

export default function BusinessTypeCreate() {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('businessTypes'), href: '/catalog/business-types' },
        { title: t('createBusinessType'), href: '/catalog/business-types/create' },
    ];

    const { data, setData, post, processing, errors, isDirty } = useForm({
        code: '',
        translations: {} as Record<string, string>,
        description: '',
        is_active: true as boolean,
    });
    const skipNavigationGuardRef = useUnsavedChangesGuard(isDirty);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        skipNavigationGuardRef.current = true;
        post('/catalog/business-types', {
            onSuccess: () => router.visit('/catalog/business-types', { replace: true }),
            onFinish: () => {
                skipNavigationGuardRef.current = false;
            },
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('createBusinessType')} />
            <MasterFormPage
                title={t('createBusinessType')}
                backHref="/catalog/business-types"
                processing={processing}
                onSubmit={submit}
                errors={errors}
                maxWidth={620}
            >
                <LocaleLabelFields
                    title={t('businessTypeName')}
                    description={t('nameHelperText')}
                    values={data.translations}
                    onChange={(localeId, value) => setData('translations', { ...data.translations, [localeId]: value })}
                />

                <FioriFormGroup title={t('generalTitle')}>
                    <FioriField
                        label={t('businessTypeCode')}
                        htmlFor="bt-code"
                        required
                        valueState={valueStateOf(errors.code)}
                        message={errors.code}
                        hint={t('codeCreateOnlyHint')}
                    >
                        <Input
                            id="bt-code"
                            value={data.code}
                            maxlength={50}
                            valueState={ui5ValueState(valueStateOf(errors.code))}
                            onInput={(e) => setData('code', normalizeCodeInput(e.target.value))}
                        />
                    </FioriField>

                    <FioriField
                        label={t('description')}
                        htmlFor="bt-description"
                        valueState={valueStateOf(errors.description)}
                        message={errors.description}
                        fullWidth
                    >
                        <TextArea
                            id="bt-description"
                            rows={4}
                            value={data.description}
                            valueState={ui5ValueState(valueStateOf(errors.description))}
                            onInput={(e) => setData('description', e.target.value)}
                        />
                    </FioriField>

                    <FioriField label="">
                        <CheckBox text={t('active')} checked={data.is_active} onChange={(e) => setData('is_active', e.target.checked)} />
                    </FioriField>
                </FioriFormGroup>
            </MasterFormPage>
        </AppLayout>
    );
}
