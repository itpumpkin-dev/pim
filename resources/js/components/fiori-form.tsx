import { Form, FormGroup, FormItem, Label, MessageStrip, Title, type MessageStripDomRef } from '@ui5/webcomponents-react';
import {
    Children,
    Fragment,
    cloneElement,
    createContext,
    forwardRef,
    isValidElement,
    useContext,
    type CSSProperties,
    type ReactElement,
    type ReactNode,
} from 'react';

import styles from './fiori-form.module.css';

/**
 * SAP Fiori "Form" + "Form Field Validation" primitives, built on UI5 Web
 * Components (`Label`, `Title`, `MessageStrip`).
 * ref: sap.com/design-system/fiori-design-web → UI elements → Form / Form Field Validation
 *
 *  - <FioriFormGroup>   = Form container (titled section, header rule, compact row rhythm)
 *  - <FioriField>       = label / control / value-state message row
 *                         (label left on ≥900px, stacked above on narrow; required "*" AFTER the label per SAPUI5)
 *  - valueStateOf       = map an Inertia error string → FioriValueState
 *  - ui5ValueState      = FioriValueState → UI5 `valueState` literal for Input/Select/ComboBox/…
 *  - <FioriMessageStrip>    = UI5 Message Strip — inline, dismissible banner for
 *                         information/success/warning/error, reused anywhere a
 *                         page needs to talk to the user in-context
 *  - <FioriFormErrorSummary> = the error-severity Message Strip shown on submit when
 *                         fields need fixing
 */

export type FioriValueState = 'none' | 'error' | 'warning' | 'success' | 'information';

export type Ui5ValueState = 'None' | 'Negative' | 'Critical' | 'Positive' | 'Information';

const UI5_VALUE_STATE: Record<FioriValueState, Ui5ValueState> = {
    none: 'None',
    error: 'Negative',
    warning: 'Critical',
    success: 'Positive',
    information: 'Information',
};

export function valueStateOf(error?: string | null): FioriValueState {
    return error ? 'error' : 'none';
}

/** FioriValueState → the `valueState` literal UI5 inputs expect. */
export function ui5ValueState(state: FioriValueState): Ui5ValueState {
    return UI5_VALUE_STATE[state];
}

const MESSAGE_CLASS: Record<FioriValueState, string | undefined> = {
    none: undefined,
    error: styles.messageError,
    warning: styles.messageWarning,
    success: styles.messageSuccess,
    information: styles.messageInformation,
};

const cx = (...names: Array<string | false | null | undefined>) => names.filter(Boolean).join(' ');

/*
 * Smart form mode (sap.ui.layout.sample.SimpleForm_Column_threeGroups346): inside <FioriSmartForm>
 * the same <FioriFormGroup> / <FioriField> markup renders as one UI5 `Form` (ColumnLayout) —
 * each group a `FormGroup` (a column on wide screens), each field a `FormItem` (label beside the
 * control, above it on narrow screens). Outside it they keep their classic look, so pages opt in
 * just by being wrapped (MasterFormPage does it for every master form).
 *
 *  'form'  — directly inside the UI5 Form: a group renders a FormGroup
 *  'group' — directly inside a FormGroup: a field renders a FormItem
 *  'off'   — classic layout (also inside a full-width FormItem that wraps arbitrary content)
 */
type SmartFormMode = 'off' | 'form' | 'group';
const SmartFormContext = createContext<SmartFormMode>('off');

export function useSmartFormMode(): SmartFormMode {
    return useContext(SmartFormContext);
}

/** what a component renders in smart mode: a whole FormGroup, or one FormItem */
type SmartRole = 'group' | 'item';
type WithSmartRole = { smartFormRole?: SmartRole };

/** mark a component that renders a FormGroup ('group') / a FormItem ('item') in smart mode */
export function setSmartFormRole(component: object, role: SmartRole) {
    (component as WithSmartRole).smartFormRole = role;
}

const roleOf = (node: ReactNode): SmartRole | undefined =>
    isValidElement(node) && typeof node.type !== 'string' ? (node.type as WithSmartRole).smartFormRole : undefined;

/** children as a flat list — arrays (from .map) and fragments opened up, empty slots dropped */
function flatChildren(children: ReactNode, prefix = ''): ReactNode[] {
    const out: ReactNode[] = [];
    Children.toArray(children).forEach((child) => {
        if (isValidElement<{ children?: ReactNode }>(child) && child.type === Fragment) {
            out.push(...flatChildren(child.props.children, `${prefix}${String(child.key)}`));
        } else {
            out.push(isValidElement(child) && prefix ? cloneElement(child, { key: `${prefix}${String(child.key)}` }) : child);
        }
    });
    return out;
}

/** a group asking for the whole form width (`wide`, e.g. one holding a table) */
const isWideGroup = (node: ReactNode) => isValidElement<{ wide?: boolean }>(node) && Boolean(node.props.wide);

/**
 * How many smart-form columns a form body lays its groups out in — MasterFormPage widens the
 * page when it is 2+. A `wide` group stacks every group of its form instead (1 column).
 */
