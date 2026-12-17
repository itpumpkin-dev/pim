import { HistoryPanel } from '@/components/history-panel';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { Tab, TabContainer } from '@ui5/webcomponents-react';
import { type FormEvent, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { useUnsavedChangesGuard } from '@/hooks/use-unsaved-changes-guard';

import { VendorForm, type VendorFormData, type VendorFormOptions } from './vendor-form';
import styles from './vendor-form.module.css';

/** history diff key (VendorController::history) → its label key under catalog:vendorForm */
const HISTORY_LABEL_KEYS: Record<string, string> = {
    code: 'code',
    vendor_type: 'vendorType',
    'name.th': 'name',
    'name.en': 'nameEnglish',
    short_name: 'shortName',
    business_type_code: 'businessType',
    remark: 'remark',
    ship_remark: 'shipRemark',
    is_active: 'status',
    invoice_name: 'invoiceName',
    tax_invoice_address_1: 'invoiceAddress1',
    tax_invoice_address_2: 'invoiceAddress2',
    invoice_sub_district: 'invoiceSubDistrict',
    invoice_district: 'invoiceDistrict',
    invoice_province: 'invoiceProvince',
    invoice_zipcode: 'invoiceZipcode',
    invoice_country: 'invoiceCountry',
    tax_id: 'taxId',
    branch: 'branch',
    payment_code: 'paymentCode',
    credit_term_days: 'creditTerm',
    credit_limit: 'creditLimit',
    currency_id: 'currency',
    line_discount_rate: 'lineDiscount',
    doc_discount_rate: 'docDiscount',
    payment_terms: 'paymentRemark',
    contact_name: 'contactName',
    contact_position: 'contactPosition',
    contact_phone: 'contactPhone',
    contact_fax: 'contactFax',
    contact_email: 'contactEmail',
};

type VendorFields = { [K in keyof VendorFormData]: K extends 'translations' ? never : VendorFormData[K] | number | null };

interface Props extends VendorFormOptions {
    vendor: { id: number; name: string } & Omit<VendorFields, 'translations'>;
    translations: Record<string, string>;
    canViewHistory?: boolean;
}

const str = (value: unknown) => (value === null || value === undefined ? '' : String(value));

/** แก้ไขข้อมูลเวนเดอร์ — same form as create (VendorForm) */
export default function VendorEdit({ vendor, translations, canViewHistory = false, ...options }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const [tabIndex, setTabIndex] = useState(0);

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

    // General / History, as on the other masters' edit pages (e.g. channels/edit.tsx)
    const tabs = canViewHistory ? (
        <TabContainer collapsed onTabSelect={(e) => setTabIndex(e.detail.tabIndex)}>
            <Tab text="General" selected={tabIndex === 0} />
            <Tab text="History" selected={tabIndex === 1} />
        </TabContainer>
    ) : null;

    const historyLabel = (key: string) => {
        const labelKey = HISTORY_LABEL_KEYS[key];
        if (labelKey) return t(`vendorForm.${labelKey}`);
        // a name in another language: name.ja → ชื่อเวนเดอร์ (JA)
        if (key.startsWith('name.')) return `${t('vendorForm.name')} (${key.slice(5).toUpperCase()})`;
        return key;
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${t('vendorForm.editTitle')}: ${vendor.name}`} />
            {tabIndex === 1 && canViewHistory && (
                <div className={styles.page}>
                    {tabs}
                    <HistoryPanel historyUrl={`/catalog/vendors/${vendor.id}/history`} keyLabel={historyLabel} />
                </div>
            )}
            {tabIndex === 0 && (
                <VendorForm
                    before={tabs}
                    mode="edit"
                    data={data}
                    setData={(key, value) => setData(key, value as never)}
                    errors={errors}
                    processing={processing}
                    onSubmit={submit}
                    options={options}
                />
            )}
        </AppLayout>
    );
}
