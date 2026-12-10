/**
 * Where a Finance clients page sent the user from (customer account tab, register filters, ...). The origin travels as the
 * `fc_return` query parameter and is only honoured when it is a same-site Finance clients path: anything else is ignored.
 */
export function safeFinanceReturn(raw: string | null | undefined): string | null {
    if (!raw || !(raw.startsWith('/finance/clients/') || raw.startsWith('/finance/ca-encaisse')) || raw.startsWith('//') || raw.includes(String.fromCharCode(92)) || /[\r\n]/u.test(raw)) return null;

    return raw;
}

const LEGACY_PREFIX = new RegExp('^/finance/(facturation|encaissements|creances|journal)(?=[/?]|$)', 'u');

/** `href` with the current Finance clients location attached as its return target (legacy URLs map to their Finance clients alias). */
export function withFinanceReturn(href: string, from: string): string {
    const target = from.replace(LEGACY_PREFIX, '/finance/clients/$1');

    return `${href}${href.includes('?') ? '&' : '?'}fc_return=${encodeURIComponent(target)}`;
}

/**
 * Navigating between documents (invoice, credit note, order, payment) keeps the ORIGINAL Finance origin: the `fc_return` of the current
 * page is carried over unchanged (never replaced by the document page itself, which is not a Finance path and would be rejected).
 */
export function carryFinanceReturn(href: string, currentUrl: string): string {
    const query = new URLSearchParams(currentUrl.includes('?') ? currentUrl.slice(currentUrl.indexOf('?') + 1) : '');
    const origin = safeFinanceReturn(query.get('fc_return'));
    if (origin === null) return href;

    return `${href}${href.includes('?') ? '&' : '?'}fc_return=${encodeURIComponent(origin)}`;
}
