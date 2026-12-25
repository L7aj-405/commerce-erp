function uiLocale(): string {
    return typeof document !== 'undefined' && document.documentElement.lang === 'ar' ? 'ar-MA' : 'fr-FR';
}

const numberFormatter = () => new Intl.NumberFormat(uiLocale());
const quantityFormatter = () => new Intl.NumberFormat(uiLocale(), {
    minimumFractionDigits: 0,
    maximumFractionDigits: 4,
});
/**
 * ISO 4217 minor units that differ from 2 — the twin of App\Support\Money::MINOR_UNITS. UAT-FIX-03: an amount is shown at
 * the precision at which the server enforces it (a TND deposit of 370.371 is never displayed as 370.37).
 */
const MINOR_UNITS: Record<string, number> = {
    BHD: 3, IQD: 3, JOD: 3, KWD: 3, LYD: 3, OMR: 3, TND: 3,
    BIF: 0, CLP: 0, DJF: 0, GNF: 0, ISK: 0, JPY: 0, KMF: 0, KRW: 0, PYG: 0, RWF: 0, UGX: 0, VND: 0, VUV: 0, XAF: 0, XOF: 0, XPF: 0,
};

export function currencyScale(currencyCode: string | null | undefined): number {
    return MINOR_UNITS[String(currencyCode ?? '').trim().toUpperCase()] ?? 2;
}

const moneyFormatter = (scale = 2) => new Intl.NumberFormat(uiLocale(), {
    minimumFractionDigits: scale,
    maximumFractionDigits: scale,
});

export function formatQuantity(value: number | string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '0';
    }

    const numeric = Number(value);

    if (!Number.isFinite(numeric)) {
        return String(value);
    }

    return quantityFormatter().format(numeric);
}

/**
 * Keep exact decimal input values while removing database scale that is not
 * meaningful to the person editing the field (for example 5.0000 -> 5).
 */
export function formatEditableNumber(value: number | string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '';
    }

    const raw = String(value).trim();

    if (!/^-?\d+(?:\.\d+)?$/.test(raw)) {
        return raw;
    }

    return raw.replace(/(\.\d*?[1-9])0+$/, '$1').replace(/\.0+$/, '');
}

export function formatSignedQuantity(value: number | string | null | undefined): string {
    const numeric = Number(value ?? 0);

    if (!Number.isFinite(numeric)) {
        return String(value ?? '0');
    }

    if (numeric > 0) {
        return `+${formatQuantity(numeric)}`;
    }

    return formatQuantity(numeric);
}

/**
 * An amount as the server presents it (UX-R11, App\Services\Finance\CurrencyTotals): a plain value when the platform currency
 * is the only one involved, otherwise one amount per currency. Currencies are never added or converted.
 */
export type MoneyValue = number | string | Record<string, string> | null | undefined;

function moneyParts(value: MoneyValue): number[] {
    if (value === null || value === undefined || value === '') return [];

    return (typeof value === 'object' ? Object.values(value) : [value]).map(Number);
}

/** True when any currency of the amount is above / below / different from zero. */
export const isMoneyPositive = (value: MoneyValue): boolean => moneyParts(value).some((n) => n > 0);
export const isMoneyNegative = (value: MoneyValue): boolean => moneyParts(value).some((n) => n < 0);
export const isMoneyNonZero = (value: MoneyValue): boolean => moneyParts(value).some((n) => n !== 0);

/** Currencies named by the given amounts (dirhams when they are all plain values). */
export function currenciesOf(...values: MoneyValue[]): string[] {
    const found = new Set(values.flatMap((v) => (v !== null && typeof v === 'object' ? Object.keys(v) : [])));

    return found.size > 0 ? [...found].sort() : ['MAD'];
}

/** One currency's part of an amount ("0" when it holds none). */
export function amountIn(value: MoneyValue, currency: string): string {
    if (value !== null && typeof value === 'object') return value[currency] ?? '0';

    return currency === 'MAD' ? String(value ?? '0') : '0';
}

/**
 * A rounding difference below the currency's minor unit (UAT-FIX-03), shown EXACTLY: formatMoney would round 0.0050 MAD to
 * "0,01 DH" and state a centime nobody can pay. Keeps at least the currency's decimals and up to the 4 internal ones.
 */
export function formatRoundingDifference(value: string | number | null | undefined, currencyCode = 'MAD'): string {
    const scale = currencyScale(currencyCode);
    const exact = roundDecimalString(String(value ?? '0'), 4);
    const decimals = Math.max(scale, (exact.split('.')[1] ?? '').replace(/0+$/, '').length);
    const text = new Intl.NumberFormat(uiLocale(), { minimumFractionDigits: decimals, maximumFractionDigits: decimals }).format(Number(exact));

    return `${text} ${currencyCode === 'MAD' ? 'DH' : currencyCode}`;
}

