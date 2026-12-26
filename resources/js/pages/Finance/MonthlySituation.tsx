import { useFinanceFeature } from '@/hooks/useFinanceFeature';
import ExportStudio from "@/components/exports/ExportStudio";
import DatePicker from "@/components/ui/DatePicker";
import FinanceFilters, {
    type FinanceStore,
} from "@/components/finance/FinanceFilters";
import { summarizePaymentAmount } from "@/components/finance/paymentAmount";
import { isReasonBlank } from "@/components/finance/reasonValidation";
import { useFreshAuth } from "@/components/auth/FreshAuthProvider";
import { Button, ButtonLink, DownloadLink } from "@/components/ui/Button";
import EmptyState from "@/components/ui/EmptyState";
import { MetricCard } from "@/components/ui/MetricCard";
import { Amount, Kpi, KpiGroup } from "@/components/finance/FinanceUi";
import PageHeader from "@/components/ui/PageHeader";
import { AdvancedFilterBar, ChoiceFilter, FilterSearch } from "@/components/ui/AdvancedFilterBar";
import type { FilterChip } from "@/components/ui/AdvancedFilterBar";
import { Badge } from "@/components/ui/StatusBadge";
import type { StatusVariant } from "@/components/ui/StatusBadge";
import { TablePager } from "@/components/ui/TableShell";
import { Sheet } from "@/components/ui/Sheet";
import ApplicationShell from "@/layouts/ApplicationShell";
import { useBusinessToday } from "@/utils/businessDate";
import { useI18n } from "@/i18n";
import {
    formatBusinessDate,
    formatDate,
    formatDateTime,
    formatEditableNumber,
    formatMoney,
    isMoneyNegative,
    isMoneyPositive,
    type MoneyValue,
} from "@/utils/format";
import { Head, router, useForm } from "@inertiajs/react";
import {
    type FormEvent,
    type InputHTMLAttributes,
    type ReactNode,
    useEffect,
    useMemo,
    useState,
} from "react";
import { newOperationId } from '@/utils/uuid';

type Option = { value: string; label: string };
type Entity = {
    id: number;
    name: string;
    code?: string;
    currency_code?: string;
};
type PaymentHistory = {
    allocation_id: number;
    payment_id: number;
    number: string;
    date: string;
    method: string;
    amount: string;
    status: string;
    reference: string | null;
    account: Entity | null;
    reversal_reason: string | null;
    recorded_by: string | null;
    recorded_at: string | null;
    reversed_at: string | null;
    reversed_by: string | null;
};
type Instrument = {
    id: number;
    number: string;
    type: string;
    external_reference: string;
    amount: string;
    issue_date: string;
    maturity_date: string;
    state: string;
    status: string;
    status_label: string;
    account: Entity | null;
};
type FutureObligation = {
    id: number;
    number: string;
    due_date: string;
    supplier: string;
    reference: string | null;
    amount: string;
    currency_code: string;
    source: string;
};
type ExpectedCollection = {
    id: number;
    sales_order_id: number;
    order_number: string;
    customer: string;
    label: string | null;
    reference: string | null;
    expected_date: string;
    amount: string;
    matched: string;
    remaining: string;
    currency_code: string;
    status: string;
    notes: string | null;
};
type ReceivableOrder = {
    id: number;
    number: string;
    customer: string;
    outstanding: string;
    currency_code: string;
};
type AllocationOption = {
    id: number;
    sales_order_id: number;
    number: string;
    date: string;
    available: string;
};
type Treasury = {
    mode: "historical" | "current" | "future";
    balance: {
        complete: boolean;
        total: string | null;
        configured_count: number;
        unconfigured_count: number;
        as_of: string;
        reason: string | null;
    };
    expected: MoneyValue;
    remaining_outflows: MoneyValue;
    overdue: MoneyValue;
    projected: MoneyValue;
    shortage: MoneyValue;
    currency_code: string;
    /** Money on the accounts, per currency (null while no currency has every account configured). */
    available: MoneyValue;
};
type MonthReview = {
    id: number | null;
    status: "open" | "reviewed" | "closed";
    reviewed_at: string | null;
    reviewed_by: string | null;
    closed_at: string | null;
    closed_by: string | null;
    reopened_at: string | null;
    reopened_by: string | null;
    note: string | null;
    stale: boolean;
    warnings: { key: string; message: string }[];
    can_review: boolean;
    can_close: boolean;
    scope_note: string | null;
};
type Obligation = {
    id: number;
    number: string;
    category: string;
    category_label: string;
    label: string;
    store: Entity | null;
    supplier: Entity | null;
    supplier_id: number | null;
    beneficiary_name: string | null;
    beneficiary: string;
    reference: string | null;
    due_date: string;
    planned_amount: string;
    paid_amount: string;
    remaining_amount: string;
    currency_code: string;
    planned_payment_method: string | null;
    preferred_financial_account_id: number | null;
    preferred_financial_account: Entity | null;
    notes: string | null;
    status: string;
    status_label: string;
    carry_forward: boolean;
    created_by: string | null;
    created_at: string | null;
    cancelled_at: string | null;
    cancelled_by: string | null;
    cancellation_reason: string | null;
    payments: PaymentHistory[];
    recurring_template_id: number | null;
    recurring_period: string | null;
    committed_amount: string;
    /** From the supplier-invoice integration (absent for legacy/manual obligations). */
    supplier_invoice?: { id: number; internal_number: string; invoice_number: string } | null;
    locked_by_invoice?: boolean;
    supplier_installment_plan_id?: number | null;
    /** D-A10: the plan has a posted payment or an instrument and can no longer be restructured. */
    locked_by_plan?: boolean;
    instruments: Instrument[];
};
type Paginator = {
    data: Obligation[];
    links: { url: string | null; label: string; active: boolean }[];
    from: number | null;
    to: number | null;
    total: number;
};
type DebtBuckets = { total: MoneyValue; overdue: MoneyValue; this_month: MoneyValue; next_month: MoneyValue; later: MoneyValue };
type Props = {
    organization: { id: number; name: string };
    period: string;
    periodLabel: string;
    storeId: number | null;
    filters: {
        category?: string;
        status?: string;
        supplier_id?: number;
        search?: string;
    };
    stores: FinanceStore[];
    suppliers: Entity[];
    financialAccounts: (Entity & { accepted_methods: string[] | null })[];
    categories: Option[];
    paymentMethods: Option[];
    currencyCode: string;
    kpis: {
        planned: MoneyValue;
        paid: MoneyValue;
        remaining: MoneyValue;
        overdue: MoneyValue;
        count: number;
        overdue_count: number;
    };
    breakdown: Record<
        "current_month" | "carried_forward" | "inclusive",
        { planned: MoneyValue; paid: MoneyValue; remaining: MoneyValue; count: number }
    >;
    obligations: Paginator;
    futureObligations: FutureObligation[];
    recurringTemplatesCount: number;
    can: { manage: boolean; pay: boolean; export: boolean; reopen?: boolean };
    treasury: Treasury;
    expectedCollections: ExpectedCollection[];
    view?: "closing" | "expenses";
    overdueNow?: MoneyValue;
    supplierDebt?: { suppliers: DebtBuckets; charges: DebtBuckets } | null;
    supplierSummary?: { beneficiary: string; currency_code: string; planned: string; paid: string; remaining: string; overdue: string; committed: string; next_due_date: string | null; obligation_count: number }[];
    receivableOrders: ReceivableOrder[];
    collectionAllocationOptions: AllocationOption[];
    monthReview: MonthReview;
};

const inputClass = "control-input";
const selectClass = "control-select";
const textareaClass = "control-input min-h-24 py-2";

// PUR-02 P-24/P-25 (the server enforces both): cheques and traites go through the instrument form, never a direct
// payment; an account only takes the methods it accepts, and a traite settles by bank transfer.
const DIRECT_METHODS = ["cash", "card", "bank_transfer"];
const isInstrumentMethod = (method: string) => method === "cheque" || method === "traite";
const accountAccepts = (account: { accepted_methods: string[] | null }, method: string) =>
    (account.accepted_methods ?? []).includes(method === "traite" ? "bank_transfer" : method);

const emptyObligation = (currency: string, today: string) => ({
    store_id: "",
    category: "other",
    label: "",
    supplier_id: "",
    beneficiary_name: "",
    reference: "",
    due_date: today,
    planned_amount: "",
    currency_code: currency,
    planned_payment_method: "",
    preferred_financial_account_id: "",
    notes: "",
});
const subtractExact = (left: string, right: string) => {
    const parse = (v: string) => {
        const [a = "0", b = ""] = v.split(".");
        return BigInt(a) * 10000n + BigInt((b + "0000").slice(0, 4));
    };
    const n = parse(left) - parse(right);
    const safe = n < 0n ? 0n : n;
    return `${safe / 10000n}.${String(safe % 10000n).padStart(4, "0")}`;
};

