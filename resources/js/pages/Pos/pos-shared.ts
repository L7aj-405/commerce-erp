import type { Customer } from './types';

export type Account = { id: number; name: string; code: string; type: string; currency_code: string; accepted_methods: string[] };

/**
 * Scoped POS pending signals. Every field is derived from the `usePendingKeys`
 * map in `Index.tsx`, so a control can show precise loading/disabled state
 * without a single global `busy` freezing the whole point of sale.
 */
export type PosPending = {
    /** A quantity or discount write is in flight for this cart line. */
    line: (lineId: number) => boolean;
    /** This cart line is being removed. */
    removing: (lineId: number) => boolean;
    /** The global (order-level) discount is being written. */
    globalDiscount: boolean;
    /** Authoritative totals are being recalculated by the server. */
    recalculating: boolean;
    /** The current sale is being put on hold. */
    hold: boolean;
};

export type PaymentMethod = 'cash' | 'card' | 'bank_transfer' | 'cheque';

/**
 * POS settlement choice. This drives the payment UI and the payload sent to
 * the server — it is never sent itself: `full`/`partial` submit one or more
 * real `payments` rows, `deferred` submits an empty `payments` array so no
 * Payment record is ever created for money that has not moved yet.
 */
export type SettlementMode = 'full' | 'partial' | 'deferred';

export type PaymentDraft = {
    method: PaymentMethod | '';
    financial_account_id: number | '';
    amount: string;
    cash_received: string;
    reference: string;
    amountTouched: boolean;
    cashReceivedTouched: boolean;
    /** The cashier picked the receipt account themselves (never set by a default). */
    accountTouched: boolean;
};

/** Where the goods physically leave inventory — independent of pickup / delivery. */
export type FulfillmentOrigin = 'showroom' | 'direct';

/** Pickup → Showroom; delivery keeps its historical direct dispatch by default. */
export function defaultOriginFor(mode: 'pickup' | 'delivery'): FulfillmentOrigin {
    return mode === 'delivery' ? 'direct' : 'showroom';
}

export type CheckoutState = {
    fulfillment_mode: 'pickup' | 'delivery';
    fulfillment_origin: FulfillmentOrigin;
    shipping_fee: string;
    delivery_address: string;
    delivery_phone: string;
    delivery_notes: string;
};

export type CustomerForm = {
    display_name: string;
    company_name: string;
    contact_name: string;
    phone: string;
    email: string;
    tax_identifier: string;
    billing_address: string;
};

export type CompletePayload = {
    fulfillment_mode: 'pickup' | 'delivery';
    fulfillment_origin: FulfillmentOrigin;
    payments: Array<{ method: string; financial_account_id: number; amount: string; cash_received?: string | null; reference?: string | null }>;
};

export type ReviewPayment = {
    method: PaymentMethod;
    label: string;
    amount: string;
    cash_received: string | null;
    reference: string | null;
    financial_account_id: number;
    account_label: string | null;
};

export type ReviewData = {
    fulfillment_mode: 'pickup' | 'delivery';
    fulfillment_origin: FulfillmentOrigin;
    totals: {
        subtotal_excl_tax: string;
        discount: string;
        net_excl_tax: string;
        tax_total: string;
        shipping: string;
        total: string;
    };
    paid: string;
    remaining: string;
    payments: ReviewPayment[];
    customer: Customer | null;
    delivery: { address: string; phone: string; notes: string } | null;
    requires_replenishment: boolean;
    remote_required: string;
    print: boolean;
};

/** UAT-FIX-03: the credit decision the checkout will take (CustomerCreditGuard::preview), shown before confirming. */
export type CreditPreview = {
    status: 'none' | 'warn' | 'block';
    reason: 'limit_exceeded' | 'customer_blocked' | 'currency_not_comparable' | null;
    message: string | null;
    projected_increase: string;
    exposure_after: string | null;
    credit_limit: string | null;
    currency: string;
};

export const blankCustomerForm = (): CustomerForm => ({
    display_name: '',
    company_name: '',
    contact_name: '',
    phone: '',
    email: '',
    tax_identifier: '',
    billing_address: '',
});

export function normalizeAmount(value: string): string {
    const numeric = Number(value);
    if (!Number.isFinite(numeric) || numeric <= 0) {
        return '';
    }

    return numeric.toFixed(4);
}

export function positiveAmount(value: string): number {
    const numeric = Number(value);

    return Number.isFinite(numeric) && numeric > 0 ? numeric : 0;
}

export function customerTypeFor(customer: Customer | null): 'individual' | 'company' {
    return customer?.type === 'company' ? 'company' : 'individual';
}

