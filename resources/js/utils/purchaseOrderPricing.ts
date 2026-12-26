// PUR-02 P-01: pure rules for purchase-order line prices (the server validates and decides).

/** Same shape the server accepts: a non-negative decimal with at most 4 decimals. */
const PRICE_PATTERN = /^\d+(\.\d{1,4})?$/;

/** What the user typed, as the server expects it (decimal comma accepted). */
export function normalizePriceInput(value: string): string {
    return value.trim().replace(',', '.');
}

export function isValidPriceInput(value: string): boolean {
    return PRICE_PATTERN.test(normalizePriceInput(value));
}

/** A stored decimal ("120.0000") as an editable value ("120"); empty when there is no price. */
export function editablePrice(price: string | null): string {
    if (price === null) return '';

    return price.includes('.') ? price.replace(/0+$/, '').replace(/\.$/, '') : price;
}

/** Only the prices actually typed are sent: an empty field leaves the choice to the server. */
export function typedUnitPrices(prices: Record<string, string>): Record<string, string> {
    return Object.fromEntries(
        Object.entries(prices)
            .map(([id, value]) => [id, normalizePriceInput(value)])
            .filter(([, value]) => value !== ''),
    );
}

export type PriceSourceKey = 'purchaseOrders.priceSource.manual' | 'purchaseOrders.priceSource.catalog' | 'purchaseOrders.priceSource.quotation' | 'purchaseOrders.priceSource.missing';

/** Badge label of a line price; null for a legacy price with no recorded source. */
export function priceSourceKey(price: string | null, source: 'manual' | 'catalog' | 'quotation' | null): PriceSourceKey | null {
    if (price === null) return 'purchaseOrders.priceSource.missing';

    return source === null ? null : `purchaseOrders.priceSource.${source}`;
}
