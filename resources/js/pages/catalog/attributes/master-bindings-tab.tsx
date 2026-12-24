import { FioriField, FioriFormGroup, FioriMessageStrip } from '@/components/fiori-form';
import { FioriMessageBox } from '@/components/fiori-message-box';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useClientTable } from '@/components/list-report/use-client-table';
import { TwoLineListItem } from '@/components/two-line-list-item';
import { masterSourceUrl } from '@/lib/master-source';
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action.js';
import '@ui5/webcomponents-icons/dist/broken-link.js';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/synchronize.js';
import {
    Bar,
    Button,
    ComboBox,
    ComboBoxItemCustom,
    Dialog,
    FlexBox,
    Icon,
    Input,
    Link,
    List,
    ListItemStandard,
    Option,
    Select,
    Tag,
    Text,
    Title,
} from '@ui5/webcomponents-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

interface BindingRow {
    id: number;
    code: string;
    name: string;
    type: string;
    master_source: string | null;
    options_count: number;
    /** attribute families using this attribute (bound rows only) */
    families?: { id: number; code: string; name: string }[];
}

interface MasterBindingsResponse {
    sources: { value: string; labelKey: string }[];
    bindings: BindingRow[];
    bindable: BindingRow[];
}

/** the add / edit dialog: attribute (fixed when editing) + the master it mirrors */
type EditorState = { mode: 'add'; attributeId: number | null; source: string } | { mode: 'edit'; attribute: BindingRow; source: string };

/**
 * "ผูกกับมาสเตอร์" tab on the attributes list — every dropdown attribute whose options mirror a
 * catalog Master (attributes.master_source, see MasterAttributeOptionSync), with bind / change /
 * re-sync / unbind. A new or changed binding rebuilds the attribute's options from the Master, so
 * the product edit page's dropdown offers the Master's rows from its next load on.
 */
