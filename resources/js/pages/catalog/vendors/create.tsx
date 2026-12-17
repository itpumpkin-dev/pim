import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';

import { useUnsavedChangesGuard } from '@/hooks/use-unsaved-changes-guard';

import { EMPTY_VENDOR_FORM, VendorForm, type VendorFormData, type VendorFormOptions } from './vendor-form';

/** สร้างข้อมูลเวนเดอร์ — the ERP Vendor Master fields, see VendorForm */
export default function VendorCreate(options: VendorFormOptions) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('vendors'), href: '/catalog/vendors' },
        { title: t('vendorForm.createTitle'), href: '/catalog/vendors/create' },
    ];

    const { data, setData, post, processing, errors, isDirty } = useForm<VendorFormData>(EMPTY_VENDOR_FORM);
    const skipNavigationGuardRef = useUnsavedChangesGuard(isDirty);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        skipNavigationGuardRef.current = true;
        post('/catalog/vendors', {
            onSuccess: () => router.visit('/catalog/vendors', { replace: true }),
            onFinish: () => {
                skipNavigationGuardRef.current = false;
            },
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('vendorForm.createTitle')} />
            <VendorForm
                mode="create"
                data={data}
                setData={(key, value) => setData(key, value as never)}
                errors={errors}
                processing={processing}
                onSubmit={submit}
                options={options}
            />
        </AppLayout>
    );
}
