import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action.js';
import { Link, type LinkPropTypes } from '@ui5/webcomponents-react';
import type { CSSProperties, ReactNode } from 'react';

export interface AppLinkProps {
    /** page to open — an app path is opened by Inertia (no full reload); ctrl / middle click still opens a new tab */
    href?: string;
    /** HTTP method for an app path (e.g. logout / resend verification are POST) */
    method?: 'get' | 'post' | 'put' | 'patch' | 'delete';
    /** opens in a new tab; also shows the "open externally" end icon unless `endIcon` says otherwise */
    newTab?: boolean;
    /** icon before the text (sap.m.Link `icon`), e.g. "globe" */
    icon?: string;
    /** icon after the text (sap.m.Link `endIcon`), e.g. "inspect" */
    endIcon?: string;
    disabled?: boolean;
    design?: 'Default' | 'Subtle' | 'Emphasized';
    wrappingType?: 'None' | 'Normal';
    /** a link that runs an action instead of opening a page */
    onClick?: () => void;
    tooltip?: string;
    accessibleName?: string;
    className?: string;
    style?: CSSProperties;
    tabIndex?: number;
    children: ReactNode;
}

/** a path in this app — relative ("/catalog/…") or an absolute URL on this origin (Ziggy's route() returns those) */
const isAppPath = (href: string) => {
    if (href.startsWith('/') && !href.startsWith('//')) return true;
    if (typeof window === 'undefined') return false;
    try {
        return new URL(href, window.location.href).origin === window.location.origin;
    } catch {
        return false;
    }
};

/**
 * The app's link (sap.m.sample.Link): a UI5 Link — text, optional start / end icon, disabled state.
 * App paths open through Inertia; external pages and `newTab` open in a new tab.
 */
export default function AppLink({
    href,
    method = 'get',
    newTab = false,
    icon,
    endIcon,
    disabled,
    design,
    wrappingType,
    onClick,
    tooltip,
    accessibleName,
    className,
    style,
    tabIndex,
    children,
}: AppLinkProps) {
    const external = Boolean(href) && !isAppPath(href!);
    const opensNewTab = newTab || external;

    const handleClick: NonNullable<LinkPropTypes['onClick']> = (event) => {
        if (onClick) {
            event.preventDefault();
            onClick();
            return;
        }
        if (!href || opensNewTab) return;
        const d = event.detail;
        // keep the browser's own behaviour for "open in new tab" clicks on a plain GET link
        if (method === 'get' && (d.ctrlKey || d.metaKey || d.shiftKey || d.altKey)) return;
        event.preventDefault();
        router.visit(href, { method });
    };

    return (
        <Link
            href={href && method === 'get' ? href : undefined}
            target={opensNewTab ? '_blank' : undefined}
            icon={icon}
            endIcon={endIcon ?? (opensNewTab ? 'action' : undefined)}
            disabled={disabled}
            design={design}
            wrappingType={wrappingType}
            tooltip={tooltip}
            accessibleName={accessibleName}
            className={className}
            style={style}
            tabIndex={tabIndex}
            onClick={handleClick}
        >
            {children}
        </Link>
    );
}