export function MasterBindingsTab({ canEdit }: { canEdit: boolean }) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const m = (key: string, options?: Record<string, unknown>) => t(`masterBindings.${key}`, options);

    const [data, setData] = useState<MasterBindingsResponse | null>(null);
    const [loading, setLoading] = useState(true);
    const [search, setSearch] = useState('');
    const [editor, setEditor] = useState<EditorState | null>(null);
    const [unbindTarget, setUnbindTarget] = useState<BindingRow | null>(null);
    // "ตระกูลที่ใช้" — the families list of one binding
    const [familiesOf, setFamiliesOf] = useState<BindingRow | null>(null);
    const [busy, setBusy] = useState(false);

    const load = useCallback(() => {
        setLoading(true);
        fetch('/catalog/attributes/master-bindings', { headers: { Accept: 'application/json' } })
            .then((res) => (res.ok ? res.json() : null))
            .then((json: MasterBindingsResponse | null) => json && setData(json))
            .finally(() => setLoading(false));
    }, []);

    useEffect(load, [load]);

    const sourceLabel = useCallback(
        (key: string | null) => {
            const source = data?.sources.find((s) => s.value === key);
            return source ? t(source.labelKey) : (key ?? '');
        },
        [data, t],
    );

    const query = search.trim().toLowerCase();
    const rows = useMemo(
        () =>
            (data?.bindings ?? [])
                .filter(
                    (row) =>
                        !query ||
                        row.name.toLowerCase().includes(query) ||
                        row.code.toLowerCase().includes(query) ||
                        sourceLabel(row.master_source).toLowerCase().includes(query),
                )
                .sort((a, b) => sourceLabel(a.master_source).localeCompare(sourceLabel(b.master_source)) || a.code.localeCompare(b.code)),
        [data, query, sourceLabel],
    );

    // PUT / POST, then reload the table — the server flashes the success toast
    const send = (method: 'put' | 'post', url: string, payload: Record<string, string | null>, done: () => void) => {
        setBusy(true);
        router[method](url, payload, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                done();
                load();
            },
            onFinish: () => setBusy(false),
        });
    };

    const saveEditor = () => {
        if (!editor) return;
        const attributeId = editor.mode === 'edit' ? editor.attribute.id : editor.attributeId;
        if (!attributeId || !editor.source) return;
        send('put', `/catalog/attributes/${attributeId}/master-binding`, { master_source: editor.source }, () => setEditor(null));
    };

    // the column header sort and filters, over the rows the search keeps
    const table = useClientTable(rows, {
        master: { type: 'option', value: (row) => row.master_source },
        attribute: { type: 'text', value: (row) => [row.name, row.code] },
        type: {
            type: 'option',
            options: [
                { value: 'select', label: m('typeSelect') },
                { value: 'multiselect', label: m('typeMultiselect') },
            ],
        },
        options: { type: 'text', value: (row) => row.options_count },
        families: { type: 'text', value: (row) => (row.families ?? []).flatMap((f) => [f.code, f.name]) },
    });
    const masterOptions = [...new Set(rows.map((row) => row.master_source).filter((source): source is string => !!source))].map((source) => ({
        value: source,
        label: sourceLabel(source),
    }));

    const columns: SmartTableColumn<BindingRow>[] = [
        {
            key: 'master',
            header: m('master'),
            sort: table.sortFor('master'),
            filter: table.filterFor('master', masterOptions),
            priority: 'always',
            render: (row) => (
                <Tag design="Information" hideStateIcon>
                    {sourceLabel(row.master_source)}
                </Tag>
            ),
        },
        {
            key: 'attribute',
            header: m('attribute'),
            sort: table.sortFor('attribute'),
            filter: table.filterFor('attribute'),
            priority: 'always',
            render: (row) => <TwoLineListItem title={row.name} description={row.code} />,
        },
        {
            key: 'type',
            header: m('type'),
            sort: table.sortFor('type'),
            filter: table.filterFor('type'),
            priority: 'medium',
            render: (row) => <Text>{row.type === 'multiselect' ? m('typeMultiselect') : m('typeSelect')}</Text>,
        },
        {
            key: 'options',
            header: m('optionsCount'),
            sort: table.sortFor('options'),
            priority: 'medium',
            align: 'right',
            render: (row) => <Text>{row.options_count.toLocaleString()}</Text>,
        },
        {
            key: 'families',
            header: m('families'),
            filter: table.filterFor('families'),
            priority: 'medium',
            align: 'right',
            render: (row) => {
                const count = row.families?.length ?? 0;
                return count === 0 ? (
                    <Text style={{ color: 'var(--sapContent_LabelColor)' }}>{m('familiesNone')}</Text>
                ) : (
                    <Link
                        onClick={(e) => {
                            e.stopPropagation(); // the row click opens the attribute
                            setFamiliesOf(row);
                        }}
                    >
                        {m('familiesN', { count })}
                    </Link>
                );
            },
        },
        ...(canEdit
            ? [
                  {
                      key: 'actions',
                      header: tGrid('actionsHeader'),
                      priority: 'always' as const,
                      align: 'right' as const,
                      render: (row: BindingRow) => (
                          <FlexBox justifyContent="End" style={{ gap: '0.25rem' }}>
                              {masterSourceUrl(row.master_source) && (
                                  <Button
                                      design="Transparent"
                                      icon="action"
                                      tooltip={m('openMaster')}
                                      accessibleName={m('openMaster')}
                                      onClick={(e) => {
                                          e.stopPropagation();
                                          router.visit(masterSourceUrl(row.master_source)!);
                                      }}
                                  />
                              )}
                              <Button
                                  design="Transparent"
                                  icon="synchronize"
                                  tooltip={m('sync')}
                                  accessibleName={m('sync')}
                                  disabled={busy}
                                  onClick={(e) => {
                                      e.stopPropagation();
                                      send('post', `/catalog/attributes/${row.id}/master-binding/sync`, {}, () => undefined);
                                  }}
                              />
                              <Button
                                  design="Transparent"
                                  icon="edit"
                                  tooltip={m('change')}
                                  accessibleName={m('change')}
                                  onClick={(e) => {
                                      e.stopPropagation();
                                      setEditor({ mode: 'edit', attribute: row, source: row.master_source ?? '' });
                                  }}
                              />
                              <Button
                                  design="Transparent"
                                  icon="broken-link"
                                  tooltip={m('unbind')}
                                  accessibleName={m('unbind')}
                                  onClick={(e) => {
                                      e.stopPropagation();
                                      setUnbindTarget(row);
                                  }}
                              />
                          </FlexBox>
                      ),
                  },
              ]
            : []),
    ];

    const editorAttribute = editor?.mode === 'edit' ? editor.attribute : (data?.bindable.find((a) => a.id === editor?.attributeId) ?? null);
    const editorChanged = editor?.mode === 'edit' ? editor.source !== editor.attribute.master_source : true;

    return (
        <>
            <FlexBox direction="Column" style={{ gap: '0.75rem' }}>
                <FioriMessageStrip severity="information">{m('intro')}</FioriMessageStrip>
                <SmartTable
                    tableId="attribute-master-bindings"
                    title={m('title')}
                    count={rows.length}
                    columns={columns}
                    rows={table.rows}
                    getRowKey={(row) => row.id}
                    loading={loading}
                    onRowClick={(row) => router.visit(`/catalog/attributes/${row.id}/edit`)}
                    emptyMessage={query ? m('noMatch') : m('empty')}
                    toolbarEnd={
                        <FlexBox alignItems="Center" style={{ gap: '0.5rem' }}>
                            <Input
                                value={search}
                                onInput={(e) => setSearch(e.target.value)}
                                placeholder={m('search')}
                                icon={<Icon name="search" />}
                                showClearIcon
                                style={{ width: '14rem' }}
                            />
                            {canEdit && (
                                <Button
                                    icon="chain-link"
                                    disabled={!data || data.bindable.length === 0}
                                    onClick={() => setEditor({ mode: 'add', attributeId: null, source: '' })}
                                >
                                    {m('add')}
                                </Button>
                            )}
                        </FlexBox>
                    }
                />
            </FlexBox>

            {/* bind / change */}
            <Dialog
                open={editor !== null}
                onClose={() => setEditor(null)}
                // resize from the bottom-end corner, move by the header (desktop)
                resizable
                draggable
                style={{ width: 'min(32rem, calc(100vw - 2rem))', minWidth: '20rem' }}
                header={<Bar startContent={<Title level="H5">{editor?.mode === 'edit' ? m('changeTitle') : m('addTitle')}</Title>} />}
                footer={
                    <Bar
                        design="Footer"
                        endContent={
                            <>
                                <Button
                                    design="Emphasized"
                                    disabled={busy || !editor?.source || !editorAttribute || !editorChanged}
                                    loading={busy}
                                    onClick={saveEditor}
                                >
                                    {m('save')}
                                </Button>
                                <Button design="Transparent" onClick={() => setEditor(null)}>
                                    {tGrid('cancel')}
                                </Button>
                            </>
                        }
                    />
                }
            >
                {editor && (
                    <FioriFormGroup>
                        <FioriField label={m('attribute')} required>
                            {editor.mode === 'edit' ? (
                                <TwoLineListItem title={editor.attribute.name} description={editor.attribute.code} />
                            ) : (
                                <ComboBox
                                    style={{ width: '100%' }}
                                    filter="Contains"
                                    placeholder={m('attributePlaceholder')}
                                    selectedValue={editor.attributeId ? String(editor.attributeId) : undefined}
                                    onSelectionChange={(e) => {
                                        const id = Number(e.detail.item?.value);
                                        setEditor({ ...editor, attributeId: Number.isNaN(id) ? null : id });
                                    }}
                                >
                                    {(data?.bindable ?? []).map((a) => (
                                        <ComboBoxItemCustom key={a.id} value={String(a.id)} text={`${a.name} (${a.code})`}>
                                            <TwoLineListItem
                                                title={a.name}
                                                description={`${a.code} · ${m('optionsN', { count: a.options_count })}`}
                                            />
                                        </ComboBoxItemCustom>
                                    ))}
                                </ComboBox>
                            )}
                        </FioriField>
                        <FioriField label={m('master')} required>
                            <Select style={{ width: '100%' }} onChange={(e) => setEditor({ ...editor, source: e.detail.selectedOption.value ?? '' })}>
                                <Option value="" selected={editor.source === ''}>
                                    {m('masterPlaceholder')}
                                </Option>
                                {(data?.sources ?? []).map((s) => (
                                    <Option key={s.value} value={s.value} selected={editor.source === s.value}>
                                        {t(s.labelKey)}
                                    </Option>
                                ))}
                            </Select>
                        </FioriField>
                        {editor.source && editorAttribute && editorChanged && (
                            <FioriMessageStrip severity="warning">
                                {m('rebuildWarning', { attribute: editorAttribute.name, master: sourceLabel(editor.source) })}
                                {(editorAttribute.families?.length ?? 0) > 0 &&
                                    ` ${m('usedByFamilies', { count: editorAttribute.families?.length ?? 0 })}`}
                            </FioriMessageStrip>
                        )}
                    </FioriFormGroup>
                )}
            </Dialog>

            {/* the attribute families that use one bound attribute */}
            <Dialog
                open={familiesOf !== null}
                onClose={() => setFamiliesOf(null)}
                resizable
                draggable
                style={{ width: 'min(30rem, calc(100vw - 2rem))', minWidth: '18rem' }}
                header={
                    <Bar
                        startContent={
                            <Title level="H5" wrappingType="Normal">
                                {familiesOf ? m('familiesTitle', { attribute: familiesOf.name }) : ''}
                            </Title>
                        }
                    />
                }
                footer={
                    <Bar
                        design="Footer"
                        endContent={
                            <Button design="Transparent" onClick={() => setFamiliesOf(null)}>
                                {m('close')}
                            </Button>
                        }
                    />
                }
            >
                {familiesOf && (
                    <FlexBox direction="Column" style={{ gap: '0.5rem' }}>
                        <Text style={{ color: 'var(--sapContent_LabelColor)' }}>
                            {m('familiesHelp', { master: sourceLabel(familiesOf.master_source), count: familiesOf.families?.length ?? 0 })}
                        </Text>
                        <List
                            separators="Inner"
                            onItemClick={(e) => {
                                const id = Number(e.detail.item.dataset.id);
                                if (id) router.visit(`/catalog/attributeFamilies/${id}/edit`);
                            }}
                        >
                            {(familiesOf.families ?? []).map((family) => (
                                <ListItemStandard key={family.id} data-id={family.id} type="Navigation" description={family.code}>
                                    {family.name}
                                </ListItemStandard>
                            ))}
                        </List>
                    </FlexBox>
                )}
            </Dialog>

            {/* unbind */}
            <FioriMessageBox
                open={unbindTarget !== null}
                onCancel={() => setUnbindTarget(null)}
                onConfirm={() => {
                    if (!unbindTarget) return;
                    send('put', `/catalog/attributes/${unbindTarget.id}/master-binding`, { master_source: null }, () => setUnbindTarget(null));
                }}
                title={m('unbindTitle')}
                severity="warning"
                destructive
                confirmLabel={m('unbind')}
                cancelLabel={tGrid('cancel')}
                confirmLoading={busy}
            >
                {unbindTarget && (
                    <FlexBox direction="Column" style={{ gap: '0.5rem' }}>
                        <Text>
                            {m('unbindConfirm', {
                                attribute: unbindTarget.name,
                                master: sourceLabel(unbindTarget.master_source),
                                count: unbindTarget.options_count,
                            })}
                        </Text>
                        {(unbindTarget.families?.length ?? 0) > 0 && (
                            <Text>{m('usedByFamilies', { count: unbindTarget.families?.length ?? 0 })}</Text>
                        )}
                    </FlexBox>
                )}
            </FioriMessageBox>
        </>
    );
}
