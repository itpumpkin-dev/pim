import '@ui5/webcomponents-icons/dist/sys-help-2.js';
import { Button, MessageBox as Ui5MessageBox } from '@ui5/webcomponents-react';
import { useCallback, useEffect, useRef, useState, useSyncExternalStore, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

/**
 * SAP Fiori "Message Box" — sap.m.MessageBox (sample: sap.m.sample.MessageBox): a modal, blocking
 * dialog for one message the user must acknowledge — confirm / alert / error / information /
 * warning / success, unlike <FioriMessageStrip> (fiori-form.tsx), which is inline and non-blocking.
 *
 * Rendered with UI5's own `MessageBox` (type title + icon in the header, value-state header line,
 * action buttons in the footer — the emphasized action first), so it looks the same as sap.m's.
 * The actions are passed as buttons so the confirm action can carry a busy / disabled state.
 *
 * Three ways in:
 *  - `messageBox.confirm(message, options)` etc. — the sap.m.MessageBox API: call from anywhere
 *    (needs `<MessageBoxHost />`, mounted once in app.tsx); resolves with the action chosen
 *  - `useFioriConfirm()` — `if (!(await confirm({...}))) return;`, a drop-in for `window.confirm()`
 *  - `<FioriMessageBox open …>` — controlled, for a confirm that runs a request itself (`confirmLoading`)
 * ref: sap.com/design-system/fiori-design-web → UI elements → Message Box
 */
export type FioriMessageBoxSeverity = 'confirm' | 'alert' | 'information' | 'success' | 'warning' | 'error';

/** sap.m.MessageBox.Action — the built-in actions, labelled in the user's language; any other string is a custom action shown as-is */
export const MessageBoxAction = {
    OK: 'OK',
    CANCEL: 'Cancel',
    CLOSE: 'Close',
    YES: 'Yes',
    NO: 'No',
    ABORT: 'Abort',
    RETRY: 'Retry',
    IGNORE: 'Ignore',
    DELETE: 'Delete',
} as const;
export type MessageBoxActionName = (typeof MessageBoxAction)[keyof typeof MessageBoxAction] | (string & {});

const UI5_TYPE = {
    confirm: 'Confirm',
    alert: 'Confirm',
    information: 'Information',
    success: 'Success',
    warning: 'Warning',
    error: 'Error',
} as const;

const ACTION_LABEL_KEY: Record<string, string> = {
    OK: 'messageBox.ok',
    Cancel: 'messageBox.cancel',
    Close: 'messageBox.close',
    Yes: 'messageBox.yes',
    No: 'messageBox.no',
    Abort: 'messageBox.abort',
    Retry: 'messageBox.retry',
    Ignore: 'messageBox.ignore',
    Delete: 'messageBox.delete',
};

/** sap.m.MessageBox's default actions per type */
const defaultActions = (severity: FioriMessageBoxSeverity): MessageBoxActionName[] =>
    severity === 'confirm' ? ['OK', 'Cancel'] : severity === 'error' ? ['Close'] : ['OK'];

interface DialogAction {
    key: string;
    label: string;
    design: 'Emphasized' | 'Negative' | 'Transparent';
    loading?: boolean;
    disabled?: boolean;
}

/** the dialog itself — fully controlled: closes only when the parent drops `open` */
function MessageBoxDialog({
    open,
    severity,
    title,
    children,
    actions,
    busy = false,
    onAction,
    onEscape,
}: {
    open: boolean;
    severity: FioriMessageBoxSeverity;
    title?: string;
    children: ReactNode;
    actions: DialogAction[];
    /** while busy, ESC does nothing */
    busy?: boolean;
    onAction: (key: string) => void;
    onEscape: () => void;
}) {
    const { t } = useTranslation('common');
    return (
        <Ui5MessageBox
            open={open}
            type={UI5_TYPE[severity]}
            // an alert has no type title / icon of its own in UI5: neutral header, "Alert"
            titleText={title || (severity === 'alert' ? t('messageBox.alert') : undefined)}
            icon={severity === 'alert' ? <></> : undefined}
            style={{ minWidth: 'min(25rem, calc(100vw - 2rem))', maxWidth: 'min(32rem, calc(100vw - 2rem))' }}
            onBeforeClose={(event) => {
                // ESC never closes it by itself: it is reported through onClose below and the parent
                // decides by flipping `open`. Only ESC — `open` turning false fires this too, and
                // preventing that would keep the box open.
                if (event.detail.escPressed) event.preventDefault();
            }}
            onClose={(action, escPressed) => {
                if (escPressed) {
                    if (!busy) onEscape();
                } else if (action) onAction(action);
            }}
            actions={actions.map((a) => (
                <Button key={a.key} data-action={a.key} design={a.design} loading={a.loading} loadingDelay={0} disabled={a.disabled}>
                    {a.label}
                </Button>
            ))}
        >
            {/* div so call sites can nest their own blocks below the main message; `\n` renders as a line break */}
            <div style={{ whiteSpace: 'pre-line', lineHeight: 1.5 }}>{children}</div>
        </Ui5MessageBox>
    );
}

export interface FioriMessageBoxProps {
    open: boolean;
    /** header text; defaults to the type's own title (Confirmation, Error, Warning…) like sap.m.MessageBox */
    title?: string;
    /** the message body — plain text or a few short lines (`\n` renders as a line break) */
    children: ReactNode;
    severity?: FioriMessageBoxSeverity;
    confirmLabel?: string;
    cancelLabel?: string;
    /** hide the Cancel button entirely — for a plain acknowledgement (information/success/error) instead of a yes/no confirm */
    hideCancel?: boolean;
    /** true = the confirm action is destructive (Fiori "Negative" button) instead of the default "Emphasized" one */
    destructive?: boolean;
    /** disables both buttons and shows a busy state on Confirm — for a confirm that kicks off a request itself */
    confirmLoading?: boolean;
    /** disables the Confirm button independent of `confirmLoading` — e.g. a required field in the message body hasn't been filled in yet */
    confirmDisabled?: boolean;
    onConfirm: () => void;
    onCancel: () => void;
}

export function FioriMessageBox({
    open,
    title,
    children,
    severity = 'confirm',
    confirmLabel,
    cancelLabel,
    hideCancel = false,
    destructive = false,
    confirmLoading = false,
    confirmDisabled = false,
    onConfirm,
    onCancel,
}: FioriMessageBoxProps) {
    const { t } = useTranslation('common');
    const actions: DialogAction[] = [
        {
            key: 'confirm',
            label: confirmLabel ?? t('messageBox.ok'),
            design: destructive ? 'Negative' : 'Emphasized',
            loading: confirmLoading,
            disabled: confirmLoading || confirmDisabled,
        },
        ...(hideCancel
            ? []
            : [{ key: 'cancel', label: cancelLabel ?? t('messageBox.cancel'), design: 'Transparent' as const, disabled: confirmLoading }]),
    ];
    return (
        <MessageBoxDialog
            open={open}
            severity={severity}
            title={title}
            actions={actions}
            busy={confirmLoading}
            onAction={(key) => (key === 'confirm' ? onConfirm() : onCancel())}
            onEscape={onCancel}
        >
            {children}
        </MessageBoxDialog>
    );
}

interface FioriConfirmOptions {
    title?: string;
    message: ReactNode;
    severity?: FioriMessageBoxSeverity;
    confirmLabel?: string;
    cancelLabel?: string;
    destructive?: boolean;
}

/**
 * Imperative, promise-based confirm — the `useFioriConfirm()` counterpart to
 * `window.confirm()`: `if (!(await confirm({...}))) return;` instead of
 * `if (!window.confirm('...')) return;`. Render `{confirmElement}` once
 * anywhere in the component's JSX tree (it renders nothing until `confirm()`
 * is called) and call `confirm(options)` from an event handler — the
 * returned promise resolves `true`/`false` when the user picks Confirm/
 * Cancel (or dismisses the dialog with ESC, which counts as Cancel).
 */
export function useFioriConfirm() {
    const [options, setOptions] = useState<FioriConfirmOptions | null>(null);
    const resolverRef = useRef<((result: boolean) => void) | null>(null);

    const confirm = useCallback((opts: FioriConfirmOptions) => {
        return new Promise<boolean>((resolve) => {
            resolverRef.current = resolve;
            setOptions(opts);
        });
    }, []);

    const settle = (result: boolean) => {
        resolverRef.current?.(result);
        resolverRef.current = null;
        setOptions(null);
    };

    const confirmElement = options ? (
        <FioriMessageBox
            open
            title={options.title}
            severity={options.severity ?? 'warning'}
            confirmLabel={options.confirmLabel}
            cancelLabel={options.cancelLabel}
            destructive={options.destructive}
            onConfirm={() => settle(true)}
            onCancel={() => settle(false)}
        >
            {options.message}
        </FioriMessageBox>
    ) : null;

    return { confirm, confirmElement };
}

/* ---------------------------------------------------------------------------------------------
 * messageBox.confirm / alert / error / information / warning / success — sap.m.MessageBox
 * ------------------------------------------------------------------------------------------- */

export interface MessageBoxOptions {
    /** header text; defaults to the type's title */
    title?: string;
    /** buttons in order; defaults to sap.m's per type (confirm: OK + Cancel, error: Close, others: OK) */
    actions?: MessageBoxActionName[];
    /** the highlighted button; defaults to OK (null = none) */
    emphasizedAction?: MessageBoxActionName | null;
    /** paint the emphasized button as destructive (red) — e.g. a delete confirmation */
    destructive?: boolean;
    /** called with the chosen action — null when dismissed with ESC */
    onClose?: (action: MessageBoxActionName | null) => void;
}

interface QueuedBox extends MessageBoxOptions {
    id: number;
    severity: FioriMessageBoxSeverity;
    message: ReactNode;
    resolve: (action: MessageBoxActionName | null) => void;
}

// one box at a time, the rest wait their turn (sap.m stacks them; a queue reads the same and can't bury one)
let queue: QueuedBox[] = [];
let nextId = 1;
let hostCount = 0;
const listeners = new Set<() => void>();
const emit = () => listeners.forEach((listener) => listener());

function show(severity: FioriMessageBoxSeverity, message: ReactNode, options: MessageBoxOptions = {}): Promise<MessageBoxActionName | null> {
    return new Promise((resolve) => {
        if (hostCount === 0) {
            // no <MessageBoxHost /> mounted (shouldn't happen): fall back to the browser's own dialog
            const text = typeof message === 'string' ? message : '';
            if (severity === 'confirm') resolve(window.confirm(text) ? 'OK' : 'Cancel');
            else {
                window.alert(text);
                resolve('OK');
            }
            return;
        }
        queue = [...queue, { ...options, id: nextId++, severity, message, resolve }];
        emit();
    });
}

/**
 * `messageBox.confirm('Approve purchase order 12345?')` — like `sap.m.MessageBox.confirm(...)`.
 * Each resolves with the action chosen (`'OK'`, `'Cancel'`, a custom action…) or null for ESC.
 */
export const messageBox = {
    show: (message: ReactNode, options: MessageBoxOptions & { severity?: FioriMessageBoxSeverity } = {}) =>
        show(options.severity ?? 'alert', message, options),
    confirm: (message: ReactNode, options?: MessageBoxOptions) => show('confirm', message, options),
    alert: (message: ReactNode, options?: MessageBoxOptions) => show('alert', message, options),
    error: (message: ReactNode, options?: MessageBoxOptions) => show('error', message, options),
    information: (message: ReactNode, options?: MessageBoxOptions) => show('information', message, options),
    warning: (message: ReactNode, options?: MessageBoxOptions) => show('warning', message, options),
    success: (message: ReactNode, options?: MessageBoxOptions) => show('success', message, options),
};

const subscribe = (listener: () => void) => {
    listeners.add(listener);
    return () => listeners.delete(listener);
};
const currentBox = () => queue[0] ?? null;

/** renders the `messageBox.*` boxes — mount once, inside the UI5 theme provider */
export function MessageBoxHost() {
    const { t } = useTranslation('common');
    const box = useSyncExternalStore(subscribe, currentBox, currentBox);

    useEffect(() => {
        hostCount += 1;
        return () => {
            hostCount -= 1;
        };
    }, []);

    if (!box) return null;

    const close = (action: MessageBoxActionName | null) => {
        queue = queue.filter((b) => b.id !== box.id);
        emit();
        box.onClose?.(action);
        box.resolve(action);
    };
    const emphasized = box.emphasizedAction === undefined ? 'OK' : box.emphasizedAction;
    const actions: DialogAction[] = (box.actions?.length ? box.actions : defaultActions(box.severity)).map((action) => ({
        key: action,
        label: ACTION_LABEL_KEY[action] ? t(ACTION_LABEL_KEY[action]) : action,
        design: action === emphasized ? (box.destructive ? 'Negative' : 'Emphasized') : 'Transparent',
    }));

    return (
        <MessageBoxDialog key={box.id} open severity={box.severity} title={box.title} actions={actions} onAction={close} onEscape={() => close(null)}>
            {box.message}
        </MessageBoxDialog>
    );
}
