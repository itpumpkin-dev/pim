import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-fiori/dist/illustrations/tnt/SessionExpired.js';
import '@ui5/webcomponents-fiori/dist/illustrations/tnt/SessionExpiring.js';
import { Bar, Button, Dialog, IllustratedMessage } from '@ui5/webcomponents-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

/** last request that reached the server — shared by every open tab of the app */
const STORAGE_KEY = 'pim.session.lastActivity';
/** the dialog opens this long before the session ends (at most half the lifetime) */
const WARN_SECONDS = 120;
/** the client sees a response a little after the server touched the session — end a bit early */
const MARGIN_MS = 10_000;

const KEEP_ALIVE_URL = '/session/keep-alive';
const ACTIVITY_EVENT = 'app:session-activity';

type Phase = 'active' | 'expiring' | 'expired';

function readLastActivity(): number {
    try {
        const value = Number(window.localStorage.getItem(STORAGE_KEY));
        if (Number.isFinite(value) && value > 0) return value;
    } catch {
        // storage blocked — fall through
    }
    return Date.now();
}

function markActivity() {
    try {
        window.localStorage.setItem(STORAGE_KEY, String(Date.now()));
    } catch {
        // storage blocked: this tab still re-checks on the event below
    }
    window.dispatchEvent(new Event(ACTIVITY_EVENT));
}

/**
 * Every same-origin fetch() that the server answered with the user still signed in refreshed
 * the session's idle timer (StartSession runs on each request) — count it as activity.
 * 401 / 419 / a redirect to the login page mean the session is already gone.
 */
let fetchPatched = false;
function trackFetchActivity() {
    if (fetchPatched) return;
    fetchPatched = true;
    const originalFetch = window.fetch.bind(window);
    window.fetch = async (input, init) => {
        const response = await originalFetch(input, init);
        try {
            const url = new URL(response.url || (input instanceof Request ? input.url : String(input)), window.location.href);
            const signedOut = response.status === 401 || response.status === 419 || (response.redirected && url.pathname === '/login');
            if (url.origin === window.location.origin && response.status < 500 && !signedOut) markActivity();
        } catch {
            // an unparsable URL is not ours
        }
        return response;
    };
}

/**
 * Session timeout (sap.m.sample.IllustratedMessageSessionTimeout): a Dialog with the
 * tnt-SessionExpiring illustration and a countdown before the idle session ends —
 * "ทำงานต่อ" pings the server to extend it — then tnt-SessionExpired with "ลงชื่อเข้าใช้".
 * Signing in reloads the page: the auth middleware sends it to the login page and back here.
 *
 * Idle time is counted from the last server request of any tab (Inertia visits and fetch()),
 * kept in localStorage so working in another tab keeps this one open too. Users signed in with
 * "remember me" never see it — the cookie signs them back in.
 */
export function SessionTimeoutDialog() {
    const { t } = useTranslation('common');
    const { auth, session_timeout: config } = usePage<SharedData>().props;
    const enabled = Boolean(auth?.user) && !!config && !config.remembered && config.lifetime > 0;
    const lifetimeMs = (config?.lifetime ?? 0) * 60_000;
    const warnSeconds = Math.min(WARN_SECONDS, Math.floor(lifetimeMs / 2000));

    const [phase, setPhase] = useState<Phase>('active');
    const [secondsLeft, setSecondsLeft] = useState(0);
    const [dismissed, setDismissed] = useState(false);
    const [busy, setBusy] = useState(false);
    const phaseRef = useRef<Phase>('active');

    const check = useCallback(() => {
        const left = Math.ceil((readLastActivity() + lifetimeMs - MARGIN_MS - Date.now()) / 1000);
        const next: Phase = left <= 0 ? 'expired' : left <= warnSeconds ? 'expiring' : 'active';
        setSecondsLeft(Math.max(0, left));
        const prev = phaseRef.current;
        if (next === prev) return;
        phaseRef.current = next;
        setPhase(next);
        // back to active = someone (maybe another tab) reached the server again
        if (next === 'active') setDismissed(false);
        // flush unsaved work to a draft before the session goes (see useDraftAutosave)
        else if (prev === 'active') window.dispatchEvent(new CustomEvent('app:session-expiring'));
    }, [lifetimeMs, warnSeconds]);

    useEffect(() => {
        if (!enabled) return;
        trackFetchActivity();
        // this page itself came from the server
        markActivity();
        const offSuccess = router.on('success', () => markActivity());
        const onStorage = (e: StorageEvent) => {
            if (e.key === STORAGE_KEY) check();
        };
        window.addEventListener(ACTIVITY_EVENT, check);
        window.addEventListener('storage', onStorage);
        const timer = window.setInterval(check, 1000);
        check();
        return () => {
            offSuccess();
            window.removeEventListener(ACTIVITY_EVENT, check);
            window.removeEventListener('storage', onStorage);
            window.clearInterval(timer);
        };
    }, [enabled, check]);

    const continueWorking = async () => {
        setBusy(true);
        try {
            const response = await fetch(KEEP_ALIVE_URL, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            // the fetch patch has marked the activity on success
            if (!response.ok) {
                phaseRef.current = 'expired';
                setPhase('expired');
            }
        } catch {
            // offline — leave the countdown running
        } finally {
            setBusy(false);
        }
    };

    if (!enabled || phase === 'active') return null;

    const expiring = phase === 'expiring';

    return (
        <Dialog
            open={!dismissed}
            headerText={t('sessionTimeout.dialogTitle')}
            style={{ width: '20rem' }}
            onClose={() => setDismissed(true)}
            footer={
                <Bar
                    design="Footer"
                    endContent={
                        expiring ? (
                            <Button design="Emphasized" disabled={busy} onClick={continueWorking}>
                                {t('sessionTimeout.continueWorking')}
                            </Button>
                        ) : (
                            <>
                                <Button design="Emphasized" onClick={() => window.location.reload()}>
                                    {t('sessionTimeout.signIn')}
                                </Button>
                                <Button design="Transparent" onClick={() => setDismissed(true)}>
                                    {t('sessionTimeout.close')}
                                </Button>
                            </>
                        )
                    }
                />
            }
        >
            <IllustratedMessage
                name={expiring ? 'tnt/SessionExpiring' : 'tnt/SessionExpired'}
                design="Dialog"
                titleText={expiring ? t('sessionTimeout.titleExpiring') : t('sessionTimeout.titleExpired')}
                subtitleText={expiring ? t('sessionTimeout.descriptionExpiring', { seconds: secondsLeft }) : t('sessionTimeout.descriptionExpired')}
            />
        </Dialog>
    );
}