export function smartFormColumns(children: ReactNode): number {
    return Math.max(1, ...smartRuns(children).map((run) => (run.groups ? runColumns(run.nodes) : 1)));
}

type SmartRun = { groups: boolean; nodes: ReactNode[] };

/**
 * Consecutive smart groups form one UI5 Form; a `wide` group (a table, a long list) gets a Form
 * of its own so the groups around it still sit side by side as columns.
 */
function smartRuns(children: ReactNode): SmartRun[] {
    const runs: SmartRun[] = [];
    let lastWide = false;
    flatChildren(children).forEach((child) => {
        const isGroup = roleOf(child) === 'group';
        const wide = isGroup && isWideGroup(child);
        const last = runs[runs.length - 1];
        if (last && last.groups === isGroup && !wide && !lastWide) last.nodes.push(child);
        else runs.push({ groups: isGroup, nodes: [child] });
        lastWide = wide;
    });
    return runs;
}

const runColumns = (nodes: ReactNode[]) => (nodes.some(isWideGroup) ? 1 : Math.min(nodes.length, 3));

const LAYOUT_BY_GROUPS = ['S1 M1 L1 XL1', 'S1 M1 L1 XL1', 'S1 M1 L2 XL2', 'S1 M2 L3 XL3'] as const;

/**
 * Renders runs of smart groups (FioriFormGroup, LocaleLabelFields, …) as one UI5 `Form` each;
 * anything else between them (message strips, tables, custom sections) stays as it is.
 */
export function FioriSmartForm({ children, className }: { children: ReactNode; className?: string }) {
    const runs = smartRuns(children);

    return (
        <>
            {runs.map((run, index) =>
                run.groups ? (
                    <div key={index} className={cx(styles.smartCard, className)}>
                        <SmartFormContext.Provider value="form">
                            <Form
                                className={styles.smartForm}
                                layout={LAYOUT_BY_GROUPS[runColumns(run.nodes)]}
                                labelSpan="S12 M4 L4 XL4"
                                itemSpacing="Normal"
                            >
                                {run.nodes}
                            </Form>
                        </SmartFormContext.Provider>
                    </div>
                ) : (
                    <Fragment key={index}>{run.nodes}</Fragment>
                ),
            )}
        </>
    );
}

// a label-less item uses the whole row — no empty label column in front of it
const CONTENT_ITEM_STYLE = { '--ui5-form-item-layout': '0fr 1fr 0fr', '--ui5-form-item-label-padding': '0' } as CSSProperties;

/** a FormItem with no label holding arbitrary content — the content lays itself out the classic way */
export function SmartFormContentItem({ children }: { children: ReactNode }) {
    return (
        <FormItem style={CONTENT_ITEM_STYLE}>
            <div className={styles.smartControl}>
                <SmartFormContext.Provider value="off">{children}</SmartFormContext.Provider>
            </div>
        </FormItem>
    );
}

/** a FormGroup's items: fields as FormItems, anything else in a label-less FormItem */
export function SmartGroupItems({ children }: { children: ReactNode }) {
    return (
        <SmartFormContext.Provider value="group">
            {flatChildren(children).map((child, index) =>
                roleOf(child) === 'item' ? (
                    child
                ) : (
                    <SmartFormContentItem key={isValidElement(child) ? (child.key ?? index) : index}>{child}</SmartFormContentItem>
                ),
            )}
        </SmartFormContext.Provider>
    );
}

interface FioriFormGroupProps {
    /** smart form only: this group needs the whole width (a table, a long list) — the form stacks its groups instead of columns */
    wide?: boolean;
    title?: ReactNode;
    description?: ReactNode;
    actions?: ReactNode;
    children: ReactNode;
    style?: CSSProperties;
    className?: string;
}

export function FioriFormGroup({ title, description, actions, children, style, className }: FioriFormGroupProps) {
    const mode = useSmartFormMode();
    if (mode === 'form') {
        return (
            <FormGroup headerText={typeof title === 'string' ? title : undefined}>
                {(description || actions || (title && typeof title !== 'string')) && (
                    <SmartFormContentItem>
                        <div className={styles.smartGroupIntro}>
                            {title && typeof title !== 'string' && <div>{title}</div>}
                            {description && <span className={styles.groupDescription}>{description}</span>}
                            {actions && <div className={styles.groupActions}>{actions}</div>}
                        </div>
                    </SmartFormContentItem>
                )}
                <SmartGroupItems>{children}</SmartGroupItems>
            </FormGroup>
        );
    }

    return (
        <section className={cx(styles.group, className)} style={style}>
            {(title || description || actions) && (
                <div className={styles.groupHeader}>
                    <div className={styles.groupHeaderText}>
                        {title && (
                            <Title level="H5" size="H5" wrappingType="Normal">
                                {title}
                            </Title>
                        )}
                        {description && <span className={styles.groupDescription}>{description}</span>}
                    </div>
                    {actions && <div className={styles.groupActions}>{actions}</div>}
                </div>
            )}
            <div className={styles.groupBody}>{children}</div>
        </section>
    );
}

