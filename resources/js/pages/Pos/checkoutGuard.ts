/**
 * Rules of the customer identification guard shown before checkout.
 *
 * "Client comptoir" is not a customer record: it is a sale whose draft has no customer
 * (`sales_orders.customer_id` NULL, `customer: null` in the POS payload). Names are never
 * compared. A walk-in sale stays valid; the cashier only has to say it is intentional.
 */
export type GuardedSale = { id: number; customer: { id: number } | null; lines: readonly unknown[] };

/** `acknowledged` is the draft for which the cashier chose to continue as a walk-in. */
export function needsCustomerIdentification(sale: GuardedSale, acknowledged: number | null): boolean {
    return sale.customer === null && acknowledged !== sale.id;
}

/**
 * The walk-in acknowledgement only holds for the same draft, still without a customer and still
 * holding articles. Anything else (other draft, no draft, customer attached, emptied cart) drops it.
 */
export function retainedAcknowledgement(acknowledged: number | null, sale: GuardedSale | null): number | null {
    return sale && sale.id === acknowledged && sale.customer === null && sale.lines.length > 0 ? acknowledged : null;
}

/** Checkout resumes only when the draft that asked for identification really holds that customer. */
export function canResumeCheckout(requestedFor: number | null, sale: GuardedSale | null, customerId: number): boolean {
    return requestedFor !== null && sale?.id === requestedFor && sale.customer?.id === customerId;
}
