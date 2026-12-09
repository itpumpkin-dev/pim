import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';

import { useUnsavedChangesGuard } from '@/hooks/use-unsaved-changes-guard';

import { VendorForm, type VendorFormData, type VendorFormOptions } from './vendor-form';

type VendorFields = { [K in keyof VendorFormData]: K extends 'translations' ? never : VendorFormData[K] | number | null };

interface Props extends VendorFormOptions {
    vendor: { id: number; name: string } & Omit<VendorFields, 'translations'>;
    translations: Record<string, string>;
}

const str = (value: unknown) => (value === null || value === undefined ? '' : String(value));

/** แก้ไขข้อมูลเวนเดอร์ — same form as create (VendorForm) */
export default function VendorEdit({ vendor, translations, ...options }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('vendors'), href: '/catalog/vendors' },
        { title: t('vendorForm.editTitle'), href: '#' },
    ];

    const { data, setData, put, processing, errors, isDirty } = useForm<VendorFormData>({
        code: str(vendor.code),
        vendor_type: str(vendor.vendor_type),
        translations: translations || {},
        short_name: str(vendor.short_name),
        business_type_code: str(vendor.business_type_code),
        remark: str(vendor.remark),
        ship_remark: str(vendor.ship_remark),
        invoice_name: str(vendor.invoice_name),
        tax_invoice_address_1: str(vendor.tax_invoice_address_1),
        tax_invoice_address_2: str(vendor.tax_invoice_address_2),
        invoice_sub_district: str(vendor.invoice_sub_district),
        invoice_district: str(vendor.invoice_district),
        invoice_province: str(vendor.invoice_province),
        invoice_zipcode: str(vendor.invoice_zipcode),
        invoice_country: str(vendor.invoice_country),
        tax_id: str(vendor.tax_id),
        branch: str(vendor.branch),
        payment_code: str(vendor.payment_code),
        credit_term_days: str(vendor.credit_term_days ?? 0),
        credit_limit: vendor.credit_limit === null || vendor.credit_limit === undefined ? '0' : String(Number(vendor.credit_limit)),
        currency_id: typeof vendor.currency_id === 'number' ? vendor.currency_id : '',
        line_discount_rate: str(vendor.line_discount_rate),
        doc_discount_rate: str(vendor.doc_discount_rate),
        payment_terms: str(vendor.payment_terms),
        contact_name: str(vendor.contact_name),
        contact_position: str(vendor.contact_position),
        contact_phone: str(vendor.contact_phone),
        contact_fax: str(vendor.contact_fax),
        contact_email: str(vendor.contact_email),
        is_active: Boolean(vendor.is_active),
    });
    const skipNavigationGuardRef = useUnsavedChangesGuard(isDirty);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        skipNavigationGuardRef.current = true;
        put(`/catalog/vendors/${vendor.id}`, {
            onSuccess: () => router.visit('/catalog/vendors', { replace: true }),
            onFinish: () => {
                skipNavigationGuardRef.current = false;
            },
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${t('vendorForm.editTitle')}: ${vendor.name}`} />
            <VendorForm
                mode="edit"
                data={data}
                setData={(key, value) => setData(key, value)}
                errors={errors}
                processing={processing}
                onSubmit={submit}
                options={options}
            />
        </AppLayout>
    );
}