export default function MonthlySituation(props: Props) {
    const shows = useFinanceFeature();
    const expenses = props.view === "expenses";
    const projection = !expenses && shows('fin.closing.treasury_projection');
    const businessToday = useBusinessToday();
    const [clearedOn, setClearedOn] = useState<Record<number, string>>({});
    const { t } = useI18n();
    const { submit: submitProtected } = useFreshAuth();
    const {
        period,
        storeId,
        stores,
        suppliers,
        financialAccounts,
        categories,
        paymentMethods,
        currencyCode,
        kpis,
        obligations,
        can,
    } = props;
    const [editing, setEditing] = useState<Obligation | null>(null);
    const [detail, setDetail] = useState<Obligation | null>(null);
    const [paying, setPaying] = useState<Obligation | null>(null);
    const [creating, setCreating] = useState(false);
    const [cancelling, setCancelling] = useState<Obligation | null>(null);
    const [reversing, setReversing] = useState<PaymentHistory | null>(null);
    const [instrumentFor, setInstrumentFor] = useState<Obligation | null>(null);
    const [cancellingInstrument, setCancellingInstrument] =
        useState<Instrument | null>(null);
    const [expectedEditing, setExpectedEditing] =
        useState<ExpectedCollection | null>(null);
    const [expectedCreating, setExpectedCreating] = useState(false);
    const [expectedCancelling, setExpectedCancelling] =
        useState<ExpectedCollection | null>(null);
    const [expectedMatching, setExpectedMatching] =
        useState<ExpectedCollection | null>(null);
    const [search, setSearch] = useState(props.filters.search ?? "");
    const [closingMonth, setClosingMonth] = useState(false);
    const [reopeningMonth, setReopeningMonth] = useState(false);
    const [protectedProcessing, setProtectedProcessing] = useState<string | null>(null);

    const obligationForm = useForm(emptyObligation(currencyCode, businessToday));
    const paymentForm = useForm({
        store_id: "",
        financial_account_id: "",
        supplier_id: "",
        beneficiary_name: "",
        payment_method: "bank_transfer",
        amount: "",
        currency_code: currencyCode,
        payment_date: businessToday,
        reference: "",
        notes: "",
        idempotency_key: "",
        allocations: [{ obligation_id: 0, amount: "" }],
    });
    const cancelForm = useForm({ reason: "" });
    const reverseForm = useForm({ reason: "" });
    const instrumentCancelForm = useForm({ reason: "" });
    const instrumentForm = useForm({
        type: "cheque",
        external_reference: "",
        amount: "",
        issue_date: businessToday,
        maturity_date: businessToday,
        financial_account_id: "",
        notes: "",
    });
    const generationForm = useForm({ month: period });
    const expectedForm = useForm({
        sales_order_id: "",
        label: "",
        reference: "",
        expected_date: businessToday,
        expected_amount: "",
        notes: "",
    });
    const expectedCancelForm = useForm({ reason: "" });
    const matchForm = useForm({ payment_allocation_id: "", amount: "" });
    const reviewForm = useForm({ month: period, note: "" });
    const closeForm = useForm({
        month: period,
        note: "",
        acknowledge_warnings: false,
    });
    const reopenForm = useForm({ month: period, reason: "" });

    const [filtering, setFiltering] = useState(false);
    const applyFilters = (next: Record<string, string | number | undefined>) =>
        router.get(
            "/finance/situation-fin-de-mois",
            {
                month: period,
                store_id: storeId ?? "",
                category: props.filters.category ?? "",
                status: props.filters.status ?? "",
                supplier_id: props.filters.supplier_id ?? "",
                search: props.filters.search ?? "",
                ...next,
            },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
                onStart: () => setFiltering(true),
                onFinish: () => setFiltering(false),
            },
        );
    // Live search (debounced); the server param and validation are unchanged.
    useEffect(() => {
        if (search === (props.filters.search ?? "")) return;
        const timer = window.setTimeout(() => applyFilters({ search }), 350);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);
    const planLockText = (row: Obligation) =>
        row.supplier_installment_plan_id
            ? t(row.locked_by_plan ? "finance.obligation.planLock.frozenBody" : "finance.obligation.planLock.body")
            : undefined;
    const statusOptions: Option[] = [
        { value: "upcoming", label: t("status.upcoming") },
        { value: "partial", label: t("status.partially_paid") },
        { value: "paid", label: t("status.paid") },
        { value: "overdue", label: t("status.overdue") },
        { value: "cancelled", label: t("status.cancelled") },
    ];
    const supplierOptions: Option[] = suppliers.map((supplier) => ({ value: String(supplier.id), label: supplier.name }));
    const obligationChips: FilterChip[] = [];
    if (props.filters.search) {
        obligationChips.push({ key: "search", label: t("filters.search"), value: props.filters.search, onRemove: () => setSearch("") });
    }
    const pushChip = (key: "category" | "status" | "supplier_id", label: string, options: Option[]) => {
        const current = props.filters[key];
        if (!current) return;
        obligationChips.push({
            key,
            label,
            value: options.find((option) => option.value === String(current))?.label ?? String(current),
            onRemove: () => applyFilters({ [key]: "" }),
        });
    };
    pushChip("category", t("finance.monthEnd.type"), categories);
    pushChip("status", t("common.status"), statusOptions);
    pushChip("supplier_id", t("common.supplier"), supplierOptions);

    const openCreate = () => {
        obligationForm.setData(emptyObligation(currencyCode, businessToday));
        obligationForm.clearErrors();
        setCreating(true);
    };
    const openEdit = (row: Obligation) => {
        obligationForm.setData({
            store_id: row.store?.id ? String(row.store.id) : "",
            category: row.category,
            label: row.label,
            supplier_id: row.supplier_id ? String(row.supplier_id) : "",
            beneficiary_name: row.beneficiary_name ?? "",
            reference: row.reference ?? "",
            due_date: row.due_date,
            planned_amount: formatEditableNumber(row.planned_amount),
            currency_code: row.currency_code,
            planned_payment_method: row.planned_payment_method ?? "",
            preferred_financial_account_id: row.preferred_financial_account_id
                ? String(row.preferred_financial_account_id)
                : "",
            notes: row.notes ?? "",
        });
        obligationForm.clearErrors();
        setEditing(row);
    };
    // Direct methods the chosen account accepts (all of them while no account is chosen).
    const directMethodsFor = (accountId: string) => {
        const account = financialAccounts.find((a) => String(a.id) === accountId);
        return DIRECT_METHODS.filter((method) => !account || accountAccepts(account, method));
    };
    const directMethodFor = (accountId: string, preferred: string) => {
        const methods = directMethodsFor(accountId);
        return methods.includes(preferred) ? preferred : (methods[0] ?? "");
    };
    const instrumentAccountId = (accountId: string, type: string) =>
        financialAccounts.some((a) => String(a.id) === accountId && accountAccepts(a, type)) ? accountId : "";

    const openPayment = (row: Obligation) => {
        const accountId = row.preferred_financial_account_id
            ? String(row.preferred_financial_account_id)
            : "";
        paymentForm.setData({
            store_id: row.store?.id ? String(row.store.id) : "",
            financial_account_id: accountId,
            supplier_id: row.supplier_id ? String(row.supplier_id) : "",
            beneficiary_name: row.beneficiary_name ?? "",
            payment_method: directMethodFor(accountId, row.planned_payment_method ?? "bank_transfer"),
            amount: formatEditableNumber(
                subtractExact(row.remaining_amount, row.committed_amount),
            ),
            currency_code: row.currency_code,
            payment_date: businessToday,
            reference: row.reference ?? "",
            notes: "",
            idempotency_key: newOperationId(),
            allocations: [
                {
                    obligation_id: row.id,
                    amount: formatEditableNumber(
                        subtractExact(
                            row.remaining_amount,
                            row.committed_amount,
                        ),
                    ),
                },
            ],
        });
        paymentForm.clearErrors();
        setPaying(row);
    };
    const openInstrument = (
        row: Obligation,
        type = row.planned_payment_method === "traite" ? "traite" : "cheque",
        accountId = row.preferred_financial_account_id
            ? String(row.preferred_financial_account_id)
            : "",
    ) => {
        instrumentForm.setData({
            type,
            external_reference: "",
            amount: formatEditableNumber(
                subtractExact(row.remaining_amount, row.committed_amount),
            ),
            issue_date: businessToday,
            maturity_date: row.due_date,
            financial_account_id: instrumentAccountId(accountId, type),
            notes: "",
        });
        instrumentForm.clearErrors();
        setInstrumentFor(row);
    };
    const syncPaymentAmount = (amount: string) =>
        paymentForm.setData((data) => ({
            ...data,
            amount,
            allocations: [{ ...data.allocations[0], amount }],
        }));

    const submitObligation = (event: FormEvent) => {
        event.preventDefault();
        // A normal submit never carries an earlier duplicate confirmation.
        obligationForm.transform((data) => data);
        if (editing)
            obligationForm.patch(
                `/finance/situation-fin-de-mois/obligations/${editing.id}`,
                { preserveScroll: true, onSuccess: () => setEditing(null) },
            );
        else
            obligationForm.post("/finance/situation-fin-de-mois/obligations", {
                preserveScroll: true,
                onSuccess: () => setCreating(false),
            });
    };
    // PUR-08 P8-8: the server warns once about a debt already recorded by a supplier invoice.
    const confirmDuplicate = () => {
        obligationForm.transform((data) => ({ ...data, confirm_duplicate: true }));
        obligationForm.post("/finance/situation-fin-de-mois/obligations", {
            preserveScroll: true,
            onSuccess: () => setCreating(false),
        });
    };
    const paymentSummary = paying
        ? summarizePaymentAmount(paying, paymentForm.data.amount)
        : null;
    const submitPayment = (event: FormEvent) => {
        event.preventDefault();
        if (paymentSummary?.problem) return;
        paymentForm.clearErrors();
        void submitProtected({
            method: "post", url: "/finance/situation-fin-de-mois/outgoing-payments", data: paymentForm.data,
            preserveScroll: true, onStart: () => setProtectedProcessing("payment"),
            onSuccess: () => setPaying(null), onError: (errors) => paymentForm.setError(errors),
            onFinish: () => setProtectedProcessing(null),
        });
    };
    const hasRows = obligations.data.length > 0;
    const exportQuery = new URLSearchParams({
        month: period,
        ...(storeId ? { store_id: String(storeId) } : {}),
        ...(props.filters.category ? { category: props.filters.category } : {}),
        ...(props.filters.status ? { status: props.filters.status } : {}),
        ...(props.filters.supplier_id
            ? { supplier_id: String(props.filters.supplier_id) }
            : {}),
        ...(props.filters.search ? { search: props.filters.search } : {}),
    }).toString();

    return (
        <ApplicationShell wide>
            <Head title={expenses ? t("gf.exp.title") : t("finance.monthEnd.title")} />
            <PageHeader
                title={expenses ? t("gf.exp.title") : t("finance.monthEnd.title")}
                description={`${props.organization.name} · ${props.periodLabel} · ${expenses ? t("gf.exp.description") : t("finance.monthEnd.description")}`}
                actions={
                    <>
                        <ButtonLink
                            href="/finance/situation-fin-de-mois/echeanciers-fournisseurs"
                            variant="secondary"
                        >
                            {t("finance.monthEnd.supplierSchedules")}
                        </ButtonLink>
                        <ButtonLink
                            href="/finance/situation-fin-de-mois/charges-recurrentes"
                            variant="secondary"
                        >
                            {t("finance.monthEnd.recurringCharges")}
                        </ButtonLink>
                        {can.export && (
                            <ExportStudio
                                reports={(expenses
                                    ? ["disbursements", "supplier_obligations", "supplier_balances"]
                                    : ["supplier_obligations", "supplier_balances", "disbursements"]
                                ).map((key) => ({ key, filters: { ...Object.fromEntries(new URLSearchParams(exportQuery)) } }))}
                                downloads={[{ label: t("common.exportExcel"), href: `/finance/situation-fin-de-mois/export/xlsx?${exportQuery}`, filename: `situation-${period}.xlsx` }]}
                            />
                        )}
                        {can.manage && !expenses && (
                            <Button
                                variant="secondary"
                                onClick={() => {
                                    expectedForm.reset();
                                    expectedForm.setData(
                                        "expected_date",
                                        businessToday,
                                    );
                                    setExpectedCreating(true);
                                }}
                            >
                                {t("finance.monthEnd.planCollection")}
                            </Button>
                        )}
                        {can.manage && props.recurringTemplatesCount > 0 && (
                            <Button
                                variant="secondary"
                                loading={generationForm.processing}
                                onClick={() =>
                                    generationForm.post(
                                        "/finance/situation-fin-de-mois/charges-recurrentes/generate",
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                {t("finance.monthEnd.generateMonth")}
                            </Button>
                        )}
                        {can.manage && (
                            <Button onClick={openCreate}>
                                {t("finance.monthEnd.addObligation")}
                            </Button>
                        )}
                    </>
                }
            />

            <FinanceFilters
                path={expenses ? "/finance/depenses" : "/finance/situation-fin-de-mois"}
                period={period}
                storeId={storeId}
                stores={stores}
                extra={{
                    category: props.filters.category,
                    status: props.filters.status,
                    supplier_id: props.filters.supplier_id,
                    search: props.filters.search,
                }}
            />

            {!expenses && shows('fin.closing.month_review') && (
            <section className="surface-card mb-6 p-4">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <div className="flex items-center gap-2">
                            <h2 className="font-semibold text-ink">
                                {t("finance.monthEnd.reviewOf")}{" "}
                                {props.periodLabel}
                            </h2>
                            <ReviewStatus status={props.monthReview.status} />
                        </div>
                        <p className="mt-1 text-sm text-ink-muted">
                            {props.monthReview.status === "closed" &&
                            props.monthReview.closed_at
                                ? `${t("finance.monthEnd.closedOn")} ${formatDateTime(props.monthReview.closed_at)} ${t("finance.monthEnd.by")} ${props.monthReview.closed_by ?? "—"}`
                                : props.monthReview.status === "reviewed" &&
                                    props.monthReview.reviewed_at
                                  ? `${t("finance.monthEnd.reviewedOn")} ${formatDateTime(props.monthReview.reviewed_at)} ${t("finance.monthEnd.by")} ${props.monthReview.reviewed_by ?? "—"}`
                                  : t("finance.monthEnd.openMonth")}
                        </p>
                        {props.monthReview.scope_note && (
                            <p className="mt-1 text-xs text-ink-faint">
                                {props.monthReview.scope_note}
                            </p>
                        )}
                    </div>
                    {can.manage && (
                        <div className="flex flex-wrap items-center gap-2">
                            {props.monthReview.status !== "closed" &&
                                !props.monthReview.can_close && (
                                    <p
                                        className="max-w-sm text-xs text-ink-muted"
                                        data-testid="month-close-unavailable"
                                    >
                                        {t("finance.monthEnd.closeUnavailable")}
                                    </p>
                                )}
                            {props.monthReview.status !== "closed" &&
                                props.monthReview.can_review && (
                                    <Button
                                        variant="secondary"
                                        loading={reviewForm.processing}
                                        onClick={() =>
                                            reviewForm.post(
                                                "/finance/situation-fin-de-mois/review",
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {t("finance.monthEnd.markReviewed")}
                                    </Button>
                                )}
                            {props.monthReview.status !== "closed" &&
                                props.monthReview.can_close && (
                                    <Button
                                        onClick={() => setClosingMonth(true)}
                                    >
                                        {t("finance.monthEnd.close")}
                                    </Button>
                                )}
                            {props.monthReview.status === "closed" && can.reopen !== false && (
                                <Button
                                    variant="secondary"
                                    onClick={() => setReopeningMonth(true)}
                                >
                                    {t("finance.monthEnd.reopen")}
                                </Button>
                            )}
                        </div>
                    )}
                </div>
                {(props.monthReview.stale ||
                    props.monthReview.warnings.length > 0 ||
                    isMoneyPositive(props.treasury.overdue) ||
                    props.expectedCollections.some(
                        (x) => x.status === "overdue",
                    )) && (
                    <div className="mt-4 grid gap-2 text-sm">
                        {props.monthReview.stale && (
                            <div className="rounded-field bg-warning-soft px-3 py-2 text-warning">
                                {t("finance.monthEnd.staleWarning")}
                            </div>
                        )}
                        {props.monthReview.warnings.map((w) => (
                            <div
                                key={w.key}
                                className="rounded-field bg-warning-soft px-3 py-2 text-warning"
                            >
                                {w.message}
                            </div>
                        ))}
                        {isMoneyPositive(props.treasury.overdue) && (
                            <div className="rounded-field bg-danger-soft px-3 py-2 text-danger">
                                {t("finance.monthEnd.overdueObligations")}
                            </div>
                        )}
                        {props.expectedCollections.some(
                            (x) => x.status === "overdue",
                        ) && (
                            <div className="rounded-field bg-warning-soft px-3 py-2 text-warning">
                                {t("finance.monthEnd.overdueCollections")}
                            </div>
                        )}
                    </div>
                )}
            </section>
            )}

            {expenses && (
                <>
                    <KpiGroup label={t("gf.exp.title")}>
                        <Kpi label={t("gf.exp.recorded")} emphasis><Amount value={kpis.planned} strong /></Kpi>
                        <Kpi label={t("gf.exp.paid")}><Amount value={kpis.paid} /></Kpi>
                        <Kpi label={t("gf.exp.unpaid")} emphasis><Amount value={kpis.remaining} strong /></Kpi>
                        <Kpi label={t("gf.exp.overdue")}><Amount value={props.overdueNow ?? kpis.overdue} tone={isMoneyPositive(props.overdueNow ?? kpis.overdue) ? "danger" : undefined} /></Kpi>
                    </KpiGroup>
                    {props.supplierDebt && (
                        <section aria-labelledby="exp-debt" className="mt-5">
                            <h2 id="exp-debt" className="mb-3 text-sm font-semibold text-ink">{t("gf.exp.supplierDebt")}</h2>
                            <KpiGroup label={t("gf.ov.supTotal")}>
                                <Kpi label={t("gf.ov.supTotal")} emphasis><Amount value={props.supplierDebt.suppliers.total} strong /></Kpi>
                                <Kpi label={t("gf.ov.supOverdue")}><Amount value={props.supplierDebt.suppliers.overdue} tone={isMoneyPositive(props.supplierDebt.suppliers.overdue) ? "danger" : undefined} /></Kpi>
                                <Kpi label={t("gf.ov.supThisMonth")}><Amount value={props.supplierDebt.suppliers.this_month} /></Kpi>
                                <Kpi label={t("gf.ov.supNextMonth")}><Amount value={props.supplierDebt.suppliers.next_month} /></Kpi>
                                <Kpi label={t("gf.ov.supLater")}><Amount value={props.supplierDebt.suppliers.later} /></Kpi>
                            </KpiGroup>
                            <div className="mt-3" />
                            <KpiGroup label={t("gf.exp.chargesDebt")}>
                                <Kpi label={t("gf.ov.chargesTotal")}><Amount value={props.supplierDebt.charges.total} /></Kpi>
                                <Kpi label={t("gf.ov.chargesOverdue")}><Amount value={props.supplierDebt.charges.overdue} tone={isMoneyPositive(props.supplierDebt.charges.overdue) ? "danger" : undefined} /></Kpi>
                            </KpiGroup>
                        </section>
                    )}
                    <div className="mb-6" />
                </>
            )}
            {!expenses && (
            <>
            <div className="mb-6 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <MetricCard
                    label={
                        props.treasury.mode === "historical"
                            ? t("finance.monthEnd.historicalPosition")
                            : t("finance.monthEnd.currentBalance")
                    }
                    value={
                        props.treasury.available !== null
                            ? formatMoney(props.treasury.available)
                            : t("common.notConfigured")
                    }
                    helper={
                        t("finance.monthEnd.balanceCoverage")
                            .replace(
                                "{configured}",
                                String(props.treasury.balance.configured_count),
                            )
                            .replace(
                                "{unknown}",
                                String(
                                    props.treasury.balance.unconfigured_count,
                                ),
                            ) +
                        (storeId
                            ? ` · ${t("finance.monthEnd.organizationBalance")}`
                            : "")
                    }
                    unconfigured={props.treasury.available === null}
                />
                <MetricCard
                    label={t("finance.monthEnd.expectedCollections")}
                    value={formatMoney(props.treasury.expected)}
                    tone="positive"
                />
                <MetricCard
                    label={t("finance.monthEnd.remainingObligations")}
                    value={formatMoney(props.treasury.remaining_outflows)}
                    tone="negative"
                />
                {projection && (
                <MetricCard
                    label={t("finance.monthEnd.forecast")}
                    value={
                        props.treasury.projected === null
                            ? t("common.unavailable")
                            : formatMoney(props.treasury.projected)
                    }
                    helper={
                        props.treasury.projected === null
                            ? t("finance.monthEnd.configureOpeningBalance")
                            : undefined
                    }
                    tone={
                        isMoneyNegative(props.treasury.projected)
                            ? "negative"
                            : "forecast"
                    }
                    unconfigured={props.treasury.projected === null}
                />
                )}
            </div>
            <div className="mb-6 grid gap-3 sm:grid-cols-2">
                <MetricCard
                    level="secondary"
                    label={t("finance.monthEnd.overdue")}
                    value={formatMoney(props.treasury.overdue)}
                    tone={
                        isMoneyPositive(props.treasury.overdue)
                            ? "negative"
                            : "neutral"
                    }
                />
                {projection && (
                <MetricCard
                    level="secondary"
                    label={t("finance.monthEnd.shortage")}
                    value={
                        props.treasury.shortage === null
                            ? t("common.unavailable")
                            : isMoneyPositive(props.treasury.shortage)
                              ? formatMoney(props.treasury.shortage)
                              : t("common.none")
                    }
                    tone={
                        isMoneyPositive(props.treasury.shortage)
                            ? "negative"
                            : "neutral"
                    }
                />
                )}
            </div>
            </>
            )}

            {expenses && (props.supplierSummary?.length ?? 0) > 0 && (
                <section className="surface-card mb-6 overflow-x-auto p-0" aria-labelledby="gf-suppliers">
                    <h2 id="gf-suppliers" className="px-4 pt-4 text-sm font-semibold">{t("gf.exp.suppliers")} · {props.periodLabel}</h2>
                    <p className="px-4 pb-2 pt-1 text-xs text-ink-muted">{t("gf.exp.suppliers.help")}</p>
                    <table className="w-full text-sm">
                        <thead className="text-start text-xs text-ink-muted">
                            <tr>
                                <th className="px-4 py-2 text-start">{t("gf.exp.supplier")}</th>
                                <th className="px-4 py-2 text-end">{t("gf.exp.recorded")}</th>
                                <th className="px-4 py-2 text-end">{t("gf.exp.paid")}</th>
                                <th className="px-4 py-2 text-end">{t("gf.exp.unpaid")}</th>
                                <th className="px-4 py-2 text-end">{t("gf.exp.overdue")}</th>
                                <th className="px-4 py-2 text-start">{t("gf.exp.nextDue")}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {props.supplierSummary!.map((row) => (
                                <tr key={`${row.beneficiary}-${row.currency_code}`} className="border-t border-line">
                                    <td className="px-4 py-2">{row.beneficiary}</td>
                                    <td className="px-4 py-2 text-end"><Amount value={row.planned} currency={row.currency_code} /></td>
                                    <td className="px-4 py-2 text-end"><Amount value={row.paid} currency={row.currency_code} /></td>
                                    <td className="px-4 py-2 text-end"><Amount value={row.remaining} currency={row.currency_code} strong /></td>
                                    <td className="px-4 py-2 text-end"><Amount value={row.overdue} currency={row.currency_code} tone={Number(row.overdue) > 0 ? "danger" : undefined} /></td>
                                    <td className="px-4 py-2">{formatBusinessDate(row.next_due_date)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </section>
            )}

            <section
                className="surface-card mb-6 overflow-hidden p-0"
                aria-labelledby="fin-breakdown-title"
            >
                <div className="px-4 pt-4">
                    <h2 id="fin-breakdown-title" className="text-sm font-semibold">
                        {t("finance.monthEnd.breakdown.title")} · {props.periodLabel}
                    </h2>
                </div>
                <div className="overflow-x-auto">
                    <table className="erp-table min-w-[520px]">
                        <thead>
                            <tr>
                                <th className="px-4 py-3 font-semibold" />
                                <th className="num px-4 py-3 font-semibold">
                                    {t("finance.monthEnd.planned")}
                                </th>
                                <th className="num px-4 py-3 font-semibold">
                                    {t("orders.show.paid")}
                                </th>
                                <th className="num px-4 py-3 font-semibold">
                                    {t("orders.show.remaining")}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            {(
                                [
                                    ["current_month", "currentMonth"],
                                    ["carried_forward", "carriedForward"],
                                    ["inclusive", "inclusive"],
                                ] as const
                            ).map(([key, label]) => (
                                <tr
                                    key={key}
                                    className={key === "inclusive" ? "font-semibold" : ""}
                                >
                                    <th scope="row" className="px-4 py-3 text-start font-medium">
                                        {t(`finance.monthEnd.breakdown.${label}`)}
                                    </th>
                                    {(["planned", "paid", "remaining"] as const).map((field) => (
                                        <td key={field} className="num px-4 py-3">
                                            {formatMoney(props.breakdown[key][field])}
                                        </td>
                                    ))}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="px-4 pb-4 pt-2 text-xs text-ink-muted">
                    {t("finance.monthEnd.breakdown.hint")}
                </p>
            </section>

            {projection && props.treasury.mode !== "historical" && (
                <div className="surface-card mb-6 p-4 text-sm">
                    <div className="grid gap-2 sm:grid-cols-[1fr_auto]">
                        <span>{t("finance.monthEnd.currentBalanceShort")}</span>
                        <strong>
                            {props.treasury.available !== null
                            ? formatMoney(props.treasury.available)
                            : t("common.notConfigured")}
                        </strong>
                        <span>
                            + {t("finance.monthEnd.expectedCollections")}
                        </span>
                        <strong>
                            {formatMoney(props.treasury.expected)}
                        </strong>
                        <span>
                            − {t("finance.monthEnd.remainingUntilPeriodEnd")}
                        </span>
                        <strong>
                            {formatMoney(props.treasury.remaining_outflows)}
                        </strong>
                        <span className="border-t border-line pt-2 font-semibold">
                            {t("finance.monthEnd.forecast")}
                        </span>
                        <strong className="border-t border-line pt-2">
                            {props.treasury.projected === null
                                ? t("common.unavailable")
                                : formatMoney(props.treasury.projected)}
                        </strong>
                    </div>
                </div>
            )}

            <div className="mb-4">
                <AdvancedFilterBar
                    label={t("finance.monthEnd.searchPlaceholder")}
                    search={
                        <FilterSearch
                            value={search}
                            onChange={setSearch}
                            loading={filtering && search !== (props.filters.search ?? "")}
                            label={t("common.search")}
                            placeholder={t("finance.monthEnd.searchPlaceholder")}
                        />
                    }
                    chips={obligationChips}
                    activeCount={obligationChips.length}
                    loading={filtering}
                    onReset={() => {
                        setSearch("");
                        applyFilters({
                            category: "",
                            status: "",
                            supplier_id: "",
                            search: "",
                        });
                    }}
                >
                    <ChoiceFilter
                        label={t("finance.monthEnd.type")}
                        allLabel={t("finance.monthEnd.allTypes")}
                        options={categories}
                        value={props.filters.category || undefined}
                        onChange={(value) => applyFilters({ category: value ?? "" })}
                    />
                    <ChoiceFilter
                        label={t("common.status")}
                        allLabel={t("common.allStatuses")}
                        options={statusOptions}
                        value={props.filters.status || undefined}
                        onChange={(value) => applyFilters({ status: value ?? "" })}
                    />
                    <ChoiceFilter
                        label={t("common.supplier")}
                        allLabel={t("finance.monthEnd.allSuppliers")}
                        searchable={suppliers.length > 8}
                        options={supplierOptions}
                        value={props.filters.supplier_id ? String(props.filters.supplier_id) : undefined}
                        onChange={(value) => applyFilters({ supplier_id: value ?? "" })}
                    />
                </AdvancedFilterBar>
            </div>

            {!hasRows && obligationChips.length > 0 ? (
                <EmptyState
                    title={t("filters.noMatch")}
                    description={t("filters.noMatchHelp")}
                    actions={
                        <Button
                            variant="secondary"
                            onClick={() => {
                                setSearch("");
                                applyFilters({ category: "", status: "", supplier_id: "", search: "" });
                            }}
                        >
                            {t("filters.reset")}
                        </Button>
                    }
                />
            ) : !hasRows ? (
                <EmptyState
                    title={t("finance.monthEnd.emptyTitle")}
                    description={
                        props.recurringTemplatesCount > 0
                            ? t("finance.monthEnd.emptyRecurring")
                            : t("finance.monthEnd.emptyManual")
                    }
                    actions={
                        can.manage ? (
                            <div className="flex flex-wrap justify-center gap-2">
                                <Button onClick={openCreate}>
                                    {t("finance.monthEnd.addObligation")}
                                </Button>
                                <ButtonLink
                                    href="/finance/situation-fin-de-mois/charges-recurrentes"
                                    variant="secondary"
                                >
                                    {t("finance.monthEnd.addRecurring")}
                                </ButtonLink>
                                {props.recurringTemplatesCount > 0 && (
                                    <Button
                                        variant="secondary"
                                        loading={generationForm.processing}
                                        onClick={() =>
                                            generationForm.post(
                                                "/finance/situation-fin-de-mois/charges-recurrentes/generate",
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        {t("finance.monthEnd.generateCharges")}
                                    </Button>
                                )}
                            </div>
                        ) : undefined
                    }
                />
            ) : (
                <section className="surface-card overflow-hidden p-0">
                    <div className="overflow-x-auto">
                        <table className="erp-table min-w-[1120px]">
                            <thead>
                                <tr>
                                    {[
                                        t("finance.monthEnd.dueDate"),
                                        t("finance.monthEnd.number"),
                                        t("finance.monthEnd.label"),
                                        t("finance.monthEnd.type"),
                                        t(
                                            "finance.monthEnd.supplierBeneficiary",
                                        ),
                                        t("common.reference"),
                                        t("finance.monthEnd.planned"),
                                        t("orders.show.paid"),
                                        t("orders.show.remaining"),
                                        t("common.status"),
                                        t("common.actions"),
                                    ].map((h, index) => (
                                        <th
                                            key={h}
                                            className={`px-4 py-3 font-semibold ${index >= 6 && index <= 8 ? "num" : ""}`}
                                        >
                                            {h}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {obligations.data.map((row) => (
                                    <tr
                                        key={row.id}
                                        className={
                                            row.carry_forward
                                                ? "bg-danger-soft/30"
                                                : ""
                                        }
                                    >
                                        <td className="px-4 py-3 whitespace-nowrap">
                                            {formatDate(row.due_date)}
                                        </td>
                                        <td
                                            className="bidi-isolate px-4 py-3 font-medium text-ink"
                                            dir="ltr"
                                        >
                                            {row.number}
                                        </td>
                                        <td className="px-4 py-3">
                                            <button
                                                className="text-start font-medium text-ink hover:underline"
                                                onClick={() => setDetail(row)}
                                            >
                                                {row.label}
                                            </button>
                                            {row.recurring_template_id && (
                                                <span className="ms-2 inline-flex rounded-full bg-accent-soft px-2 py-0.5 text-[11px] font-semibold text-accent">
                                                    {t(
                                                        "finance.monthEnd.recurring",
                                                    )}
                                                </span>
                                            )}
                                            {row.store && (
                                                <p className="text-xs text-ink-muted">
                                                    {row.store.name}
                                                </p>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            {row.category_label}
                                        </td>
                                        <td className="px-4 py-3">
                                            {row.beneficiary}
                                        </td>
                                        <td className="px-4 py-3 text-ink-muted">
                                            {row.reference ?? "—"}
                                        </td>
                                        <td className="num px-4 py-3">
                                            {formatMoney(
                                                row.planned_amount,
                                                row.currency_code,
                                            )}
                                        </td>
                                        <td className="num px-4 py-3">
                                            {formatMoney(
                                                row.paid_amount,
                                                row.currency_code,
                                            )}
                                        </td>
                                        <td className="num px-4 py-3 font-semibold">
                                            {formatMoney(
                                                row.remaining_amount,
                                                row.currency_code,
                                            )}
                                            {Number(row.committed_amount) >
                                                0 && (
                                                <p className="text-[11px] font-normal text-warning">
                                                    {t(
                                                        "finance.monthEnd.committed",
                                                    )}{" "}
                                                    {formatMoney(
                                                        row.committed_amount,
                                                        row.currency_code,
                                                    )}
                                                </p>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            <Status
                                                value={row.status}
                                                label={row.status === "cancelled" ? t("finance.obligation.cancelledBadge") : row.status_label}
                                            />
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="flex gap-1">
                                                <Button
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() =>
                                                        setDetail(row)
                                                    }
                                                >
                                                    {t("common.view")}
                                                </Button>
                                                {can.pay &&
                                                    ![
                                                        "paid",
                                                        "cancelled",
                                                    ].includes(row.status) && (
                                                        <Button
                                                            size="sm"
                                                            variant="secondary"
                                                            onClick={() =>
                                                                openPayment(row)
                                                            }
                                                        >
                                                            {t(
                                                                "finance.monthEnd.pay",
                                                            )}
                                                        </Button>
                                                    )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}
            {hasRows && (
                <div className="mt-4">
                    <TablePager links={obligations.links} from={obligations.from} to={obligations.to} total={obligations.total} />
                </div>
            )}

            {!expenses && shows('fin.closing.expected_collections') && (
            <section className="mt-7">
                <div className="mb-3">
                    <h2 className="text-lg font-semibold">
                        {t("finance.monthEnd.expectedCollections")}
                    </h2>
                    <p className="text-sm text-ink-muted">
                        {t("finance.monthEnd.forecastOnly")}
                    </p>
                </div>
                {props.expectedCollections.length === 0 ? (
                    <EmptyState compact title={t("finance.monthEnd.noExpectedCollection")} />
                ) : (
                    <div className="surface-card overflow-x-auto p-0">
                        <table className="erp-table min-w-[900px] text-sm">
                            <thead>
                                <tr>
                                    {[
                                        t("common.date"),
                                        t("orders.show.order"),
                                        t("common.customer"),
                                        t("finance.monthEnd.planned"),
                                        t("finance.monthEnd.matched"),
                                        t("orders.show.remaining"),
                                        t("common.status"),
                                        t("common.actions"),
                                    ].map((x, index) => (
                                        <th key={x} className={`px-4 py-3 ${index >= 3 && index <= 5 ? "num" : ""}`}>
                                            {x}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {props.expectedCollections.map((row) => (
                                    <tr key={row.id}>
                                        <td className="px-4 py-3">
                                            {formatDate(row.expected_date)}
                                        </td>
                                        <td className="bidi-isolate px-4 py-3 font-medium" dir="ltr">
                                            {row.order_number}
                                        </td>
                                        <td className="px-4 py-3">
                                            {row.customer}
                                        </td>
                                        <td className="num px-4 py-3">
                                            {formatMoney(
                                                row.amount,
                                                row.currency_code,
                                            )}
                                        </td>
                                        <td className="num px-4 py-3">
                                            {formatMoney(
                                                row.matched,
                                                row.currency_code,
                                            )}
                                        </td>
                                        <td className="num px-4 py-3 font-semibold">
                                            {formatMoney(
                                                row.remaining,
                                                row.currency_code,
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            <Status
                                                value={row.status}
                                                label={
                                                    {
                                                        planned:
                                                            t(
                                                                "status.upcoming",
                                                            ),
                                                        partial:
                                                            t("status.partial"),
                                                        received: t(
                                                            "finance.monthEnd.received",
                                                        ),
                                                        overdue:
                                                            t("status.overdue"),
                                                        cancelled:
                                                            t(
                                                                "status.cancelled",
                                                            ),
                                                    }[row.status] ?? row.status
                                                }
                                            />
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="flex gap-1">
                                                {can.manage &&
                                                    row.status !==
                                                        "cancelled" &&
                                                    row.status !==
                                                        "received" && (
                                                        <>
                                                            <Button
                                                                size="sm"
                                                                variant="ghost"
                                                                onClick={() => {
                                                                    expectedForm.setData(
                                                                        {
                                                                            sales_order_id:
                                                                                String(
                                                                                    row.sales_order_id,
                                                                                ),
                                                                            label:
                                                                                row.label ??
                                                                                "",
                                                                            reference:
                                                                                row.reference ??
                                                                                "",
                                                                            expected_date:
                                                                                row.expected_date,
                                                                            expected_amount:
                                                                                formatEditableNumber(
                                                                                    row.amount,
                                                                                ),
                                                                            notes:
                                                                                row.notes ??
                                                                                "",
                                                                        },
                                                                    );
                                                                    setExpectedEditing(
                                                                        row,
                                                                    );
                                                                }}
                                                            >
                                                                {t(
                                                                    "common.edit",
                                                                )}
                                                            </Button>
                                                            <Button
                                                                size="sm"
                                                                variant="secondary"
                                                                onClick={() => {
                                                                    matchForm.setData(
                                                                        {
                                                                            payment_allocation_id:
                                                                                "",
                                                                            amount: formatEditableNumber(
                                                                                row.remaining,
                                                                            ),
                                                                        },
                                                                    );
                                                                    setExpectedMatching(
                                                                        row,
                                                                    );
                                                                }}
                                                            >
                                                                {t(
                                                                    "finance.monthEnd.match",
                                                                )}
                                                            </Button>
                                                            <Button
                                                                size="sm"
                                                                variant="danger"
                                                                onClick={() => {
                                                                    expectedCancelForm.setData(
                                                                        "reason",
                                                                        "",
                                                                    );
                                                                    setExpectedCancelling(
                                                                        row,
                                                                    );
                                                                }}
                                                            >
                                                                {t(
                                                                    "common.cancel",
                                                                )}
                                                            </Button>
                                                        </>
                                                    )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </section>
            )}

            {props.futureObligations.length > 0 && (
                <section className="mt-7">
                    <div className="mb-3">
                        <h2 className="text-lg font-semibold">
                            {t("finance.monthEnd.futureDueDates")}
                        </h2>
                        <p className="text-sm text-ink-muted">
                            {t("finance.monthEnd.futureHelp")}
                        </p>
                    </div>
                    <div className="surface-card overflow-x-auto p-0">
                        <table className="erp-table min-w-[640px] text-sm">
                            <thead>
                                <tr>
                                    {[
                                        t("common.date"),
                                        t("common.supplier"),
                                        t("common.reference"),
                                        t("common.amount"),
                                        t("common.source"),
                                    ].map((x, index) => (
                                        <th key={x} className={`px-4 py-3 ${index === 3 ? "num" : ""}`}>
                                            {x}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {props.futureObligations.map((x) => (
                                    <tr key={x.id}>
                                        <td className="px-4 py-3">
                                            {formatDate(x.due_date)}
                                        </td>
                                        <td className="px-4 py-3">
                                            {x.supplier}
                                        </td>
                                        <td className="px-4 py-3">
                                            {x.reference ?? "—"}
                                        </td>
                                        <td className="num px-4 py-3 font-medium">
                                            {formatMoney(
                                                x.amount,
                                                x.currency_code,
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-ink-muted">
                                            {x.source}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </section>
            )}

            <Sheet
                open={creating || !!editing}
                onClose={() => {
                    setCreating(false);
                    setEditing(null);
                }}
                title={
                    editing
                        ? `${t("common.edit")} ${editing.number}`
                        : t("finance.monthEnd.addObligation")
                }
                description={t("finance.monthEnd.obligationFormHelp")}
                widthClassName="max-w-2xl"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="secondary"
                            onClick={() => {
                                setCreating(false);
                                setEditing(null);
                            }}
                        >
                            {t("common.cancel")}
                        </Button>
                        <Button
                            form="obligation-form"
                            type="submit"
                            loading={obligationForm.processing}
                        >
                            {t("common.save")}
                        </Button>
                    </div>
                }
            >
                {(obligationForm.errors as Record<string, string>).duplicate_warning && (
                    <div role="alert" className="mx-5 mt-5 rounded-field border border-warning/40 bg-warning-soft p-3 text-sm text-ink">
                        <p className="font-semibold">{t("supplierFiche.duplicateTitle")}</p>
                        <p className="mt-1">{(obligationForm.errors as Record<string, string>).duplicate_warning}</p>
                        <Button type="button" size="sm" variant="secondary" className="mt-2" loading={obligationForm.processing} onClick={confirmDuplicate}>
                            {t("supplierFiche.saveAnyway")}
                        </Button>
                    </div>
                )}
                <ObligationForm
                    form={obligationForm}
                    stores={stores}
                    suppliers={suppliers}
                    accounts={financialAccounts}
                    categories={categories}
                    methods={paymentMethods}
                    onSubmit={submitObligation}
                />
            </Sheet>

            <Sheet
                open={!!detail}
                onClose={() => setDetail(null)}
                title={detail?.number}
                description={detail?.label}
                widthClassName="max-w-xl"
            >
                {detail && (
                    <div className="space-y-6 p-5">
                        <Detail row={detail} />
                        <section>
                            <h3 className="mb-3 text-sm font-semibold">
                                {t("orders.show.paymentHistory")}
                            </h3>
                            {detail.payments.length === 0 ? (
                                <p className="text-sm text-ink-muted">
                                    {t("orders.show.noPayment")}
                                </p>
                            ) : (
                                <div className="space-y-2">
                                    {detail.payments.map((p) => (
                                        <div
                                            key={p.allocation_id}
                                            className="rounded-field border border-line p-3"
                                        >
                                            <div className="flex items-start justify-between gap-3">
                                                <div>
                                                    <p className="font-medium">
                                                        {p.number} ·{" "}
                                                        {formatDate(p.date)}
                                                    </p>
                                                    <p className="text-xs text-ink-muted">
                                                        {p.account?.name ?? "—"}{" "}
                                                        ·{" "}
                                                        {paymentMethods.find(
                                                            (m) =>
                                                                m.value ===
                                                                p.method,
                                                        )?.label ?? p.method}
                                                    </p>
                                                    <p className="text-xs text-ink-muted">
                                                        {t("common.reference")}
                                                        {" : "}
                                                        {p.reference ?? "—"}
                                                    </p>
                                                    <p className="text-xs text-ink-muted">
                                                        {t("finance.monthEnd.recordedBy")}
                                                        {" : "}
                                                        {p.recorded_by ?? "—"}
                                                        {p.recorded_at ? ` · ${formatDateTime(p.recorded_at)}` : ""}
                                                    </p>
                                                    {p.status !== "posted" && (
                                                        <p className="text-xs text-ink-muted">
                                                            {t("finance.monthEnd.reversedBy")}
                                                            {" : "}
                                                            {p.reversed_by ?? "—"}
                                                            {p.reversed_at ? ` · ${formatDateTime(p.reversed_at)}` : ""}
                                                            {p.reversal_reason ? ` · ${p.reversal_reason}` : ""}
                                                        </p>
                                                    )}
                                                </div>
                                                <div className="text-end">
                                                    <p className="font-semibold">
                                                        {formatMoney(
                                                            p.amount,
                                                            detail.currency_code,
                                                        )}
                                                    </p>
                                                    <Status
                                                        value={p.status}
                                                        label={
                                                            p.status ===
                                                            "posted"
                                                                ? t(
                                                                      "status.posted",
                                                                  )
                                                                : t(
                                                                      "status.reversed",
                                                                  )
                                                        }
                                                    />
                                                </div>
                                            </div>
                                            {can.pay &&
                                                p.status === "posted" && (
                                                    <Button
                                                        className="mt-2"
                                                        size="sm"
                                                        variant="danger"
                                                        onClick={() => {
                                                            setReversing(p);
                                                            reverseForm.setData(
                                                                "reason",
                                                                "",
                                                            );
                                                        }}
                                                    >
                                                        {t(
                                                            "finance.monthEnd.reverse",
                                                        )}
                                                    </Button>
                                                )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </section>
                        <section>
                            <h3 className="mb-3 text-sm font-semibold">
                                {t("finance.monthEnd.instruments")}
                            </h3>
                            {detail.instruments.length === 0 ? (
                                <p className="text-sm text-ink-muted">
                                    {t("finance.monthEnd.noInstrument")}
                                </p>
                            ) : (
                                <div className="space-y-2">
                                    {detail.instruments.map((i) => (
                                        <div
                                            key={i.id}
                                            className="rounded-field border border-line p-3"
                                        >
                                            <div className="flex justify-between gap-3">
                                                <div>
                                                    <p className="font-medium">
                                                        {i.number} ·{" "}
                                                        {i.external_reference}
                                                    </p>
                                                    <p className="text-xs text-ink-muted">
                                                        {i.type === "cheque"
                                                            ? t(
                                                                  "finance.monthEnd.cheque",
                                                              )
                                                            : t(
                                                                  "finance.monthEnd.draftInstrument",
                                                              )}{" "}
                                                        ·{" "}
                                                        {t(
                                                            "finance.monthEnd.dueDate",
                                                        ).toLowerCase()}{" "}
                                                        {formatDate(
                                                            i.maturity_date,
                                                        )}
                                                    </p>
                                                </div>
                                                <div className="text-end">
                                                    <p className="font-semibold">
                                                        {formatMoney(
                                                            i.amount,
                                                            detail.currency_code,
                                                        )}
                                                    </p>
                                                    <Status
                                                        value={i.status}
                                                        label={i.status_label}
                                                    />
                                                </div>
                                            </div>
                                            <div className="mt-2 flex gap-2">
                                                {can.manage &&
                                                    i.state === "issued" && (
                                                        <Button
                                                            size="sm"
                                                            variant="secondary"
                                                            onClick={() =>
                                                                router.post(
                                                                    `/finance/situation-fin-de-mois/instruments/${i.id}/present`,
                                                                    {},
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                )
                                                            }
                                                        >
                                                            {t(
                                                                "finance.monthEnd.present",
                                                            )}
                                                        </Button>
                                                    )}
                                                {can.pay &&
                                                    [
                                                        "issued",
                                                        "presented",
                                                    ].includes(i.state) && (
                                                        <input
                                                            type="date"
                                                            aria-label={t("finance.monthEnd.clearedOn")}
                                                            title={t("finance.monthEnd.clearedOn")}
                                                            className="control-input h-8 w-36 text-xs"
                                                            max={businessToday}
                                                            value={clearedOn[i.id] ?? businessToday}
                                                            onChange={(event) => setClearedOn((current) => ({ ...current, [i.id]: event.target.value }))}
                                                        />
                                                    )}
                                                {can.pay &&
                                                    [
                                                        "issued",
                                                        "presented",
                                                    ].includes(i.state) && (
                                                        <Button
                                                            size="sm"
                                                            onClick={() =>
                                                                void submitProtected({
                                                                    method: "post",
                                                                    url: `/finance/situation-fin-de-mois/instruments/${i.id}/clear`,
                                                                    data: { cleared_on: clearedOn[i.id] ?? businessToday },
                                                                    preserveScroll: true,
                                                                })
                                                            }
                                                        >
                                                            {t(
                                                                "finance.monthEnd.clearInstrument",
                                                            )}
                                                        </Button>
                                                    )}
                                                {can.manage &&
                                                    [
                                                        "issued",
                                                        "presented",
                                                    ].includes(i.state) && (
                                                        <Button
                                                            size="sm"
                                                            variant="danger"
                                                            onClick={() => {
                                                                setCancellingInstrument(
                                                                    i,
                                                                );
                                                                instrumentCancelForm.setData(
                                                                    "reason",
                                                                    "",
                                                                );
                                                            }}
                                                        >
                                                            {t("common.cancel")}
                                                        </Button>
                                                    )}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </section>
                        <div className="flex flex-wrap gap-2">
                            {detail.locked_by_invoice && (
                                <div
                                    role="status"
                                    className="w-full rounded-card border border-line bg-raised px-4 py-3 text-sm"
                                >
                                    <p className="font-semibold text-ink">
                                        <span aria-hidden="true">🔒 </span>
                                        {t("supplierInvoice.lock.title")}
                                    </p>
                                    <p className="mt-1 text-ink-muted">
                                        {t("supplierInvoice.lock.body")}
                                    </p>
                                    {detail.supplier_invoice && (
                                        <ButtonLink
                                            href={`/finance/factures-fournisseurs/${detail.supplier_invoice.id}`}
                                            variant="secondary"
                                            size="sm"
                                            className="mt-2"
                                        >
                                            {t("supplierInvoice.lock.open").replace(
                                                "{number}",
                                                detail.supplier_invoice.internal_number,
                                            )}
                                        </ButtonLink>
                                    )}
                                </div>
                            )}
                            {detail.supplier_installment_plan_id && (
                                <div
                                    role="status"
                                    className="w-full rounded-card border border-line bg-raised px-4 py-3 text-sm"
                                >
                                    <p className="font-semibold text-ink">
                                        <span aria-hidden="true">🔒 </span>
                                        {t(detail.locked_by_plan ? "finance.obligation.planLock.frozenTitle" : "finance.obligation.planLock.title")}
                                    </p>
                                    <p className="mt-1 text-ink-muted">
                                        {t(detail.locked_by_plan ? "finance.obligation.planLock.frozenBody" : "finance.obligation.planLock.body")}
                                    </p>
                                    <ButtonLink
                                        href={`/finance/situation-fin-de-mois/echeanciers-fournisseurs/${detail.supplier_installment_plan_id}`}
                                        variant="secondary"
                                        size="sm"
                                        className="mt-2"
                                    >
                                        {t("finance.obligation.planLock.open")}
                                    </ButtonLink>
                                </div>
                            )}
                            {can.manage && !detail.cancelled_at && (
                                <Button
                                    variant="secondary"
                                    disabled={detail.locked_by_invoice || !!detail.supplier_installment_plan_id}
                                    title={detail.locked_by_invoice ? t("supplierInvoice.lock.body") : planLockText(detail)}
                                    onClick={() => {
                                        setDetail(null);
                                        openEdit(detail);
                                    }}
                                >
                                    {(detail.locked_by_invoice || detail.supplier_installment_plan_id) && <span aria-hidden="true">🔒</span>}
                                    {t("common.edit")}
                                </Button>
                            )}
                            {/* D-B8: instrument entry is available in every finance profile to those the server allows. */}
                            {can.manage &&
                                !["paid", "cancelled"].includes(
                                    detail.status,
                                ) &&
                                Number(
                                    subtractExact(
                                        detail.remaining_amount,
                                        detail.committed_amount,
                                    ),
                                ) > 0 && (
                                    <Button
                                        variant="secondary"
                                        onClick={() => {
                                            setDetail(null);
                                            openInstrument(detail);
                                        }}
                                    >
                                        {t("finance.monthEnd.schedulePayment")}
                                    </Button>
                                )}
                            {can.pay &&
                                !["paid", "cancelled"].includes(
                                    detail.status,
                                ) &&
                                Number(
                                    subtractExact(
                                        detail.remaining_amount,
                                        detail.committed_amount,
                                    ),
                                ) > 0 && (
                                    <Button
                                        onClick={() => {
                                            setDetail(null);
                                            openPayment(detail);
                                        }}
                                    >
                                        {t("orders.show.recordPayment")}
                                    </Button>
                                )}
                            {can.manage &&
                                !detail.cancelled_at &&
                                Number(detail.paid_amount) === 0 && (
                                    <Button
                                        variant="danger"
                                        disabled={detail.locked_by_invoice || !!detail.supplier_installment_plan_id}
                                        title={detail.locked_by_invoice ? t("supplierInvoice.lock.body") : planLockText(detail)}
                                        onClick={() => {
                                            setCancelling(detail);
                                            cancelForm.setData("reason", "");
                                        }}
                                    >
                                        {(detail.locked_by_invoice || detail.supplier_installment_plan_id) && <span aria-hidden="true">🔒</span>}
                                        {t("finance.monthEnd.cancelObligation")}
                                    </Button>
                                )}
                        </div>
                    </div>
                )}
            </Sheet>

            <Sheet
                open={!!paying}
                onClose={() => setPaying(null)}
                title={t("orders.show.recordPayment")}
                description={
                    paying
                        ? `${paying.number} · ${t("orders.show.remaining")} ${formatMoney(paying.remaining_amount, paying.currency_code)}`
                        : undefined
                }
                widthClassName="max-w-xl"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="secondary"
                            onClick={() => setPaying(null)}
                        >
                            {t("common.cancel")}
                        </Button>
                        <Button
                            form="payment-form"
                            type="submit"
                            loading={protectedProcessing === "payment"}
                            disabled={!!paymentSummary?.problem || paymentForm.data.payment_method === ""}
                        >
                            Comptabiliser
                        </Button>
                    </div>
                }
            >
                <form
                    id="payment-form"
                    onSubmit={submitPayment}
                    className="grid gap-4 p-5"
                >
                    <Select
                        label={t("finance.monthEnd.financialAccount")}
                        value={paymentForm.data.financial_account_id}
                        onChange={(v) =>
                            paymentForm.setData((data) => ({
                                ...data,
                                financial_account_id: v,
                                payment_method: directMethodFor(v, data.payment_method),
                            }))
                        }
                        error={paymentForm.errors.financial_account_id}
                    >
                        <option value="">{t("finance.monthEnd.select")}</option>
                        {financialAccounts
                            .filter(
                                (a) =>
                                    a.currency_code ===
                                    paymentForm.data.currency_code,
                            )
                            .map((a) => (
                                <option key={a.id} value={a.id}>
                                    {a.name} · {a.code}
                                </option>
                            ))}
                    </Select>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Select
                            label="Mode de paiement"
                            value={paymentForm.data.payment_method}
                            onChange={(v) => {
                                if (paying && isInstrumentMethod(v)) {
                                    setPaying(null);
                                    openInstrument(paying, v, paymentForm.data.financial_account_id);
                                    return;
                                }
                                paymentForm.setData("payment_method", v);
                            }}
                            error={paymentForm.errors.payment_method}
                        >
                            {paymentForm.data.payment_method === "" && (
                                <option value="">{t("finance.monthEnd.select")}</option>
                            )}
                            {paymentMethods
                                .filter((m) =>
                                    isInstrumentMethod(m.value)
                                        ? can.manage
                                        : directMethodsFor(paymentForm.data.financial_account_id).includes(m.value),
                                )
                                .map((m) => (
                                    <option key={m.value} value={m.value}>
                                        {m.label}
                                    </option>
                                ))}
                        </Select>
                        <Field
                            label={t("finance.monthEnd.paymentDate")}
                            type="date"
                            max={businessToday}
                            value={paymentForm.data.payment_date}
                            onChange={(v) =>
                                paymentForm.setData("payment_date", v)
                            }
                            error={paymentForm.errors.payment_date}
                        />
                    </div>
                    {paymentForm.data.payment_method === "" && (
                        <p role="alert" className="text-xs text-danger">
                            {t("finance.monthEnd.noDirectMethod")}
                        </p>
                    )}
                    <Field
                        label={t("common.amount")}
                        type="number"
                        step="0.0001"
                        min="0.0001"
                        value={paymentForm.data.amount}
                        onChange={syncPaymentAmount}
                        error={
                            (paymentSummary?.problem
                                ? t(`payment.amount.error.${paymentSummary.problem}`)
                                : undefined) ||
                            paymentForm.errors.amount ||
                            paymentForm.errors.allocations ||
                            paymentForm.errors.supplier_id ||
                            paymentForm.errors.store_id
                        }
                    />
                    {paymentSummary && paying && (
                        <dl
                            className="grid gap-1 rounded-lg border border-line p-3 text-sm"
                            data-testid="payment-summary"
                            aria-live="polite"
                        >
                            {(
                                [
                                    ["payment.amount.initial", paymentSummary.planned],
                                    ["payment.amount.paid", paymentSummary.paid],
                                    ["payment.amount.remaining", paymentSummary.available],
                                    ["payment.amount.toPost", paymentSummary.amount ?? "0.0000"],
                                ] as const
                            ).map(([key, value]) => (
                                <div key={key} className="flex justify-between gap-3">
                                    <dt className="text-ink-muted">{t(key)}</dt>
                                    <dd className="tabular-nums">{formatMoney(value, paying.currency_code)}</dd>
                                </div>
                            ))}
                            <div className="flex justify-between gap-3 border-t border-line pt-1 font-semibold">
                                <dt>{t("payment.amount.after")}</dt>
                                <dd
                                    className={`tabular-nums ${paymentSummary.problem === "exceeds" ? "text-danger" : ""}`}
                                >
                                    {paymentSummary.after === null
                                        ? "—"
                                        : formatMoney(paymentSummary.after, paying.currency_code)}
                                </dd>
                            </div>
                        </dl>
                    )}
                    <Field
                        label={t("common.reference")}
                        value={paymentForm.data.reference}
                        onChange={(v) => paymentForm.setData("reference", v)}
                        error={paymentForm.errors.reference}
                    />
                    <TextArea
                        label={t("common.notes")}
                        value={paymentForm.data.notes}
                        onChange={(v) => paymentForm.setData("notes", v)}
                        error={paymentForm.errors.notes}
                    />
                    <p className="rounded-field bg-sage px-3 py-2 text-xs text-ink-muted">
                        {t("finance.monthEnd.outgoingPaymentHelp")}
                    </p>
                </form>
            </Sheet>

            <ReasonSheet
                title={t("finance.monthEnd.cancelObligation")}
                open={!!cancelling}
                onClose={() => setCancelling(null)}
                form={cancelForm}
                onSubmit={(e: FormEvent) => {
                    e.preventDefault();
                    if (!cancelling) return;
                    cancelForm.post(
                        `/finance/situation-fin-de-mois/obligations/${cancelling.id}/cancel`,
                        {
                            preserveScroll: true,
                            onSuccess: () => {
                                setCancelling(null);
                                setDetail(null);
                            },
                        },
                    );
                }}
            />
            <ReasonSheet
                title={t("finance.monthEnd.reversePayment")}
                open={!!reversing}
                onClose={() => setReversing(null)}
                form={{ ...reverseForm, processing: protectedProcessing === "reverse" }}
                onSubmit={(e: FormEvent) => {
                    e.preventDefault();
                    if (!reversing) return;
                    reverseForm.clearErrors();
                    void submitProtected({
                        method: "post", url: `/finance/situation-fin-de-mois/outgoing-payments/${reversing.payment_id}/reverse`,
                        data: reverseForm.data, preserveScroll: true, onStart: () => setProtectedProcessing("reverse"),
                        onSuccess: () => { setReversing(null); setDetail(null); },
                        onError: (errors) => reverseForm.setError(errors), onFinish: () => setProtectedProcessing(null),
                    });
                }}
            />
            <Sheet
                open={!!instrumentFor}
                onClose={() => setInstrumentFor(null)}
                title={t("finance.monthEnd.schedulePayment")}
                description={t("finance.monthEnd.instrumentHelp")}
                widthClassName="max-w-xl"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="secondary"
                            onClick={() => setInstrumentFor(null)}
                        >
                            {t("common.cancel")}
                        </Button>
                        <Button
                            form="instrument-form"
                            type="submit"
                            loading={instrumentForm.processing}
                        >
                            Programmer
                        </Button>
                    </div>
                }
            >
                <form
                    id="instrument-form"
                    className="grid gap-4 p-5"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!instrumentFor) return;
                        instrumentForm.post(
                            `/finance/situation-fin-de-mois/obligations/${instrumentFor.id}/instruments`,
                            {
                                preserveScroll: true,
                                onSuccess: () => setInstrumentFor(null),
                            },
                        );
                    }}
                >
                    <Select
                        label={t("finance.monthEnd.type")}
                        value={instrumentForm.data.type}
                        onChange={(v) =>
                            instrumentForm.setData((data) => ({
                                ...data,
                                type: v,
                                financial_account_id: instrumentAccountId(data.financial_account_id, v),
                            }))
                        }
                    >
                        <option value="cheque">
                            {t("finance.monthEnd.cheque")}
                        </option>
                        <option value="traite">
                            {t("finance.monthEnd.draftInstrument")}
                        </option>
                    </Select>
                    <Field
                        label={t("finance.monthEnd.numberReference")}
                        value={instrumentForm.data.external_reference}
                        onChange={(v) =>
                            instrumentForm.setData("external_reference", v)
                        }
                        error={instrumentForm.errors.external_reference}
                    />
                    <Field
                        label={t("common.amount")}
                        type="number"
                        step="0.0001"
                        min="0.0001"
                        value={instrumentForm.data.amount}
                        onChange={(v) => instrumentForm.setData("amount", v)}
                        error={instrumentForm.errors.amount}
                    />
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            label={t("finance.monthEnd.issueDate")}
                            type="date"
                            value={instrumentForm.data.issue_date}
                            onChange={(v) =>
                                instrumentForm.setData("issue_date", v)
                            }
                        />
                        <Field
                            label={t("finance.monthEnd.dueDate")}
                            type="date"
                            value={instrumentForm.data.maturity_date}
                            onChange={(v) =>
                                instrumentForm.setData("maturity_date", v)
                            }
                            error={instrumentForm.errors.maturity_date}
                        />
                    </div>
                    <Select
                        label={t("finance.monthEnd.financialAccount")}
                        value={instrumentForm.data.financial_account_id}
                        onChange={(v) =>
                            instrumentForm.setData("financial_account_id", v)
                        }
                        error={instrumentForm.errors.financial_account_id}
                    >
                        <option value="">{t("finance.monthEnd.select")}</option>
                        {financialAccounts
                            .filter(
                                (a) =>
                                    a.currency_code ===
                                        instrumentFor?.currency_code &&
                                    accountAccepts(a, instrumentForm.data.type),
                            )
                            .map((a) => (
                                <option key={a.id} value={a.id}>
                                    {a.name}
                                </option>
                            ))}
                    </Select>
                    {!financialAccounts.some(
                        (a) =>
                            a.currency_code === instrumentFor?.currency_code &&
                            accountAccepts(a, instrumentForm.data.type),
                    ) && (
                        <p role="alert" className="text-xs text-danger">
                            {t(instrumentForm.data.type === "traite" ? "finance.monthEnd.noAccountTraite" : "uat3.inst.noAccountCheque")}
                        </p>
                    )}
                    <TextArea
                        label={t("common.notes")}
                        value={instrumentForm.data.notes}
                        onChange={(v) => instrumentForm.setData("notes", v)}
                    />
                </form>
            </Sheet>
            <ReasonSheet
                title={t("finance.monthEnd.cancelInstrument")}
                open={!!cancellingInstrument}
                onClose={() => setCancellingInstrument(null)}
                form={{ ...instrumentCancelForm, processing: protectedProcessing === "instrument-cancel" }}
                onSubmit={(e: FormEvent) => {
                    e.preventDefault();
                    if (!cancellingInstrument) return;
                    instrumentCancelForm.clearErrors();
                    void submitProtected({
                        method: "post", url: `/finance/situation-fin-de-mois/instruments/${cancellingInstrument.id}/cancel`,
                        data: instrumentCancelForm.data, preserveScroll: true, onStart: () => setProtectedProcessing("instrument-cancel"),
                        onSuccess: () => { setCancellingInstrument(null); setDetail(null); },
                        onError: (errors) => instrumentCancelForm.setError(errors), onFinish: () => setProtectedProcessing(null),
                    });
                }}
            />
            <Sheet
                open={expectedCreating || !!expectedEditing}
                onClose={() => {
                    setExpectedCreating(false);
                    setExpectedEditing(null);
                }}
                title={
                    expectedEditing
                        ? t("finance.monthEnd.editExpectedCollection")
                        : t("finance.monthEnd.planCollection")
                }
                description={t("finance.monthEnd.expectedHelp")}
                widthClassName="max-w-xl"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="secondary"
                            onClick={() => {
                                setExpectedCreating(false);
                                setExpectedEditing(null);
                            }}
                        >
                            {t("common.cancel")}
                        </Button>
                        <Button
                            form="expected-form"
                            type="submit"
                            loading={expectedForm.processing}
                        >
                            {t("common.save")}
                        </Button>
                    </div>
                }
            >
                <form
                    id="expected-form"
                    className="grid gap-4 p-5"
                    onSubmit={(e) => {
                        e.preventDefault();
                        const options = {
                            preserveScroll: true,
                            onSuccess: () => {
                                setExpectedCreating(false);
                                setExpectedEditing(null);
                            },
                        };
                        expectedEditing
                            ? expectedForm.patch(
                                  `/finance/situation-fin-de-mois/expected-collections/${expectedEditing.id}`,
                                  options,
                              )
                            : expectedForm.post(
                                  "/finance/situation-fin-de-mois/expected-collections",
                                  options,
                              );
                    }}
                >
                    <Select
                        label={t("finance.monthEnd.orderReceivable")}
                        value={expectedForm.data.sales_order_id}
                        onChange={(v) => {
                            expectedForm.setData("sales_order_id", v);
                            const order = props.receivableOrders.find(
                                (o) => String(o.id) === v,
                            );
                            if (order)
                                expectedForm.setData(
                                    "expected_amount",
                                    formatEditableNumber(order.outstanding),
                                );
                        }}
                        error={expectedForm.errors.sales_order_id}
                    >
                        <option value="">{t("finance.monthEnd.select")}</option>
                        {props.receivableOrders.map((order) => (
                            <option key={order.id} value={order.id}>
                                {order.number} · {order.customer} · reste{" "}
                                {formatMoney(
                                    order.outstanding,
                                    order.currency_code,
                                )}
                            </option>
                        ))}
                    </Select>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            label={t("finance.monthEnd.expectedDate")}
                            type="date"
                            value={expectedForm.data.expected_date}
                            onChange={(v) =>
                                expectedForm.setData("expected_date", v)
                            }
                            error={expectedForm.errors.expected_date}
                        />
                        <Field
                            label={t("finance.monthEnd.expectedAmount")}
                            type="number"
                            min="0.0001"
                            step="0.0001"
                            value={expectedForm.data.expected_amount}
                            onChange={(v) =>
                                expectedForm.setData("expected_amount", v)
                            }
                            error={expectedForm.errors.expected_amount}
                        />
                    </div>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <Field
                            label={t("finance.monthEnd.label")}
                            value={expectedForm.data.label}
                            onChange={(v) => expectedForm.setData("label", v)}
                        />
                        <Field
                            label={t("common.reference")}
                            value={expectedForm.data.reference}
                            onChange={(v) =>
                                expectedForm.setData("reference", v)
                            }
                        />
                    </div>
                    <TextArea
                        label={t("common.notes")}
                        value={expectedForm.data.notes}
                        onChange={(v) => expectedForm.setData("notes", v)}
                    />
                </form>
            </Sheet>
            <ReasonSheet
                title={t("finance.monthEnd.cancelExpected")}
                open={!!expectedCancelling}
                onClose={() => setExpectedCancelling(null)}
                form={expectedCancelForm}
                onSubmit={(e: FormEvent) => {
                    e.preventDefault();
                    if (!expectedCancelling) return;
                    expectedCancelForm.post(
                        `/finance/situation-fin-de-mois/expected-collections/${expectedCancelling.id}/cancel`,
                        {
                            preserveScroll: true,
                            onSuccess: () => setExpectedCancelling(null),
                        },
                    );
                }}
            />
            <Sheet
                open={!!expectedMatching}
                onClose={() => setExpectedMatching(null)}
                title={t("finance.monthEnd.matchCollection")}
                description={t("finance.monthEnd.matchHelp")}
                widthClassName="max-w-lg"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="secondary"
                            onClick={() => setExpectedMatching(null)}
                        >
                            {t("common.cancel")}
                        </Button>
                        <Button
                            form="match-form"
                            type="submit"
                            loading={matchForm.processing}
                        >
                            {t("finance.monthEnd.match")}
                        </Button>
                    </div>
                }
            >
                <form
                    id="match-form"
                    className="grid gap-4 p-5"
                    onSubmit={(e) => {
                        e.preventDefault();
                        if (!expectedMatching) return;
                        matchForm.post(
                            `/finance/situation-fin-de-mois/expected-collections/${expectedMatching.id}/match`,
                            {
                                preserveScroll: true,
                                onSuccess: () => setExpectedMatching(null),
                            },
                        );
                    }}
                >
                    <Select
                        label={t("finance.monthEnd.receivedPayment")}
                        value={matchForm.data.payment_allocation_id}
                        onChange={(v) => {
                            matchForm.setData("payment_allocation_id", v);
                            const option =
                                props.collectionAllocationOptions.find(
                                    (x) => String(x.id) === v,
                                );
                            if (option && expectedMatching)
                                matchForm.setData(
                                    "amount",
                                    formatEditableNumber(
                                        Number(option.available) <
                                            Number(expectedMatching.remaining)
                                            ? option.available
                                            : expectedMatching.remaining,
                                    ),
                                );
                        }}
                        error={matchForm.errors.payment_allocation_id}
                    >
                        <option value="">{t("finance.monthEnd.select")}</option>
                        {props.collectionAllocationOptions
                            .filter(
                                (x) =>
                                    x.sales_order_id ===
                                    expectedMatching?.sales_order_id,
                            )
                            .map((x) => (
                                <option key={x.id} value={x.id}>
                                    {x.number} · {formatDate(x.date)} ·
                                    disponible{" "}
                                    {formatMoney(x.available, expectedMatching?.currency_code)}
                                </option>
                            ))}
                    </Select>
                    <Field
                        label={t("finance.monthEnd.matchedAmount")}
                        type="number"
                        min="0.0001"
                        step="0.0001"
                        value={matchForm.data.amount}
                        onChange={(v) => matchForm.setData("amount", v)}
                        error={matchForm.errors.amount}
                    />
                </form>
            </Sheet>
            <Sheet
                open={closingMonth}
                onClose={() => setClosingMonth(false)}
                title={`${t("finance.monthEnd.close")} ${props.periodLabel}`}
                description={t("finance.monthEnd.closeHelp")}
                widthClassName="max-w-lg"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="secondary"
                            onClick={() => setClosingMonth(false)}
                        >
                            {t("common.cancel")}
                        </Button>
                        <Button
                            form="close-month-form"
                            type="submit"
                            loading={protectedProcessing === "close"}
                        >
                            {t("finance.monthEnd.close")}
                        </Button>
                    </div>
                }
            >
                <form
                    id="close-month-form"
                    className="grid gap-4 p-5"
                    onSubmit={(e) => {
                        e.preventDefault();
                        closeForm.clearErrors();
                        void submitProtected({
                            method: "post", url: "/finance/situation-fin-de-mois/close", data: closeForm.data,
                            preserveScroll: true, onStart: () => setProtectedProcessing("close"),
                            onSuccess: () => setClosingMonth(false), onError: (errors) => closeForm.setError(errors),
                            onFinish: () => setProtectedProcessing(null),
                        });
                    }}
                >
                    <TextArea
                        label="Note (facultative)"
                        value={closeForm.data.note}
                        onChange={(v) => closeForm.setData("note", v)}
                        error={closeForm.errors.note}
                    />
                    {props.monthReview.warnings.length > 0 && (
                        <label className="flex items-start gap-2 rounded-field bg-warning-soft p-3 text-sm text-warning">
                            <input
                                type="checkbox"
                                className="mt-1"
                                checked={closeForm.data.acknowledge_warnings}
                                onChange={(e) =>
                                    closeForm.setData(
                                        "acknowledge_warnings",
                                        e.target.checked,
                                    )
                                }
                            />
                            <span>
                                J’ai pris connaissance des avertissements et je
                                {t("finance.monthEnd.acknowledgeWarnings")}
                            </span>
                        </label>
                    )}
                    {closeForm.errors.acknowledge_warnings && (
                        <p className="text-xs text-danger">
                            {closeForm.errors.acknowledge_warnings}
                        </p>
                    )}
                    <p className="text-xs text-ink-muted">
                        {t("finance.monthEnd.closeSummaryHelp")}
                    </p>
                </form>
            </Sheet>
            <Sheet
                open={reopeningMonth}
                onClose={() => setReopeningMonth(false)}
                title={`${t("finance.monthEnd.reopen")} ${props.periodLabel}`}
                description={t("finance.monthEnd.reopenHelp")}
                widthClassName="max-w-lg"
                footer={
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="secondary"
                            onClick={() => setReopeningMonth(false)}
                        >
                            {t("common.cancel")}
                        </Button>
                        <Button
                            form="reopen-month-form"
                            type="submit"
                            loading={protectedProcessing === "reopen"}
                        >
                            {t("finance.monthEnd.reopen")}
                        </Button>
                    </div>
                }
            >
                <form
                    id="reopen-month-form"
                    className="p-5"
                    onSubmit={(e) => {
                        e.preventDefault();
                        reopenForm.clearErrors();
                        void submitProtected({
                            method: "post", url: "/finance/situation-fin-de-mois/reopen", data: reopenForm.data,
                            preserveScroll: true, onStart: () => setProtectedProcessing("reopen"),
                            onSuccess: () => setReopeningMonth(false), onError: (errors) => reopenForm.setError(errors),
                            onFinish: () => setProtectedProcessing(null),
                        });
                    }}
                >
                    <TextArea
                        label={t("finance.monthEnd.reasonRequired")}
                        value={reopenForm.data.reason}
                        onChange={(v) => reopenForm.setData("reason", v)}
                        error={reopenForm.errors.reason}
                    />
                </form>
            </Sheet>
        </ApplicationShell>
    );
}

function Metric({
    label,
    value,
    hint,
    strong,
    tone = "default",
}: {
    label: string;
    value: string;
    hint?: string;
    strong?: boolean;
    tone?: "default" | "danger";
}) {
    return (
        <div
            className={tone === "danger" ? "rounded-card border border-danger/25 bg-danger-soft p-4" : "surface-card p-4"}
        >
            <p className="text-[13px] font-medium text-ink-muted">{label}</p>
            <p
                className={`metric-value mt-1.5 text-xl text-ink ${strong ? "font-bold" : "font-semibold"}`}
            >
                <bdi>{value}</bdi>
            </p>
            {hint && <p className="mt-1 text-xs text-ink-muted">{hint}</p>}
        </div>
    );
}
function Status({ value, label }: { value: string; label: string }) {
    const variant: StatusVariant =
        value === "paid" || value === "posted"
            ? "success"
            : value === "overdue" || value === "reversed"
              ? "danger"
              : value === "partial"
                ? "warning"
                : "neutral";
    return <Badge variant={variant}>{label}</Badge>;
}
function ReviewStatus({ status }: { status: MonthReview["status"] }) {
    const { t } = useI18n();
    const label = {
        open: t("finance.monthEnd.reviewOpen"),
        reviewed: t("finance.monthEnd.reviewed"),
        closed: t("finance.monthEnd.reviewClosed"),
    }[status];
    const tone =
        status === "closed"
            ? "bg-success-soft text-success"
            : status === "reviewed"
              ? "bg-sage text-primary"
              : "bg-raised text-ink-muted";
    return (
        <span
            className={`inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ${tone}`}
        >
            {label}
        </span>
    );
}
function Label({ children }: { children: ReactNode }) {
    return (
        <span className="mb-1.5 block text-[13px] font-medium text-ink">
            {children}
        </span>
    );
}
function Field({
    label,
    value,
    onChange,
    error,
    ...rest
}: {
    label: string;
    value: string;
    onChange: (v: string) => void;
    error?: string;
} & Omit<InputHTMLAttributes<HTMLInputElement>, "value" | "onChange">) {
    if (rest.type === "date") {
        return (
            <label className="block">
                <Label>{label}</Label>
                <DatePicker
                    aria-label={label}
                    value={value}
                    onChange={onChange}
                    required={rest.required}
                    disabled={rest.disabled}
                    invalid={Boolean(error)}
                    min={typeof rest.min === "string" ? rest.min : undefined}
                    max={typeof rest.max === "string" ? rest.max : undefined}
                />
                {error && <p className="mt-1 text-xs text-danger">{error}</p>}
            </label>
        );
    }
    return (
        <label className="block">
            <Label>{label}</Label>
            <input
                {...rest}
                value={value}
                onChange={(e) => onChange(e.target.value)}
                className={inputClass}
            />
            {error && <p className="mt-1 text-xs text-danger">{error}</p>}
        </label>
    );
}
function Select({
    label,
    value,
    onChange,
    error,
    children,
}: {
    label: string;
    value: string;
    onChange: (v: string) => void;
    error?: string;
    children: ReactNode;
}) {
    return (
        <label className="block">
            <Label>{label}</Label>
            <select
                value={value}
                onChange={(e) => onChange(e.target.value)}
                className={selectClass}
            >
                {children}
            </select>
            {error && <p className="mt-1 text-xs text-danger">{error}</p>}
        </label>
    );
}
function TextArea({
    label,
    value,
    onChange,
    error,
}: {
    label: string;
    value: string;
    onChange: (v: string) => void;
    error?: string;
}) {
    return (
        <label className="block">
            <Label>{label}</Label>
            <textarea
                value={value}
                onChange={(e) => onChange(e.target.value)}
                className={textareaClass}
            />
            {error && <p className="mt-1 text-xs text-danger">{error}</p>}
        </label>
    );
}

function ObligationForm({
    form,
    stores,
    suppliers,
    accounts,
    categories,
    methods,
    onSubmit,
}: any) {
    const { t } = useI18n();

    return (
        <form
            id="obligation-form"
            onSubmit={onSubmit}
            className="grid gap-4 p-5"
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <Select
                    label={t("finance.monthEnd.type")}
                    value={form.data.category}
                    onChange={(v) => form.setData("category", v)}
                    error={form.errors.category}
                >
                    {categories.map((o: Option) => (
                        <option key={o.value} value={o.value}>
                            {o.label}
                        </option>
                    ))}
                </Select>
                <Field
                    label={t("finance.monthEnd.label")}
                    value={form.data.label}
                    onChange={(v) => form.setData("label", v)}
                    error={form.errors.label}
                />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <Select
                    label={t("finance.monthEnd.optionalStore")}
                    value={form.data.store_id}
                    onChange={(v) => form.setData("store_id", v)}
                    error={form.errors.store_id}
                >
                    <option value="">
                        {t("finance.monthEnd.wholeOrganization")}
                    </option>
                    {stores.map((s: Entity) => (
                        <option key={s.id} value={s.id}>
                            {s.name} · {s.code}
                        </option>
                    ))}
                </Select>
                <Select
                    label={t("finance.monthEnd.optionalSupplier")}
                    value={form.data.supplier_id}
                    onChange={(v) => form.setData("supplier_id", v)}
                    error={form.errors.supplier_id}
                >
                    <option value="">{t("finance.monthEnd.none")}</option>
                    {suppliers.map((s: Entity) => (
                        <option key={s.id} value={s.id}>
                            {s.name}
                        </option>
                    ))}
                </Select>
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <Field
                    label={t("finance.monthEnd.freeBeneficiary")}
                    value={form.data.beneficiary_name}
                    onChange={(v) => form.setData("beneficiary_name", v)}
                    error={form.errors.beneficiary_name}
                />
                <Field
                    label={t("common.reference")}
                    value={form.data.reference}
                    onChange={(v) => form.setData("reference", v)}
                    error={form.errors.reference}
                />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <Field
                    label={t("finance.monthEnd.dueDate")}
                    type="date"
                    value={form.data.due_date}
                    onChange={(v) => form.setData("due_date", v)}
                    error={form.errors.due_date}
                />
                <Field
                    label={t("finance.monthEnd.plannedAmount")}
                    type="number"
                    min="0.0001"
                    step="0.0001"
                    value={form.data.planned_amount}
                    onChange={(v) => form.setData("planned_amount", v)}
                    error={form.errors.planned_amount}
                />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <Select
                    label={t("finance.monthEnd.optionalMethod")}
                    value={form.data.planned_payment_method}
                    onChange={(v) => form.setData("planned_payment_method", v)}
                    error={form.errors.planned_payment_method}
                >
                    <option value="">{t("finance.monthEnd.undefined")}</option>
                    {methods.map((m: Option) => (
                        <option key={m.value} value={m.value}>
                            {m.label}
                        </option>
                    ))}
                </Select>
                <Select
                    label={t("finance.monthEnd.optionalPreferredAccount")}
                    value={form.data.preferred_financial_account_id}
                    onChange={(v) =>
                        form.setData("preferred_financial_account_id", v)
                    }
                    error={form.errors.preferred_financial_account_id}
                >
                    <option value="">{t("finance.monthEnd.undefined")}</option>
                    {accounts.map((a: Entity) => (
                        <option key={a.id} value={a.id}>
                            {a.name} · {a.code}
                        </option>
                    ))}
                </Select>
            </div>
            <TextArea
                label={t("common.notes")}
                value={form.data.notes}
                onChange={(v) => form.setData("notes", v)}
                error={form.errors.notes}
            />
        </form>
    );
}
function Detail({ row }: { row: Obligation }) {
    const { t } = useI18n();
    const lines = useMemo(
        () => [
            [t("finance.monthEnd.dueDate"), formatDate(row.due_date)],
            [t("finance.monthEnd.type"), row.category_label],
            [t("finance.monthEnd.beneficiary"), row.beneficiary],
            [t("common.reference"), row.reference ?? "—"],
            [
                t("finance.monthEnd.store"),
                row.store?.name ?? t("finance.monthEnd.wholeOrganization"),
            ],
            [t("finance.monthEnd.createdBy"), row.created_by ?? "—"],
            [
                t("finance.monthEnd.createdOn"),
                row.created_at ? formatDateTime(row.created_at) : "—",
            ],
        ],
        [row, t],
    );
    return (
        <>
            <div className="grid grid-cols-3 gap-3">
                <Metric
                    label={t("finance.monthEnd.planned")}
                    value={formatMoney(row.planned_amount, row.currency_code)}
                />
                <Metric
                    label={t("orders.show.paid")}
                    value={formatMoney(row.paid_amount, row.currency_code)}
                />
                <Metric
                    label={t("finance.monthEnd.remaining")}
                    value={formatMoney(row.remaining_amount, row.currency_code)}
                    strong
                />
            </div>
            <dl className="divide-y divide-line rounded-field border border-line">
                {lines.map(([k, v]) => (
                    <div
                        key={k}
                        className="grid grid-cols-[140px_1fr] gap-3 px-3 py-2 text-sm"
                    >
                        <dt className="text-ink-muted">{k}</dt>
                        <dd className="text-ink">{v}</dd>
                    </div>
                ))}
            </dl>
            {row.notes && (
                <div>
                    <h3 className="text-sm font-semibold">
                        {t("common.notes")}
                    </h3>
                    <p className="mt-1 whitespace-pre-wrap text-sm text-ink-muted">
                        {row.notes}
                    </p>
                </div>
            )}
            {row.cancelled_at && (
                <div className="rounded-field bg-danger-soft p-3 text-sm text-danger">
                    {t("finance.monthEnd.cancelledBy")}{" "}
                    {row.cancelled_by ?? "—"} : {row.cancellation_reason}
                </div>
            )}
        </>
    );
}
function ReasonSheet({ title, open, onClose, form, onSubmit }: any) {
    const { t } = useI18n();
    const reasonMissing = isReasonBlank(form.data.reason);
    // Guards every submit path (button click and Enter key); the server still validates.
    const guardedSubmit = (e: FormEvent) => {
        if (reasonMissing) {
            e.preventDefault();
            return;
        }
        onSubmit(e);
    };
    return (
        <Sheet
            open={open}
            onClose={onClose}
            title={title}
            description={t("finance.monthEnd.historyPreserved")}
            footer={
                <div className="flex justify-end gap-2">
                    <Button variant="secondary" onClick={onClose}>
                        {t("common.back")}
                    </Button>
                    <Button
                        form="reason-form"
                        type="submit"
                        variant="danger"
                        loading={form.processing}
                        disabled={reasonMissing || form.processing}
                    >
                        {t("common.confirm")}
                    </Button>
                </div>
            }
        >
            <form id="reason-form" onSubmit={guardedSubmit} className="p-5">
                <TextArea
                    label={t("finance.monthEnd.reasonRequired")}
                    value={form.data.reason}
                    onChange={(v) => form.setData("reason", v)}
                    error={
                        form.errors.reason ||
                        form.errors.obligation ||
                        form.errors.payment
                    }
                />
            </form>
        </Sheet>
    );
}
