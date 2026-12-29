/** PUR-08: props of the finance tabs of the supplier fiche (SupplierController@show / SupplierFiche). */
export type FicheTab = 'statement' | 'aging' | 'advances' | 'credits';
export type FicheAccess = Record<FicheTab, boolean> & { pay: boolean };
export type FicheFilters = { tab?: 'overview' | FicheTab; currency?: string; from?: string; to?: string; as_of?: string };
export type DirectMethod = 'cash' | 'card' | 'bank_transfer';

export type StatementRow = {
    date: string;
    kind: 'invoice' | 'invoice_void' | 'obligation' | 'obligation_cancel' | 'credit_note' | 'credit_note_void' | 'advance' | 'payment' | 'payment_reversal';
    id: number;
    number: string | null;
    label: string;
    debit: string;
    credit: string;
    balance: string;
    url: string | null;
};
export type Statement = {
    currency: string;
    currencies: string[];
    from: string;
    to: string;
    opening: string;
    closing: string;
    debit: string;
    credit: string;
    rows: StatementRow[];
};
export type AgingBucket = 'current' | 'd1_30' | 'd31_60' | 'd61_90' | 'd90_plus';
export type Aging = {
    as_of: string;
    rows: { currency_code: string; buckets: Record<AgingBucket, string>; open: string; advances: string; credits: string; net: string }[];
};
export type AdvanceAllocation = { id: number; obligation_id: number; obligation_number: string | null; amount: string; effective_date: string; removable: boolean };
export type Advance = {
    id: number;
    number: string;
    date: string;
    status: 'posted' | 'reversed';
    method: DirectMethod | 'cheque' | 'traite';
    reference: string | null;
    store_id: number | null;
    store: string | null;
    currency_code: string;
    amount: string;
    allocated: string;
    available: string;
    allocations: AdvanceAllocation[];
};
export type Credit = {
    id: number;
    internal_number: string;
    credit_note_number: string;
    date: string | null;
    status: 'draft' | 'approved' | 'void';
    store: string | null;
    currency_code: string;
    total_ttc: string;
    allocated: string;
    available: string;
};
export type FicheTabData =
    | { key: 'statement'; data: Statement }
    | { key: 'aging'; data: Aging }
    | { key: 'advances'; data: { rows: Advance[] } }
    | { key: 'credits'; data: { rows: Credit[] } };

export type Payable = {
    id: number;
    number: string;
    label: string;
    due_date: string | null;
    currency_code: string;
    store_id: number | null;
    store: string | null;
    open: string;
};
export type Payables = {
    obligations: Payable[];
    stores: { id: number; name: string }[];
    accounts: { id: number; name: string; code: string; currency_code: string; accepted_methods: string[] | null }[];
    methods: DirectMethod[];
    today: string;
};