interface FioriFieldProps {
    label: ReactNode;
    /** id of the control this label points at (set the same id on the input) */
    htmlFor?: string;
    required?: boolean;
    valueState?: FioriValueState;
    /** value-state message shown below the control in the state colour */
    message?: ReactNode;
    /** neutral hint shown below the control when there is no message */
    hint?: ReactNode;
    /** width of the label column on wide screens (px) */
    labelWidth?: number;
    /** max width of the control column (px) — ignored when `fullWidth` is set */
    fieldMaxWidth?: number;
    /** let the control fill the whole field column (for tree pickers, long textareas, galleries) */
    fullWidth?: boolean;
    children: ReactNode;
    style?: CSSProperties;
    className?: string;
}

export function FioriField({
    label,
    htmlFor,
    required = false,
    valueState = 'none',
    message,
    hint,
    labelWidth = 200,
    fieldMaxWidth = 400,
    fullWidth = false,
    children,
    style,
    className,
}: FioriFieldProps) {
    const mode = useSmartFormMode();
    if (mode === 'group') {
        return (
            <FormItem
                className={className}
                style={style}
                labelContent={
                    <Label for={htmlFor} required={required} showColon={false} wrappingType="Normal">
                        {label}
                    </Label>
                }
            >
                <div className={styles.smartControl}>
                    {children}
                    {(message || hint) && (
                        <span className={cx(styles.message, message ? MESSAGE_CLASS[valueState] : undefined)}>{message ?? hint}</span>
                    )}
                </div>
            </FormItem>
        );
    }

    const vars = {
        '--fiori-label-width': `${labelWidth}px`,
        '--fiori-field-max-width': `${fieldMaxWidth}px`,
    } as CSSProperties;

    return (
        <div className={cx(styles.field, className)} style={{ ...vars, ...style }}>
            <Label for={htmlFor} required={required} showColon={false} wrappingType="Normal" className={styles.label}>
                {label}
            </Label>

            <div className={cx(styles.control, fullWidth && styles.controlFull)}>
                {children}
                {(message || hint) && <span className={cx(styles.message, message ? MESSAGE_CLASS[valueState] : undefined)}>{message ?? hint}</span>}
            </div>
        </div>
    );
}

setSmartFormRole(FioriFormGroup, 'group');
setSmartFormRole(FioriField, 'item');

export type FioriMessageStripSeverity = 'information' | 'success' | 'warning' | 'error';

const MESSAGE_STRIP_DESIGN: Record<FioriMessageStripSeverity, 'Information' | 'Positive' | 'Critical' | 'Negative'> = {
    information: 'Information',
    success: 'Positive',
    warning: 'Critical',
    error: 'Negative',
};

interface FioriMessageStripProps {
    severity?: FioriMessageStripSeverity;
    /** shown as a trailing "×" button; omit for a non-dismissible strip */
    onClose?: () => void;
    /** override the default per-severity icon (pass a UI5 `<Icon name="..." />`), or `false` to hide it */
    icon?: ReactElement | false;
    children: ReactNode;
    style?: CSSProperties;
    className?: string;
}

/**
 * SAP Fiori "Message Strip" (UI5 `MessageStrip`) — a compact, inline banner
 * for talking to the user in-context (validation feedback, a background
 * job's result, a status check inside a dialog) rather than a full-page
 * toast. `severity` keeps the old MUI-Alert-like spelling ("information"
 * matches FioriValueState) and maps onto the UI5 `design`.
 * ref: sap.com/design-system/fiori-design-web → UI elements → Message Strip
 */
// forwardRef kept so the strip can still be the direct child of something that
// needs the DOM node (it used to sit inside a MUI <Snackbar> transition).
export const FioriMessageStrip = forwardRef<MessageStripDomRef, FioriMessageStripProps>(function FioriMessageStrip(
    { severity = 'information', onClose, icon, children, style, className },
    ref,
) {
    return (
        <MessageStrip
            ref={ref}
            design={MESSAGE_STRIP_DESIGN[severity]}
            hideCloseButton={!onClose}
            hideIcon={icon === false}
            icon={icon || undefined}
            onClose={onClose ? () => onClose() : undefined}
            className={className}
            style={style}
        >
            {children}
        </MessageStrip>
    );
});

interface FioriFormErrorSummaryProps {
    /** the Inertia `errors` object; the strip only renders when it has keys */
    errors: Record<string, string | undefined>;
    message: ReactNode;
    style?: CSSProperties;
    className?: string;
}

/** The error-severity Message Strip shown at the top/bottom of a form after a failed submit. */
export function FioriFormErrorSummary({ errors, message, style, className }: FioriFormErrorSummaryProps) {
    const count = Object.keys(errors).filter((k) => errors[k]).length;
    if (count === 0) return null;

    return (
        <FioriMessageStrip severity="error" style={style} className={className}>
            {message}
        </FioriMessageStrip>
    );
}