export function customerFormFrom(customer: Customer | null): CustomerForm {
    if (!customer) {
        return blankCustomerForm();
    }

    return {
        display_name: customer.type === 'company' ? '' : customer.display_name,
        company_name: customer.company_name ?? '',
        contact_name: customer.type === 'company' ? customer.display_name : '',
        phone: customer.phone ?? '',
        email: customer.email ?? '',
        tax_identifier: customer.tax_identifier ?? '',
        billing_address: customer.billing_address ?? '',
    };
}

/**
 * A Finance Account can accept several Payment methods at once (see
 * FinancialAccount::acceptsMethod() server-side) — this reads that same
 * per-account list rather than a hardcoded type→method table, so the UI
 * never drifts out of sync with what the backend actually accepts.
 */
export function compatibleAccounts(method: PaymentMethod | '', financialAccounts: Account[]): Account[] {
    if (!method) {
        return [];
    }

    return financialAccounts.filter((account) => account.accepted_methods.includes(method));
}

/**
 * The receipt account a payment row may keep for `method`. An account is only filled in
 * automatically when it is the sole compatible one; with several, the cashier must choose
 * (a previous choice is kept only if they made it and it is still compatible).
 */
export function accountForMethod(
    method: PaymentMethod | '',
    financialAccounts: Account[],
    current: Pick<PaymentDraft, 'financial_account_id' | 'accountTouched'>,
): Pick<PaymentDraft, 'financial_account_id' | 'accountTouched'> {
    const compatible = compatibleAccounts(method, financialAccounts);
    if (current.accountTouched && compatible.some((account) => account.id === current.financial_account_id)) {
        return { financial_account_id: current.financial_account_id, accountTouched: true };
    }

    return { financial_account_id: compatible.length === 1 ? compatible[0]!.id : '', accountTouched: false };
}

/** Re-checks every row's account against today's accounts (restored snapshots, refreshed props). */
export function reconcilePaymentAccounts(payments: PaymentDraft[], financialAccounts: Account[]): PaymentDraft[] {
    let changed = false;
    const next = payments.map((payment) => {
        const account = accountForMethod(payment.method, financialAccounts, payment);
        if (account.financial_account_id === payment.financial_account_id && account.accountTouched === payment.accountTouched) return payment;
        changed = true;

        return { ...payment, ...account };
    });

    return changed ? next : payments;
}

/** The cashier chose (or cleared) the method of one payment row. */
export function assignPaymentMethod(
    payments: PaymentDraft[],
    index: number,
    method: PaymentMethod | '',
    total: string,
    financialAccounts: Account[],
): PaymentDraft[] {
    return payments.map((payment, itemIndex) => {
        if (itemIndex !== index) return payment;
        const allocatedElsewhere = payments.reduce((carry, row, rowIndex) => (rowIndex === index ? carry : carry + positiveAmount(row.amount)), 0);
        const suggestion = Math.max(0, Number(total) - allocatedElsewhere).toFixed(4);
        // Clearing the method keeps the amount: the row then asks for a method again.
        const amount = payment.amountTouched || !method ? payment.amount : normalizeAmount(suggestion);

        return {
            ...payment,
            ...accountForMethod(method, financialAccounts, payment),
            method,
            amount,
            cash_received: method === 'cash' ? (payment.cashReceivedTouched ? payment.cash_received : amount) : '',
            cashReceivedTouched: method === 'cash' ? payment.cashReceivedTouched : false,
        };
    });
}

/**
 * Full settlement: an amount the cashier never edited follows the order total. This covers the
 * first row even before a method is chosen; additional blank rows stay blank.
 */
export function followOrderTotal(payments: PaymentDraft[], total: string): PaymentDraft[] {
    let changed = false;
    const next = payments.map((payment, index) => {
        if (payment.amountTouched || (!payment.method && index > 0)) return payment;
        const amount = normalizeAmount(total);
        if (payment.amount === amount) return payment;
        changed = true;

        return { ...payment, amount, cash_received: payment.method === 'cash' && !payment.cashReceivedTouched ? amount : payment.cash_received };
    });

    return changed ? next : payments;
}

/** The full-settlement starting row: the amount is prefilled, the method is never chosen for the cashier. */
export function buildInitialPayment(total: string): PaymentDraft {
    return { ...buildEmptyPayment(), amount: normalizeAmount(total) };
}

export function buildEmptyPayment(): PaymentDraft {
    return {
        method: '',
        financial_account_id: '',
        amount: '',
        cash_received: '',
        reference: '',
        amountTouched: false,
        cashReceivedTouched: false,
        accountTouched: false,
    };
}

export { newOperationId } from '@/utils/uuid';