/**
 * Half-up (away from zero) rounding of a plain decimal string to `scale` digits, without floating point — the twin of
 * App\Support\Decimal::round. Anything that is not a plain decimal string is returned unchanged.
 */
export function roundDecimalString(value: string, scale: number): string {
    const match = /^\s*(-?)(\d*)(?:\.(\d*))?\s*$/.exec(value);
    if (!match || (match[2] === '' && (match[3] ?? '') === '')) return value;
    const [, sign, whole, fraction = ''] = match;
    const digits = ((whole || '0') + fraction.padEnd(scale + 1, '0').slice(0, scale)).split('').map(Number);
    if (Number(fraction.padEnd(scale + 1, '0')[scale]) >= 5) {
        let i = digits.length - 1;
        while (i >= 0) {
            if (digits[i] === 9) { digits[i] = 0; i--; continue; }
            digits[i] += 1;
            break;
        }
        if (i < 0) digits.unshift(1);
    }
    const text = digits.join('');
    const intPart = (scale > 0 ? text.slice(0, text.length - scale) : text).replace(/^0+(?=\d)/, '') || '0';
    const rounded = scale > 0 ? `${intPart}.${text.slice(text.length - scale)}` : intPart;

    return sign === '-' && /[1-9]/.test(rounded) ? `-${rounded}` : rounded;
}

export function formatMoney(value: MoneyValue, currencyCode = 'MAD'): string {
    if (value !== null && typeof value === 'object') {
        // A map names its own currencies: the fallback code never applies to it.
        return Object.entries(value).map(([code, amount]) => formatMoney(amount, code)).join(' · ');
    }
    if (value === null || value === undefined || value === '') {
        return currencyCode === 'MAD' ? '0,00 DH' : `${moneyFormatter(currencyScale(currencyCode)).format(0)} ${currencyCode}`;
    }

    const scale = currencyScale(currencyCode);
    // Decimal strings are rounded half-up as strings first: Number('456.785') is 456.78499999… and would show 456,78
    // while the server (Decimal::round) states 456,79.
    const numeric = Number(typeof value === 'string' ? roundDecimalString(value, scale) : value);

    if (!Number.isFinite(numeric)) {
        return String(value);
    }

    const normalized = Object.is(numeric, -0) || Math.abs(numeric) < 0.00005 ? 0 : numeric;
    const formatted = moneyFormatter(scale).format(normalized);

    return currencyCode === 'MAD' ? `${formatted} DH` : `${formatted} ${currencyCode}`;
}

export function formatDate(value: string): string {
    return new Intl.DateTimeFormat(uiLocale()).format(new Date(value));
}

/**
 * Parses a backend timestamp without ever throwing. Returns null for null, empty,
 * malformed or placeholder values ("Unverified", "N/A"...), so callers can render a
 * labelled fallback instead of crashing on `Intl.DateTimeFormat#format(Invalid Date)`.
 */
export function parseDateValue(value: unknown): Date | null {
    if (value === null || value === undefined || value === '') return null;
    if (typeof value !== 'string' && typeof value !== 'number') return null;
    if (typeof value === 'string' && value.trim() === '') return null;
    const date = new Date(value);

    return Number.isNaN(date.getTime()) ? null : date;
}

export function formatDateTime(value: string | number | null | undefined, fallback = '—'): string {
    const date = parseDateValue(value);
    if (date === null) return fallback;
    try {
        return new Intl.DateTimeFormat(uiLocale(), {
            dateStyle: 'short',
            timeStyle: 'short',
        }).format(date);
    } catch {
        return fallback;
    }
}

export function formatInteger(value: number): string {
    return numberFormatter().format(value);
}

/**
 * Business (calendar) dates arrive as `YYYY-MM-DD` or as a midnight timestamp of that same day. They are formatted from their
 * own Y-M-D parts in UTC, so the displayed day never shifts with the viewer's timezone and no time-of-day is ever shown.
 */
export function formatBusinessDate(value: string | null | undefined, fallback = '—'): string {
    if (value === null || value === undefined || value === '') return fallback;
    const parts = /^(\d{4})-(\d{2})-(\d{2})/u.exec(value);
    if (parts === null) return fallback;
    const date = new Date(Date.UTC(Number(parts[1]), Number(parts[2]) - 1, Number(parts[3])));

    return new Intl.DateTimeFormat(uiLocale(), { timeZone: 'UTC' }).format(date);
}
