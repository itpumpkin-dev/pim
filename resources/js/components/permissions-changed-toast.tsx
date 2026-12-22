import { FLOATING_STRIP_STYLE } from '@/components/flash-toast';
import { usePermissionsWatcher } from '@/hooks/use-permissions-watcher';
import { Button, MessageStrip } from '@ui5/webcomponents-react';
import { useTranslation } from 'react-i18next';

/** "your permissions changed — refresh to see them": the user stays signed in */
export function PermissionsChangedToast() {
    const { t } = useTranslation('common');
    const [noticeVisible, dismiss] = usePermissionsWatcher();

    if (!noticeVisible) return null;

    return (
        <MessageStrip design="Information" onClose={dismiss} style={FLOATING_STRIP_STYLE}>
            {t('permissionsChangedRefresh')}
            <div style={{ marginTop: '0.5rem' }}>
                <Button design="Emphasized" onClick={() => window.location.reload()}>
                    {t('permissionsChangedRefreshNow')}
                </Button>
            </div>
        </MessageStrip>
    );
}
