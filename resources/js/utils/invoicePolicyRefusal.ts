import type { TranslationKey } from '@/i18n/translations';
import { formatMoney } from '@/utils/format';

/** Why the customer's commercial policy refuses issuing the invoice now (CommercialPolicyResolver::invoiceRefusalDetail). */
export type InvoicePolicyRefusal = { code: string; source: string; percent?: string; required?: string; paid?: string; currency?: string };

const CODES = ['after_delivery', 'after_complete_delivery', 'after_full_payment', 'after_deposit'] as const;
const SOURCES = ['customer', 'organization_category', 'organization', 'platform'] as const;

/**
 * UAT-FIX-01 T35: the refusal worded in the user's language (the server keeps a French sentence for actions and audit).
 * Unknown codes fall back to the server text.
 */
export function invoicePolicyRefusalText(t: (key: TranslationKey) => string, refusal: InvoicePolicyRefusal | null | undefined, fallback: string | null = null): string | null {
    if (!refusal || !(CODES as readonly string[]).includes(refusal.code)) return fallback;
    const source = (SOURCES as readonly string[]).includes(refusal.source) ? refusal.source : 'platform';
    const currency = refusal.currency ?? 'MAD';

    return t(`invoicePolicy.refusal.${refusal.code}` as TranslationKey)
        .split('{source}').join(t(`invoicePolicy.refusal.source.${source}` as TranslationKey))
        .split('{percent}').join(String(Number(refusal.percent ?? 0)))
        .split('{required}').join(formatMoney(refusal.required ?? '0', currency))
        .split('{paid}').join(formatMoney(refusal.paid ?? '0', currency));
}
