import '@ui5/webcomponents-icons/dist/bell.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-down.js';
import {
    Button,
    ButtonBadge,
    Icon,
    Menu,
    MenuItem,
    Toolbar,
    ToolbarButton,
    ToolbarItem,
    ToolbarSeparator,
    ToolbarSpacer,
} from '@ui5/webcomponents-react';
import { useRef, useState, type ReactElement, type ReactNode } from 'react';

import AppLogoIcon from './app-logo-icon';

export interface ToolHeaderTitleMenuItem {
    text: string;
    icon: string;
    description?: string;
    onSelect: () => void;
}

export interface ToolHeaderProps {
    slot?: string;
    /** the leading button (e.g. menu2 → toggle the side navigation); never overflows */
    startButton?: { icon: string; tooltip: string; onClick: () => void };
    onLogoClick: () => void;
    logoTooltip: string;
    title: string;
    /** shown beside the title on wide screens only (sap.tnt ToolHeader "second title") */
    secondTitle?: string;
    /** the title opens this menu (a dropdown arrow is shown beside it) */
    titleMenu?: ToolHeaderTitleMenuItem[];
    /** the search field, right-aligned like the sample (25rem); never overflows */
    search?: ReactNode;
    /** utility actions — ToolbarButton(s) with `showOverflowText`, overflow first when the bar is narrow */
    actions?: ReactNode;
    /** notifications bell, with a count badge; never overflows */
    notifications?: { count?: string; tooltip: string; onClick: (opener: HTMLElement) => void };
    /** profile avatar after the utility separator; never overflows */
    profile?: ReactElement;
    /** no drop shadow under the bar — just a hairline (the system's own header) */
    flat?: boolean;
}

/** the element a popover should hang off — the clicked item, or the bar itself if the item sits in the overflow menu */
export function toolHeaderOpener(target: EventTarget | null): HTMLElement | null {
    const el = target as HTMLElement | null;
    if (!el) return null;
    if (el.getClientRects().length > 0 && !el.matches(':state(overflowed)')) return el;
    return el.closest('ui5-toolbar');
}

/**
 * Tool Header — sap.tnt.ToolHeader (sample sap.tnt.sample.ToolHeader) on the UI5
 * `Toolbar` it is built from: [menu] [logo] Title  second title ——— [search]
 * [actions…] [bell] | [avatar]. Actions overflow into the "…" menu on a narrow
 * bar (OverflowToolbarButton behaviour = ToolbarButton `showOverflowText`);
 * the menu button, logo, title, search, bell and avatar never do.
 * Shell colours: `.pim-tool-header` in resources/css/app.css.
 */
export function ToolHeader({
    slot,
    startButton,
    onLogoClick,
    logoTooltip,
    title,
    secondTitle,
    titleMenu,
    search,
    actions,
    notifications,
    profile,
    flat = false,
}: ToolHeaderProps) {
    const titleRef = useRef<HTMLButtonElement>(null);
    const [titleMenuOpen, setTitleMenuOpen] = useState(false);

    return (
        <>
            <Toolbar slot={slot} className={flat ? 'pim-tool-header pim-tool-header--flat' : 'pim-tool-header'} accessibleName={title}>
                {startButton && (
                    <ToolbarButton
                        icon={startButton.icon}
                        design="Transparent"
                        tooltip={startButton.tooltip}
                        accessibleName={startButton.tooltip}
                        overflowPriority="NeverOverflow"
                        onClick={startButton.onClick}
                    />
                )}
                <ToolbarItem overflowPriority="NeverOverflow">
                    <button type="button" className="pim-tool-header__logo" title={logoTooltip} aria-label={logoTooltip} onClick={onLogoClick}>
                        <AppLogoIcon style={{ height: '1.75rem', width: 'auto' }} />
                    </button>
                </ToolbarItem>
                <ToolbarItem overflowPriority="NeverOverflow">
                    {titleMenu ? (
                        <button
                            ref={titleRef}
                            type="button"
                            className="pim-tool-header__title pim-tool-header__title--menu"
                            aria-haspopup="menu"
                            aria-expanded={titleMenuOpen}
                            onClick={() => setTitleMenuOpen((open) => !open)}
                        >
                            <span>{title}</span>
                            <Icon name="slim-arrow-down" className="pim-tool-header__title-arrow" />
                        </button>
                    ) : (
                        <span className="pim-tool-header__title">{title}</span>
                    )}
                </ToolbarItem>
                {secondTitle && (
                    <ToolbarItem overflowPriority="NeverOverflow">
                        <span className="pim-tool-header__second-title">{secondTitle}</span>
                    </ToolbarItem>
                )}
                <ToolbarSpacer />
                {search && (
                    <ToolbarItem overflowPriority="NeverOverflow">
                        <div className="pim-tool-header__search">{search}</div>
                    </ToolbarItem>
                )}
                {actions}
                {notifications && (
                    <ToolbarItem overflowPriority="NeverOverflow">
                        <Button
                            icon="bell"
                            design="Transparent"
                            tooltip={notifications.tooltip}
                            accessibleName={notifications.tooltip}
                            badge={notifications.count ? <ButtonBadge design="OverlayText" text={notifications.count} /> : undefined}
                            onClick={(e) => notifications.onClick(e.currentTarget as HTMLElement)}
                        />
                    </ToolbarItem>
                )}
                {profile && <ToolbarSeparator />}
                {profile && <ToolbarItem overflowPriority="NeverOverflow">{profile}</ToolbarItem>}
            </Toolbar>

            {titleMenu && (
                <Menu
                    open={titleMenuOpen}
                    opener={titleRef.current}
                    onClose={() => setTitleMenuOpen(false)}
                    onItemClick={(e) => {
                        const index = Number((e.detail.item as HTMLElement).dataset.index);
                        titleMenu[index]?.onSelect();
                    }}
                >
                    {titleMenu.map((item, index) => (
                        <MenuItem key={item.text} data-index={index} icon={item.icon} text={item.text} additionalText={item.description} />
                    ))}
                </Menu>
            )}
        </>
    );
}
