import { FioriFormErrorSummary } from '@/components/fiori-form';
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/accept.js';
import '@ui5/webcomponents-icons/dist/nav-back.js';
import {
    Button,
    CheckBox,
    ComboBox,
    ComboBoxItem,
    Form,
    FormGroup,
    FormItem,
    Input,
    Label,
    Option,
    RadioButton,
    Select,
    Title,
} from '@ui5/webcomponents-react';
import { type FormEvent, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

import styles from './vendor-form.module.css';

export interface VendorFormOptions {
    currencies: { id: number; code: string; name: string }[];
    /** countries already used by vendors + common ones; the field also takes a new one */
    countries: string[];
    /** ERP VendType */
    vendorTypes: string[];
    /** ERP BusinessTypeId → BusinessTypeName — the vendor_business_types master */
    businessTypes: { code: string; name: string }[];
    /** ERP PaymentId — the vendor_payment_types master */
    paymentCodes: { code: string; name: string }[];
    /** locale ids of the two name fields: the app's default locale (Thai) and English */
    nameLocales: { name: number | null; english: number | null };
}

export type VendorFormData = {
    code: string;
    vendor_type: string;
    translations: Record<string, string>;
    short_name: string;
    business_type_code: string;
    remark: string;
    ship_remark: string;
    invoice_name: string;
    tax_invoice_address_1: string;
    tax_invoice_address_2: string;
    invoice_sub_district: string;
    invoice_district: string;
    invoice_province: string;
    invoice_zipcode: string;
    invoice_country: string;
    tax_id: string;
    branch: string;
    payment_code: string;
    credit_term_days: string;
    credit_limit: string;
    currency_id: number | '';
    line_discount_rate: string;
    doc_discount_rate: string;
    payment_terms: string;
    contact_name: string;
    contact_position: string;
    contact_phone: string;
    contact_fax: string;
    contact_email: string;
    is_active: boolean;
};

export const EMPTY_VENDOR_FORM: VendorFormData = {
    code: '',
    vendor_type: '',
    translations: {},
    short_name: '',
    business_type_code: '',
    remark: '',
    ship_remark: '',
    invoice_name: '',
    tax_invoice_address_1: '',
    tax_invoice_address_2: '',
    invoice_sub_district: '',
    invoice_district: '',
    invoice_province: '',
    invoice_zipcode: '',
    invoice_country: '',
    tax_id: '',
    branch: '',
    payment_code: '',
    credit_term_days: '0',
    credit_limit: '0',
    currency_id: '',
    line_discount_rate: '',
    doc_discount_rate: '',
    payment_terms: '',
    contact_name: '',
    contact_position: '',
    contact_phone: '',
    contact_fax: '',
    contact_email: '',
    is_active: true,
};

type TextKey = {
    [K in keyof VendorFormData]: VendorFormData[K] extends string ? K : never;
}[keyof VendorFormData];

interface VendorFormProps {
    mode: 'create' | 'edit';
    data: VendorFormData;
    setData: <K extends keyof VendorFormData>(key: K, value: VendorFormData[K]) => void;
    errors: Partial<Record<string, string>>;
    processing: boolean;
    onSubmit: (event: FormEvent) => void;
    options: VendorFormOptions;
    /** rendered above the header card (the edit page's General / History tabs) */
    before?: ReactNode;
}

const cx = (...names: Array<string | false | null | undefined>) => names.filter(Boolean).join(' ');

/**
 * Vendor create / edit form — the ERP Vendor Master fields (same columns as VendorRowImporter),
 * as a smart form like sap.ui.layout.sample.SimpleForm_Column_threeGroups346: one UI5 Form
 * (ColumnLayout) with four groups — vendor, tax invoice, payment, contact — side by side in two
 * columns on wide screens, labels beside the fields there and above them on narrow screens.
 * Back / Create (Save) sit in the header bar, as in the sample.
 */
export function VendorForm({ mode, data, setData, errors, processing, onSubmit, options, before }: VendorFormProps) {
    const { t } = useTranslation('catalog');
    const v = (key: string) => t(`vendorForm.${key}`);

    const error = (key: string) => errors[key];
    const stateOf = (key: string) => (error(key) ? 'Negative' : 'None');
    const stateMessage = (key: string) => (error(key) ? <div slot="valueStateMessage">{error(key)}</div> : undefined);

    const labelOf = (id: string, text: string, required = false) => (
        <Label for={id} required={required} showColon wrappingType="Normal">
            {text}
        </Label>
    );

    const text = (key: TextKey, labelKey: string, opts: { required?: boolean; type?: 'Text' | 'Email' | 'Number' | 'Tel' } = {}) => (
        <FormItem key={key} labelContent={labelOf(`v-${key}`, v(labelKey), opts.required)}>
            <Input
                id={`v-${key}`}
                className={styles.control}
                type={opts.type}
                value={data[key] as string}
                showClearIcon
                valueState={stateOf(key)}
                valueStateMessage={stateMessage(key)}
                onInput={(e) => setData(key, e.target.value as VendorFormData[typeof key])}
            />
        </FormItem>
    );

    const nameItem = (localeId: number | null, labelKey: string, required: boolean) => {
        if (localeId === null) return null;
        const id = `v-name-${localeId}`;
        const key = error(`translations.${localeId}`) ? `translations.${localeId}` : required ? 'translations' : '';
        return (
            <FormItem labelContent={labelOf(id, v(labelKey), required)}>
                <Input
                    id={id}
                    className={styles.control}
                    value={data.translations[String(localeId)] ?? ''}
                    showClearIcon
                    valueState={key ? stateOf(key) : 'None'}
                    valueStateMessage={key ? stateMessage(key) : undefined}
                    onInput={(e) => setData('translations', { ...data.translations, [String(localeId)]: e.target.value })}
                />
            </FormItem>
        );
    };

    const select = (
        key: 'business_type_code' | 'payment_code',
        labelKey: string,
        placeholderKey: string,
        items: { value: string; text: string }[],
    ) => (
        <FormItem labelContent={labelOf(`v-${key}`, v(labelKey), true)}>
            <Select
                id={`v-${key}`}
                className={styles.control}
                value={data[key]}
                valueState={stateOf(key)}
                valueStateMessage={stateMessage(key)}
                onChange={(e) => setData(key, e.detail.selectedOption.value ?? '')}
            >
                <Option value="">{v(placeholderKey)}</Option>
                {items.map((item) => (
                    <Option key={item.value} value={item.value}>
                        {item.text}
                    </Option>
                ))}
            </Select>
        </FormItem>
    );

    return (
        <form onSubmit={onSubmit} className={styles.page} noValidate>
            {before}
            <div className={cx(styles.card, styles.header)}>
                <div className={styles.headerText}>
                    <Title level="H2" size="H3" wrappingType="Normal">
                        {v(mode === 'create' ? 'createTitle' : 'editTitle')}
                    </Title>
                    <span className={styles.subtitle}>{v(mode === 'create' ? 'createSubtitle' : 'editSubtitle')}</span>
                </div>
                <div className={styles.headerActions}>
                    <Button icon="nav-back" design="Transparent" onClick={() => router.visit('/catalog/vendors')}>
                        {t('back')}
                    </Button>
                    <Button type="Submit" design="Emphasized" icon="accept" disabled={processing} loading={processing} loadingDelay={0}>
                        {v(mode === 'create' ? 'create' : 'save')}
                    </Button>
                </div>
            </div>

            <div className={styles.card}>
                <Form layout="S1 M1 L2 XL2" labelSpan="S12 M4 L4 XL4" itemSpacing="Normal" className={styles.form}>
                    <FormGroup headerText={v('vendorTitle')}>
                        {text('code', 'code', { required: true })}
                        <FormItem labelContent={labelOf('v-vendor_type', v('vendorType'), true)}>
                            <div
                                id="v-vendor_type"
                                className={cx(styles.radioGroup, error('vendor_type') && styles.radioGroupInvalid)}
                                role="radiogroup"
                                aria-label={v('vendorType')}
                            >
                                {options.vendorTypes.map((type) => (
                                    <RadioButton
                                        key={type}
                                        name="vendor_type"
                                        text={type}
                                        checked={data.vendor_type === type}
                                        valueState={stateOf('vendor_type')}
                                        onChange={() => setData('vendor_type', type)}
                                    />
                                ))}
                                {error('vendor_type') && <span className={styles.message}>{error('vendor_type')}</span>}
                            </div>
                        </FormItem>
                        {nameItem(options.nameLocales.name, 'name', true)}
                        {nameItem(options.nameLocales.english, 'nameEnglish', false)}
                        {text('short_name', 'shortName')}
                        {select(
                            'business_type_code',
                            'businessType',
                            'businessTypePlaceholder',
                            options.businessTypes.map((b) => ({ value: b.code, text: `${b.code} — ${b.name}` })),
                        )}
                        {text('remark', 'remark')}
                        {text('ship_remark', 'shipRemark')}
                        {mode === 'edit' ? (
                            <FormItem labelContent={labelOf('v-is_active', v('status'))}>
                                <CheckBox
                                    id="v-is_active"
                                    text={v('active')}
                                    checked={data.is_active}
                                    onChange={(e) => setData('is_active', e.target.checked)}
                                />
                            </FormItem>
                        ) : null}
                    </FormGroup>

                    <FormGroup headerText={v('invoiceTitle')}>
                        {text('invoice_name', 'invoiceName', { required: true })}
                        {text('tax_invoice_address_1', 'invoiceAddress1')}
                        {text('tax_invoice_address_2', 'invoiceAddress2')}
                        {text('invoice_sub_district', 'invoiceSubDistrict')}
                        {text('invoice_district', 'invoiceDistrict')}
                        {text('invoice_province', 'invoiceProvince')}
                        {text('invoice_zipcode', 'invoiceZipcode')}
                        <FormItem labelContent={labelOf('v-invoice_country', v('invoiceCountry'))}>
                            <ComboBox
                                id="v-invoice_country"
                                className={styles.control}
                                value={data.invoice_country}
                                placeholder={v('countryPlaceholder')}
                                valueState={stateOf('invoice_country')}
                                valueStateMessage={stateMessage('invoice_country')}
                                onInput={(e) => setData('invoice_country', e.target.value)}
                                onChange={(e) => setData('invoice_country', e.target.value)}
                            >
                                {options.countries.map((country) => (
                                    <ComboBoxItem key={country} text={country} />
                                ))}
                            </ComboBox>
                        </FormItem>
                        {text('tax_id', 'taxId')}
                        {text('branch', 'branch')}
                    </FormGroup>

                    <FormGroup headerText={v('paymentTitle')}>
                        {select(
                            'payment_code',
                            'paymentCode',
                            'paymentPlaceholder',
                            options.paymentCodes.map((p) => ({
                                value: p.code,
                                text: p.name && p.name !== p.code ? `${p.code} — ${p.name}` : p.code,
                            })),
                        )}
                        {text('credit_term_days', 'creditTerm', { required: true, type: 'Number' })}
                        {text('credit_limit', 'creditLimit', { required: true, type: 'Number' })}
                        <FormItem labelContent={labelOf('v-currency_id', v('currency'), true)}>
                            <Select
                                id="v-currency_id"
                                className={styles.control}
                                value={data.currency_id === '' ? '' : String(data.currency_id)}
                                valueState={stateOf('currency_id')}
                                valueStateMessage={stateMessage('currency_id')}
                                onChange={(e) => {
                                    const value = e.detail.selectedOption.value ?? '';
                                    setData('currency_id', value === '' ? '' : Number(value));
                                }}
                            >
                                <Option value="">{v('currencyPlaceholder')}</Option>
                                {options.currencies.map((c) => (
                                    <Option key={c.id} value={String(c.id)}>
                                        {c.code} — {c.name}
                                    </Option>
                                ))}
                            </Select>
                        </FormItem>
                        {text('line_discount_rate', 'lineDiscount')}
                        {text('doc_discount_rate', 'docDiscount')}
                        {text('payment_terms', 'paymentRemark')}
                    </FormGroup>

                    <FormGroup headerText={v('contactTitle')}>
                        {text('contact_name', 'contactName')}
                        {text('contact_position', 'contactPosition')}
                        {text('contact_phone', 'contactPhone', { type: 'Tel' })}
                        {text('contact_fax', 'contactFax', { type: 'Tel' })}
                        {text('contact_email', 'contactEmail', { type: 'Email' })}
                    </FormGroup>
                </Form>
            </div>

            <FioriFormErrorSummary errors={errors} message={t('correctHighlightedFields')} />
        </form>
    );
}
