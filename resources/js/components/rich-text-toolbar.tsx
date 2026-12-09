import '@ui5/webcomponents-icons/dist/bold-text.js';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/decrease-line-height.js';
import '@ui5/webcomponents-icons/dist/disconnected.js';
import '@ui5/webcomponents-icons/dist/eraser.js';
import '@ui5/webcomponents-icons/dist/increase-line-height.js';
import '@ui5/webcomponents-icons/dist/italic-text.js';
import '@ui5/webcomponents-icons/dist/list.js';
import '@ui5/webcomponents-icons/dist/numbered-text.js';
import '@ui5/webcomponents-icons/dist/paint-bucket.js';
import '@ui5/webcomponents-icons/dist/picture.js';
import '@ui5/webcomponents-icons/dist/redo.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-down.js';
import '@ui5/webcomponents-icons/dist/source-code.js';
import '@ui5/webcomponents-icons/dist/strikethrough.js';
import '@ui5/webcomponents-icons/dist/table-view.js';
import '@ui5/webcomponents-icons/dist/text-align-center.js';
import '@ui5/webcomponents-icons/dist/text-align-justified.js';
import '@ui5/webcomponents-icons/dist/text-align-left.js';
import '@ui5/webcomponents-icons/dist/text-align-right.js';
import '@ui5/webcomponents-icons/dist/text-color.js';
import '@ui5/webcomponents-icons/dist/underline-text.js';
import '@ui5/webcomponents-icons/dist/undo.js';
import {
    ColorPaletteItem,
    ColorPalettePopover,
    Menu,
    MenuItem,
    ToggleButton,
    Toolbar,
    ToolbarButton,
    ToolbarItem,
    ToolbarSelect,
    ToolbarSelectOption,
    ToolbarSeparator,
} from '@ui5/webcomponents-react';
import { useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';
import type { Editor } from 'tinymce';

import styles from './rich-text-editor.module.css';

/**
 * The editor's toolbar the way sap.ui.richtexteditor.RichTextEditor draws it with
 * `customToolbar: true` (sap.ui.richtexteditor.sample.RichTextEditor): a UI5 `Toolbar`
 * (overflowing into its "…" popover) instead of TinyMCE's own, with the sample's groups —
 * undo, styles, font, font style, text colours, alignment, lists, link, insert, table — each
 * button running the matching TinyMCE command. The dialogs (link / image / table / source)
 * are still TinyMCE's.
 */

const BLOCKS = ['p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'pre'] as const;

// value '' = the content default (Roboto/Sarabun, see rich-text-editor.tsx contentStyle)
const FONT_FAMILIES = [
    { value: '', label: '' },
    { value: 'Arial, Helvetica, sans-serif', label: 'Arial' },
    { value: 'Tahoma, Geneva, sans-serif', label: 'Tahoma' },
    { value: 'Verdana, Geneva, sans-serif', label: 'Verdana' },
    { value: 'Georgia, serif', label: 'Georgia' },
    { value: '"Times New Roman", Times, serif', label: 'Times New Roman' },
    { value: '"Courier New", Courier, monospace', label: 'Courier New' },
] as const;

const FONT_SIZES = ['', '8pt', '10pt', '12pt', '14pt', '18pt', '24pt', '36pt'] as const;

const COLORS = [
    '#000000',
    '#434343',
    '#666666',
    '#999999',
    '#cccccc',
    '#ffffff',
    '#c00000',
    '#ff0000',
    '#ffc000',
    '#ffff00',
    '#92d050',
    '#00b050',
    '#00b0f0',
    '#0070c0',
    '#002060',
    '#7030a0',
    '#e6b8af',
    '#fce5cd',
    '#d9ead3',
    '#cfe2f3',
] as const;

/** what the palette's "Default" entry stands for — choosing it removes the colour */
const DEFAULT_COLOR = { forecolor: '#000001', hilitecolor: '#fffffe' } as const;

type Align = 'left' | 'center' | 'right' | 'justify';
const ALIGN: Record<Align, { icon: string; command: string; format: string }> = {
    left: { icon: 'text-align-left', command: 'JustifyLeft', format: 'alignleft' },
    center: { icon: 'text-align-center', command: 'JustifyCenter', format: 'aligncenter' },
    right: { icon: 'text-align-right', command: 'JustifyRight', format: 'alignright' },
    justify: { icon: 'text-align-justified', command: 'JustifyFull', format: 'alignjustify' },
};

interface ToolbarState {
    bold: boolean;
    italic: boolean;
    underline: boolean;
    strikethrough: boolean;
    bullist: boolean;
    numlist: boolean;
    link: boolean;
    block: string;
    fontFamily: string;
    fontSize: string;
    align: Align;
    canUndo: boolean;
    canRedo: boolean;
}

const EMPTY_STATE: ToolbarState = {
    bold: false,
    italic: false,
    underline: false,
    strikethrough: false,
    bullist: false,
    numlist: false,
    link: false,
    block: 'p',
    fontFamily: '',
    fontSize: '',
    align: 'left',
    canUndo: false,
    canRedo: false,
};

const firstFamily = (value: string) => value.split(',')[0].replace(/["']/g, '').trim().toLowerCase();

function readState(editor: Editor): ToolbarState {
    const family = firstFamily(String(editor.queryCommandValue('FontName') ?? ''));
    const matchedFamily = FONT_FAMILIES.find((f) => f.value && firstFamily(f.value) === family)?.value ?? '';

    // FontSize comes back computed ("16px" or "12pt") — show it when it is one of the list's sizes
    const rawSize = String(editor.queryCommandValue('FontSize') ?? '');
    const px = rawSize.endsWith('px') ? parseFloat(rawSize) : rawSize.endsWith('pt') ? parseFloat(rawSize) / 0.75 : NaN;
    const matchedSize = FONT_SIZES.find((s) => s && Math.abs(parseFloat(s) / 0.75 - px) < 0.5) ?? '';

    const block = String(editor.queryCommandValue('FormatBlock') ?? 'p').toLowerCase();
    const align = (Object.keys(ALIGN) as Align[]).find((a) => a !== 'left' && editor.formatter.match(ALIGN[a].format)) ?? 'left';

    return {
        bold: editor.queryCommandState('Bold'),
        italic: editor.queryCommandState('Italic'),
        underline: editor.queryCommandState('Underline'),
        strikethrough: editor.queryCommandState('Strikethrough'),
        bullist: editor.queryCommandState('InsertUnorderedList'),
        numlist: editor.queryCommandState('InsertOrderedList'),
        link: editor.dom.getParent(editor.selection.getNode(), 'a[href]') !== null,
        block: (BLOCKS as readonly string[]).includes(block) ? block : 'p',
        fontFamily: matchedFamily,
        fontSize: matchedSize,
        align,
        canUndo: editor.undoManager.hasUndo(),
        canRedo: editor.undoManager.hasRedo(),
    };
}

interface RichTextToolbarProps {
    editor: Editor;
    /** show the insert-image button (the product description has an upload endpoint) */
    allowImages: boolean;
}

export function RichTextToolbar({ editor, allowImages }: RichTextToolbarProps) {
    const { t } = useTranslation('common');
    const r = (key: string, options?: Record<string, unknown>) => t(`richText.${key}`, options);
    const [state, setState] = useState<ToolbarState>(EMPTY_STATE);
    const [colorTarget, setColorTarget] = useState<{ format: 'forecolor' | 'hilitecolor'; opener: HTMLElement } | null>(null);
    const [alignOpener, setAlignOpener] = useState<HTMLElement | null>(null);

    useEffect(() => {
        const update = () => setState(readState(editor));
        update();
        editor.on('NodeChange SelectionChange Undo Redo AddUndo ExecCommand SetContent keyup', update);
        return () => {
            editor.off('NodeChange SelectionChange Undo Redo AddUndo ExecCommand SetContent keyup', update);
        };
    }, [editor]);

    const exec = (command: string, value?: unknown) => {
        editor.focus();
        editor.execCommand(command, false, value);
    };

    const toggle = (key: keyof ToolbarState, command: string, icon: string, label: string) => (
        <ToolbarItem>
            <ToggleButton
                design="Transparent"
                icon={icon}
                tooltip={label}
                accessibleName={label}
                pressed={Boolean(state[key])}
                onClick={() => exec(command)}
            />
        </ToolbarItem>
    );

    const applyColor = (color: string | null) => {
        if (!colorTarget) return;
        editor.focus();
        if (color) editor.execCommand(colorTarget.format === 'forecolor' ? 'ForeColor' : 'HiliteColor', false, color);
        else editor.formatter.remove(colorTarget.format, { value: null }, undefined, true);
        editor.nodeChanged();
    };

    return (
        <>
            <Toolbar className={styles.toolbar} design="Transparent" accessibleName={r('toolbar')}>
                {/* undo */}
                <ToolbarButton icon="undo" tooltip={r('undo')} accessibleName={r('undo')} disabled={!state.canUndo} onClick={() => exec('Undo')} />
                <ToolbarButton icon="redo" tooltip={r('redo')} accessibleName={r('redo')} disabled={!state.canRedo} onClick={() => exec('Redo')} />
                <ToolbarSeparator />

                {/* styles */}
                <ToolbarSelect
                    width="9rem"
                    accessibleName={r('style')}
                    value={state.block}
                    onChange={(e) => exec('FormatBlock', e.detail.selectedOption.value)}
                >
                    {BLOCKS.map((block) => (
                        <ToolbarSelectOption key={block} value={block} selected={state.block === block}>
                            {block === 'p' ? r('paragraph') : block === 'pre' ? r('preformatted') : r('heading', { level: block.slice(1) })}
                        </ToolbarSelectOption>
                    ))}
                </ToolbarSelect>

                {/* font */}
                <ToolbarSelect
                    width="9rem"
                    accessibleName={r('fontFamily')}
                    value={state.fontFamily}
                    onChange={(e) => {
                        const value = e.detail.selectedOption.value ?? '';
                        if (value) exec('FontName', value);
                        else {
                            editor.focus();
                            editor.formatter.remove('fontname', { value: null }, undefined, true);
                            editor.nodeChanged();
                        }
                    }}
                >
                    {FONT_FAMILIES.map((font) => (
                        <ToolbarSelectOption key={font.value} value={font.value} selected={state.fontFamily === font.value}>
                            {font.label || r('defaultFont')}
                        </ToolbarSelectOption>
                    ))}
                </ToolbarSelect>
                <ToolbarSelect
                    width="6.5rem"
                    accessibleName={r('fontSize')}
                    value={state.fontSize}
                    onChange={(e) => {
                        const value = e.detail.selectedOption.value ?? '';
                        if (value) exec('FontSize', value);
                        else {
                            editor.focus();
                            editor.formatter.remove('fontsize', { value: null }, undefined, true);
                            editor.nodeChanged();
                        }
                    }}
                >
                    {FONT_SIZES.map((size) => (
                        <ToolbarSelectOption key={size} value={size} selected={state.fontSize === size}>
                            {size || r('defaultSize')}
                        </ToolbarSelectOption>
                    ))}
                </ToolbarSelect>
                <ToolbarSeparator />

                {/* font style */}
                {toggle('bold', 'Bold', 'bold-text', r('bold'))}
                {toggle('italic', 'Italic', 'italic-text', r('italic'))}
                {toggle('underline', 'Underline', 'underline-text', r('underline'))}
                {toggle('strikethrough', 'Strikethrough', 'strikethrough', r('strikethrough'))}
                <ToolbarButton
                    icon="text-color"
                    tooltip={r('textColor')}
                    accessibleName={r('textColor')}
                    preventOverflowClosing
                    onClick={(e) => setColorTarget({ format: 'forecolor', opener: e.currentTarget as HTMLElement })}
                />
                <ToolbarButton
                    icon="paint-bucket"
                    tooltip={r('backgroundColor')}
                    accessibleName={r('backgroundColor')}
                    preventOverflowClosing
                    onClick={(e) => setColorTarget({ format: 'hilitecolor', opener: e.currentTarget as HTMLElement })}
                />
                <ToolbarButton
                    icon="eraser"
                    tooltip={r('clearFormatting')}
                    accessibleName={r('clearFormatting')}
                    onClick={() => exec('RemoveFormat')}
                />
                <ToolbarSeparator />

                {/* text align */}
                <ToolbarButton
                    icon={ALIGN[state.align].icon}
                    endIcon="slim-arrow-down"
                    tooltip={r('textAlign')}
                    accessibleName={r('textAlign')}
                    preventOverflowClosing
                    onClick={(e) => setAlignOpener(e.currentTarget as HTMLElement)}
                />

                {/* lists */}
                {toggle('bullist', 'InsertUnorderedList', 'list', r('bulletList'))}
                {toggle('numlist', 'InsertOrderedList', 'numbered-text', r('numberedList'))}
                <ToolbarButton icon="decrease-line-height" tooltip={r('outdent')} accessibleName={r('outdent')} onClick={() => exec('Outdent')} />
                <ToolbarButton icon="increase-line-height" tooltip={r('indent')} accessibleName={r('indent')} onClick={() => exec('Indent')} />
                <ToolbarSeparator />

                {/* link */}
                <ToolbarButton icon="chain-link" tooltip={r('link')} accessibleName={r('link')} onClick={() => exec('mceLink')} />
                <ToolbarButton
                    icon="disconnected"
                    tooltip={r('unlink')}
                    accessibleName={r('unlink')}
                    disabled={!state.link}
                    onClick={() => exec('unlink')}
                />

                {/* insert */}
                {allowImages && <ToolbarButton icon="picture" tooltip={r('image')} accessibleName={r('image')} onClick={() => exec('mceImage')} />}

                {/* table */}
                <ToolbarButton icon="table-view" tooltip={r('table')} accessibleName={r('table')} onClick={() => exec('mceInsertTableDialog')} />
                <ToolbarSeparator />

                <ToolbarButton icon="source-code" tooltip={r('sourceCode')} accessibleName={r('sourceCode')} onClick={() => exec('mceCodeEditor')} />
            </Toolbar>

            {/* popups go to <body>: inside the editor's overflow:hidden frame they'd be clipped */}
            {createPortal(
                <>
                    <ColorPalettePopover
                        open={colorTarget !== null}
                        opener={colorTarget?.opener}
                        showDefaultColor
                        showMoreColors
                        showRecentColors
                        defaultColor={DEFAULT_COLOR[colorTarget?.format ?? 'forecolor']}
                        onItemClick={(e) => {
                            // the "Default" entry (reports defaultColor): drop the colour instead of painting it
                            applyColor(colorTarget && e.detail.color === DEFAULT_COLOR[colorTarget.format] ? null : e.detail.color);
                            setColorTarget(null);
                        }}
                        onClose={() => setColorTarget(null)}
                    >
                        {COLORS.map((color) => (
                            <ColorPaletteItem key={color} value={color} />
                        ))}
                    </ColorPalettePopover>
                    <Menu open={alignOpener !== null} opener={alignOpener} onClose={() => setAlignOpener(null)}>
                        {(Object.keys(ALIGN) as Align[]).map((align) => (
                            <MenuItem
                                key={align}
                                icon={ALIGN[align].icon}
                                text={r(`align_${align}`)}
                                onClick={() => {
                                    exec(ALIGN[align].command);
                                    setAlignOpener(null);
                                }}
                            />
                        ))}
                    </Menu>
                </>,
                document.body,
            )}
        </>
    );
}
