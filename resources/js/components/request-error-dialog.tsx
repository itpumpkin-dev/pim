import { router } from '@inertiajs/react';
import '@ui5/webcomponents-fiori/dist/illustrations/UnableToLoad.js';
import { Bar, Button, Dialog, IllustratedMessage } from '@ui5/webcomponents-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';

interface RequestError {
    /** HTTP status, or null when the server couldn't be reached */
    status: number | null;
    /** the response's HTML (an error page) — "รายละเอียด" opens it in a new tab, local dev only */
    html: string | null;
}

/**
 * Illustrated Message in a Dialog (sap.m.sample.IllustratedMessageInDialog): a Dialog with the
 * Error state, the sapIllus-UnableToLoad illustration and one Close button — shown when an
 * Inertia visit fails instead of Inertia's own modal with the raw error page:
 *  - `invalid`: the server answered without an Inertia page (500 / 503 / a gateway error page)
 *  - `exception`: the request never got an answer (offline, connection dropped)
 * 403 / 419 never get here — the server turns them into a flash and a redirect (bootstrap/app.php).
 */
export function RequestErrorDialog() {
    const { t } = useTranslation('common');
    const [error, setError] = useState<RequestError | null>(null);
    const [open, setOpen] = useState(false);

    useEffect(() => {
        const offInvalid = router.on('invalid', (event) => {
            event.preventDefault();
            const { status, data } = event.detail.response;
            setError({ status, html: typeof data === 'string' && data.trim() !== '' ? data : null });
            setOpen(true);
        });
        const offException = router.on('exception', (event) => {
            event.preventDefault();
            setError({ status: null, html: null });
            setOpen(true);
        });
        return () => {
            offInvalid();
            offException();
        };
    }, []);

    if (!error) return null;

    const description =
        error.status === null
            ? t('requestError.offline')
            : error.status === 503
              ? t('requestError.maintenance')
              : error.status >= 500
                ? t('requestError.server', { status: error.status })
                : t('requestError.unexpected', { status: error.status });

    const showDetails = () => {
        if (!error.html) return;
        const url = URL.createObjectURL(new Blob([error.html], { type: 'text/html' }));
        window.open(url, '_blank', 'noopener');
        window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
    };

    return (
        <Dialog
            open={open}
            headerText={t('requestError.dialogTitle')}
            state="Negative"
            style={{ width: '20rem' }}
            onClose={() => setOpen(false)}
            footer={
                <Bar
                    design="Footer"
                    endContent={
                        <>
                            {import.meta.env.DEV && error.html && (
                                <Button design="Transparent" onClick={showDetails}>
                                    {t('requestError.details')}
                                </Button>
                            )}
                            <Button design="Emphasized" onClick={() => setOpen(false)}>
                                {t('requestError.close')}
                            </Button>
                        </>
                    }
                />
            }
        >
            <IllustratedMessage name="UnableToLoad" design="Dialog" titleText={t('requestError.title')} subtitleText={description} />
        </Dialog>
    );
}
