import AppLink, { type AppLinkProps } from './app-link';

/** Text link — the Fiori (sap.m.Link) look, Inertia navigation. Kept as a name for the auth pages. */
export default function TextLink(props: AppLinkProps) {
    return <AppLink {...props} />;
}
