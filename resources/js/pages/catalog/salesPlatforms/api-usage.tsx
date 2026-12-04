import { SalesChannelSectionTabs } from '@/components/catalog/sales-channel-section-tabs';
import { FioriResponsiveTable, type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import AppLayout from '@/layouts/app-layout';
import { FioriStatus } from '@/lib/fiori-style';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/react';
import { Card, FlexBox, Label, Tab, TabContainer, Text, Title } from '@ui5/webcomponents-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

import { MasterListPage } from '../master-crud';

interface Operation {
    method: string;
    endpoint: string;
    purpose: string;
    source: string;
    write: boolean;
}

interface OperationGroup {
    label: string;
    operations: Operation[];
}

interface PlatformApi {
    label: string;
    baseUrl: string;
    auth: string;
    tokenSource: string;
    groups: OperationGroup[];
    configured: boolean | null;
}

interface Props {
    platforms: Record<string, PlatformApi>;
}

export default function MarketplaceApiUsage({ platforms }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('marketplaceSettings'), href: '/catalog/marketplace-settings' },
        { title: tNav('channels'), href: '/catalog/channels' },
    ];

    const platformKeys = Object.keys(platforms);
    const [activeKey, setActiveKey] = useState(platformKeys[0] ?? '');
    const active = platforms[activeKey];

    // label above value, as in a Fiori object page header
    const field = (label: string, value: ReactNode, grow = false) => (
        <FlexBox direction="Column" gap="0.25rem" style={grow ? { flex: 1, minWidth: 0 } : undefined}>
            <Label showColon={false}>{label}</Label>
            {value}
        </FlexBox>
    );

    const columns: FioriResponsiveColumn<Operation>[] = [
        {
            key: 'method',
            header: t('apiOperationMethod'),
            priority: 'always',
            width: 90,
            render: (op) => <Text style={{ fontFamily: 'monospace', fontWeight: 'bold' }}>{op.method}</Text>,
        },
        {
            key: 'endpoint',
            header: t('apiOperationEndpoint'),
            priority: 'always',
            minWidth: 220,
            render: (op) => <Text style={{ fontFamily: 'monospace' }}>{op.endpoint}</Text>,
        },
        {
            key: 'purpose',
            header: t('apiOperationPurpose'),
            priority: 'high',
            minWidth: 240,
            render: (op) => <Text>{op.purpose}</Text>,
        },
        {
            key: 'write',
            header: '',
            priority: 'medium',
            render: (op) => (
                <FioriStatus label={op.write ? t('apiWriteOperation') : t('apiReadOperation')} tone={op.write ? 'warning' : 'information'} />
            ),
        },
        {
            key: 'source',
            header: t('apiOperationSource'),
            priority: 'low',
            render: (op) => (
                <Label showColon={false} wrappingType="Normal" style={{ fontFamily: 'monospace' }}>
                    {op.source}
                </Label>
            ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('apiUsageTitle')} />
            <MasterListPage before={<SalesChannelSectionTabs active="apiUsage" />} title={t('apiUsageTitle')} intro={t('apiUsageSubtitle')}>
                <Card>
                    <TabContainer
                        collapsed
                        onTabSelect={(e) => {
                            const key = e.detail.tab.dataset.key;
                            if (key) setActiveKey(key);
                        }}
                    >
                        {platformKeys.map((key) => (
                            <Tab key={key} data-key={key} text={platforms[key].label} selected={key === activeKey} />
                        ))}
                    </TabContainer>

                    {active && (
                        <FlexBox direction="Column" gap="1.5rem" style={{ padding: '1rem' }}>
                            <FlexBox wrap="Wrap" gap="0.75rem 2rem">
                                {field(
                                    t('apiConfigured'),
                                    active.configured === null ? (
                                        <FioriStatus label={t('apiConfiguredUnknown')} tone="neutral" />
                                    ) : active.configured ? (
                                        <FioriStatus label={t('apiConfigured')} tone="success" />
                                    ) : (
                                        <FioriStatus label={t('apiNotConfigured')} tone="error" />
                                    ),
                                )}
                                {field(t('apiAuthMethod'), <Text>{active.auth}</Text>)}
                                {field(t('apiTokenSource'), <Text>{active.tokenSource}</Text>, true)}
                            </FlexBox>

                            {active.groups.map((group) => (
                                <FlexBox key={group.label} direction="Column" gap="0.5rem">
                                    <Title level="H4" size="H6">
                                        {group.label}
                                    </Title>
                                    <FioriResponsiveTable
                                        columns={columns}
                                        rows={group.operations}
                                        getRowKey={(op) => `${op.method}:${op.endpoint}`}
                                    />
                                </FlexBox>
                            ))}
                        </FlexBox>
                    )}
                </Card>
            </MasterListPage>
        </AppLayout>
    );
}
