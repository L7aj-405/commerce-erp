// Server-rendered by pos-checkout-integrity.test.ts.
import { I18nProvider } from '@/i18n';
import PosCheckoutPanel from '@/pages/Pos/PosCheckoutPanel';
import type { Account } from '@/pages/Pos/pos-shared';
import type { ActiveSale } from '@/pages/Pos/types';
import { renderToStaticMarkup } from 'react-dom/server';

export function renderCheckout(sale: ActiveSale, financialAccounts: Account[]): string {
    const noop = () => {};

    return renderToStaticMarkup(
        <I18nProvider>
            <PosCheckoutPanel
                sale={sale}
                currencyCode="MAD"
                financialAccounts={financialAccounts}
                canUpdateCustomer={false}
                savingCheckout={false}
                attachingCustomer={false}
                onBack={noop}
                onOpenCustomer={noop}
                onCustomerDetach={noop}
                onCheckoutStateSave={async () => {}}
                onReview={noop}
            />
        </I18nProvider>,
    );
}
