import { PARENT_TABS } from '@/components/finance/FinanceClientsKit';
import { Alert } from '@/components/ui/Alert';
import { useI18n } from '@/i18n';
import type { SharedPageProps } from '@/types/app';
import { isChosen } from '@/utils/financeExperience';
import { Link, usePage } from '@inertiajs/react';

/** Pages that belong to one optional feature. Tabbed pages come from PARENT_TABS. */
const PAGES: Record<string, string> = {
    '/finance': 'fin.overview.summary',
    '/finance/ventes': 'fin.reports.sales',
    '/finance/factures-fournisseurs': 'fin.suppliers.invoices',
    '/finance/supplier-credit-notes': 'fin.suppliers.invoices',
    '/finance/situation-fin-de-mois': 'fin.closing.month_situation',
    '/finance/situation-fin-de-mois/echeanciers-fournisseurs': 'fin.suppliers.installments',
    '/finance/situation-fin-de-mois/charges-recurrentes': 'fin.charges.recurring',
    '/finance/commissions': 'fin.commissions',
    '/finance/commissions/ledger': 'fin.commissions',
    '/finance/commissions/rules': 'fin.commissions',
};

export function featureOfUrl(url: string): string | undefined {
    const [path, query = ''] = url.split('?');
    const section = new URLSearchParams(query).get('section');
    const tab = Object.values(PARENT_TABS).flat().find((candidate) => candidate.path === path && (candidate.section ? candidate.section === section : true));

    return tab?.feature ?? PAGES[path ?? ''];
}

/**
 * UX-R13: a direct link or bookmark to a view the level hides still opens it (the server authorizes as always); this line
 * says why it is not in the menu. Opening it changes nothing in the configuration.
 */
export function HiddenViewNotice() {
    const { t } = useI18n();
    const page = usePage<SharedPageProps>();
    const { financeExperience: experience, tenant } = page.props;
    const feature = featureOfUrl(page.url);
    if (!feature || isChosen(experience, feature)) return null;

    return (
        <div className="mb-4" data-testid="fx-hidden-view">
            <Alert tone="info">
                {experience?.live.includes(feature) ? t('fx.notice.live') : t('fx.notice.hidden')}{' '}
                {tenant.permissions.includes('settings.update') && <Link href="/settings/finance-experience" className="font-medium underline underline-offset-4">{t('fx.notice.change')}</Link>}
            </Alert>
        </div>
    );
}
