/** Rules of an explicit payment choice, shared by the sales order, exchange and correction forms. */
export type ChoiceAccount = { id: number; name: string; code?: string; accepted_methods: string[] };
export type Choice = { method: string; financial_account_id: string };

export const PAYMENT_METHODS = ['cash', 'card', 'bank_transfer', 'cheque'] as const;

export function accountsFor<T extends ChoiceAccount>(method: string, accounts: T[]): T[] {
    return method ? accounts.filter((account) => account.accepted_methods.includes(method)) : [];
}

/**
 * The cashier picked (or cleared) a method. The account is filled in only when exactly one accepts
 * it; with several, the cashier chooses, so money is never attributed by default.
 */
export function withMethod<T extends Choice>(entry: T, method: string, accounts: ChoiceAccount[]): T {
    const compatible = accountsFor(method, accounts);

    return { ...entry, method, financial_account_id: compatible.length === 1 ? String(compatible[0]!.id) : '' };
}

export type ChoiceProblem = { index: number; field: 'method' | 'account' };

/** What still has to be chosen, checked before anything is sent. The server validates again. */
export function choiceProblems(entries: Choice[], accounts: ChoiceAccount[]): ChoiceProblem[] {
    return entries.flatMap((entry, index): ChoiceProblem[] => {
        if (!entry.method) return [{ index, field: 'method' }];
        const chosen = accountsFor(entry.method, accounts).some((account) => String(account.id) === entry.financial_account_id);

        return chosen ? [] : [{ index, field: 'account' }];
    });
}
