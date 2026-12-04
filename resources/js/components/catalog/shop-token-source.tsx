import { ObjectStatus } from '@ui5/webcomponents-react';
import { useTranslation } from 'react-i18next';

/** SalesPlatformController::tokenSource() — what a shop calls its marketplace with. */
export interface ShopTokenSource {
    source: 'pim' | 'n8n' | null;
    n8n_id: number | string | null;
    token: { id: number; shop_name: string | null; shop_id: string | null; region: string | null } | null;
    /** why a linked own token is not used: expired / refresh_failed / shop_missing / unusable */
    problem: string | null;
}

const secondary = { color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' } as const;

/**
 * "Linked account" cell of the shop tables: PIM token (green), n8n account
 * (orange — also when the own token can't be used, with the reason) or
 * not linked.
 */
export function ShopTokenSourceCell({ platformLabel, value }: { platformLabel: string; value?: ShopTokenSource | null }) {
    const { t } = useTranslation('catalog');

    const problem = value?.problem
        ? t('tokenPimNotUsed', {
              reason: t(
                  value.problem === 'expired'
                      ? 'tokenProblemExpired'
                      : value.problem === 'refresh_failed'
                        ? 'tokenProblemRefreshFailed'
                        : value.problem === 'shop_missing'
                          ? 'tokenProblemShopMissing'
                          : 'tokenProblemUnusable',
              ),
          })
        : null;

    if (value?.source === 'pim') {
        return (
            <div style={{ display: 'flex', flexDirection: 'column' }}>
                <ObjectStatus state="Positive">{t('tokenSourcePim')}</ObjectStatus>
                {value.token && (
                    <span style={secondary}>
                        {value.token.shop_name ?? '—'}
                        {value.token.shop_id ? ` · Seller ID ${value.token.shop_id}` : ''}
                        {value.token.region ? ` · ${value.token.region}` : ''}
                    </span>
                )}
            </div>
        );
    }

    if (value?.source === 'n8n') {
        return (
            <div style={{ display: 'flex', flexDirection: 'column' }}>
                <ObjectStatus state="Critical">{t('tokenSourceN8n', { account: `${platformLabel} #${value.n8n_id}` })}</ObjectStatus>
                {problem && <span style={secondary}>{problem}</span>}
            </div>
        );
    }

    if (problem) {
        return <ObjectStatus state="Negative">{problem}</ObjectStatus>;
    }

    return <span style={{ color: 'var(--sapContent_LabelColor)', fontStyle: 'italic' }}>{t('noLinkedAccount')}</span>;
}
