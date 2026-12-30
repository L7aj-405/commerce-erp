import SandboxReturnsBadge from "@/components/SandboxReturnsBadge";
import { Button } from "@/components/ui/Button";
import SalesLayout from "@/layouts/SalesLayout";
import { useI18n } from "@/i18n";
import { useBusinessToday } from "@/utils/businessDate";
import { formatMoney, formatQuantity, formatRoundingDifference } from "@/utils/format";
import { Head, Link, router, useForm } from "@inertiajs/react";
import { newOperationId } from '@/utils/uuid';
import { accountsFor, choiceProblems, withMethod } from '@/components/payments/paymentChoice';
import { useState } from "react";
import { exchangeSettlementKey, exchangeStatusKey } from "@/utils/exchanges";

type Props = {
    exchange: any;
    replacementItems: any[];
    settlementSummary: {
        target: string;
        settled: string;
        remaining: string;
        direction: "payment" | "refund" | "zero";
        balance_due: string;
        owed_back: string;
        rounding_difference?: string;
    } | null;
    canClose: boolean;
    payments: any[];
    financialAccounts: any[];
    can: { process: boolean; refund: boolean };
};

export default function ShowExchange({
    exchange,
    replacementItems,
    settlementSummary,
    canClose,
    payments,
    financialAccounts,
    can,
}: Props) {
    const { t } = useI18n();
    const businessToday = useBusinessToday();
    const difference = Number(exchange.difference_amount);
    const paymentForm = useForm({
        client_operation_id: newOperationId(),
        payments: [
            {
                method: "",
                financial_account_id: "",
                amount: settlementSummary?.remaining ?? "",
                payment_date: businessToday,
                reference: `Échange ${exchange.exchange_number}`,
            },
        ],
    });
    const refundForm = useForm({
        client_operation_id: newOperationId(),
        payment_id: "",
        amount: settlementSummary?.remaining ?? "",
        reason: `Échange ${exchange.exchange_number}`,
    });
    const cancelForm = useForm({ reason: "" });
    const [paymentAttempted, setPaymentAttempted] = useState(false);
    const paymentProblems = choiceProblems(paymentForm.data.payments, financialAccounts);
    const recordPayment = () => {
        setPaymentAttempted(true);
        // Checked here for a clear message; the server validates the row again.
        if (paymentProblems.length > 0) return;
        // UAT-FIX-03: every attempt is a new operation; reusing the id made a second partial payment a silent replay.
        paymentForm.post(`/sales/exchanges/${exchange.id}/payments`, {
            preserveScroll: true,
            onSuccess: (page) => {
                const next = (page.props as { settlementSummary?: { remaining?: string } | null }).settlementSummary?.remaining ?? "";
                paymentForm.setData((data) => ({ ...data, client_operation_id: newOperationId(), payments: [{ ...data.payments[0], amount: next }] }));
            },
        });
    };
    const recordRefund = () =>
        refundForm.post(`/sales/exchanges/${exchange.id}/refunds`, {
            preserveScroll: true,
            onSuccess: (page) => {
                const next = (page.props as { settlementSummary?: { remaining?: string } | null }).settlementSummary?.remaining ?? "";
                refundForm.setData((data) => ({ ...data, client_operation_id: newOperationId(), amount: next }));
            },
        });
    const currency = exchange.sales_order.currency_code;

    return (
        <SalesLayout>
            <Head title={exchange.exchange_number} />
            <div className="mx-auto max-w-5xl space-y-6">
                <header>
                    <nav aria-label={t("exchanges.breadcrumb")} className="flex flex-wrap gap-x-4 text-sm text-ink-muted">
                        <Link
                            href={`/sales/orders/${exchange.sales_order_id}`}
                            className="hover:text-ink hover:underline"
                        >
                            ← {t("exchanges.backToOrder")} <bdi>{exchange.sales_order.order_number}</bdi>
                        </Link>
                        <Link href="/sales/exchanges" className="hover:text-ink hover:underline">
                            {t("exchanges.backToRegister")}
                        </Link>
                    </nav>
                    <SandboxReturnsBadge kind="exchange" />
                    <h1 className="mt-1 text-2xl font-semibold">
                        {exchange.exchange_number}
                    </h1>
                    <p className="text-sm text-ink-muted">
                        {t(exchangeStatusKey(exchange.status))} · {t(exchangeSettlementKey(exchange.settlement_status))}
                    </p>
                </header>
                {settlementSummary && <section className="surface-card p-5">
                    <div className="grid gap-4 sm:grid-cols-4">
                        <div>
                            <p className="text-sm text-ink-muted">
                                {t("exchanges.returnedValue")}
                            </p>
                            <p className="text-xl font-semibold">
                                {formatMoney(exchange.returned_total, currency)}
                            </p>
                        </div>
                        <div>
                            <p className="text-sm text-ink-muted">
                                {t("exchanges.newItems")}
                            </p>
                            <p className="text-xl font-semibold">
                                {formatMoney(
                                    exchange.new_items_total,
                                    currency,
                                )}
                            </p>
                        </div>
                        <div>
                            <p className="text-sm text-ink-muted">
                                {exchange.status !== "cancelled" &&
                                difference > 0
                                    ? t("exchanges.differenceDue")
                                    : exchange.status !== "cancelled" &&
                                        difference < 0
                                      ? t("exchanges.toRefund")
                                      : t("exchanges.balance")}
                            </p>
                            <p className="text-xl font-bold text-primary">
                                {formatMoney(
                                    exchange.status === "cancelled"
                                        ? Number(settlementSummary.target)
                                        : Math.abs(difference),
                                    currency,
                                )}
                            </p>
                        </div>
                        <div>
                            <p className="text-sm text-ink-muted">
                                {t("exchanges.remaining")}
                            </p>
                            <p className="text-xl font-bold text-primary">
                                {formatMoney(
                                    settlementSummary.remaining,
                                    currency,
                                )}
                            </p>
                        </div>
                    </div>
                    <p className="mt-3 text-sm text-ink-muted">
                        {t("exchanges.balanceDue")} : <bdi>{formatMoney(settlementSummary.balance_due, currency)}</bdi> ·{" "}
                        {t("exchanges.owedBack")} : <bdi>{formatMoney(settlementSummary.owed_back, currency)}</bdi>
                    </p>
                    {settlementSummary.rounding_difference && Number(settlementSummary.rounding_difference) !== 0 && (
                        <p className="mt-1 text-sm text-ink-muted" title={t("returns.roundingDifferenceHelp")}>
                            {t("returns.roundingDifference")} : <bdi dir="ltr">{formatRoundingDifference(settlementSummary.rounding_difference, currency)}</bdi>
                        </p>
                    )}
                </section>}
                {canClose && (
                    <section className="surface-card space-y-3 p-5">
                        <p className="text-sm text-ink-muted">{t("exchanges.closeHelp")}</p>
                        <Button onClick={() => router.post(`/sales/exchanges/${exchange.id}/close`)}>{t("exchanges.close")}</Button>
                    </section>
                )}
                <div className="grid gap-6 md:grid-cols-2">
                    <section className="surface-card p-5">
                        <h2 className="font-semibold">
                            {t("returns.returnedItems")}
                        </h2>
                        {exchange.customer_return.lines.map((line: any) => (
                            <div
                                key={line.id}
                                className="flex justify-between border-b border-line py-3 text-sm"
                            >
                                <span>
                                    {line.product_name} ×{" "}
                                    {formatQuantity(line.quantity)}
                                </span>
                                {settlementSummary && (
                                    <span>
                                        {formatMoney(line.total_incl_tax, currency)}
                                    </span>
                                )}
                            </div>
                        ))}
                    </section>
                    <section className="surface-card p-5">
                        <h2 className="font-semibold">
                            {t("exchanges.newItems")}
                        </h2>
                        {replacementItems.map((line: any) => (
                            <div
                                key={line.product_variant_id}
                                className="border-b border-line py-3 text-sm"
                            >
                                <p>
                                    {line.product_name}
                                    {line.variant_name
                                        ? ` — ${line.variant_name}`
                                        : ""}{" "}
                                    × {formatQuantity(line.quantity)}
                                </p>
                                <p className="text-xs text-ink-muted">
                                    {line.reference ??
                                        t("products.noReference")}
                                </p>
                            </div>
                        ))}
                    </section>
                </div>
                {can.process &&
                    exchange.status === "awaiting_return_receipt" && (
                        <Button
                            onClick={() =>
                                router.post(
                                    `/sales/exchanges/${exchange.id}/receive`,
                                )
                            }
                        >
                            {t("exchanges.receivePhysical")}
                        </Button>
                    )}
                {can.process && exchange.status === "awaiting_replacement" && (
                    <Button
                        onClick={() =>
                            router.post(
                                `/sales/exchanges/${exchange.id}/fulfill`,
                            )
                        }
                    >
                        {t("exchanges.handOverNew")}
                    </Button>
                )}
                {can.process &&
                    exchange.status === "awaiting_settlement" &&
                    difference > 0 && Number(settlementSummary?.remaining) > 0 && (
                        <section className="surface-card p-5">
                            <h2 className="font-semibold">
                                {t("exchanges.additionalPayment")}
                            </h2>
                            <div className="mt-3 grid gap-3 sm:grid-cols-3">
                                <select
                                    value={paymentForm.data.payments[0].method}
                                    onChange={(e) => paymentForm.setData("payments", [withMethod(paymentForm.data.payments[0], e.target.value, financialAccounts)])}
                                    aria-label={t("payfix.method")}
                                    aria-invalid={paymentAttempted && paymentProblems.some((p) => p.field === "method") ? true : undefined}
                                    className="control-select"
                                >
                                    <option value="">{t("payfix.method")}</option>
                                    <option value="cash">
                                        {t("payments.method.cash")}
                                    </option>
                                    <option value="card">
                                        {t("payments.method.card")}
                                    </option>
                                    <option value="bank_transfer">
                                        {t("payments.method.bank_transfer")}
                                    </option>
                                    <option value="cheque">
                                        {t("payments.method.cheque")}
                                    </option>
                                </select>
                                <select
                                    value={
                                        paymentForm.data.payments[0]
                                            .financial_account_id
                                    }
                                    onChange={(e) =>
                                        paymentForm.setData("payments", [
                                            {
                                                ...paymentForm.data.payments[0],
                                                financial_account_id:
                                                    e.target.value,
                                            },
                                        ])
                                    }
                                    aria-label={t("exchanges.receivingAccount")}
                                    aria-invalid={paymentAttempted && paymentProblems.some((p) => p.field === "account") ? true : undefined}
                                    className="control-select"
                                >
                                    <option value="">
                                        {t("exchanges.receivingAccount")}
                                    </option>
                                    {accountsFor(paymentForm.data.payments[0].method, financialAccounts).map((a) => (
                                        <option key={a.id} value={a.id}>
                                            {a.name}
                                        </option>
                                    ))}
                                </select>
                                <input
                                    value={paymentForm.data.payments[0].amount}
                                    onChange={(e) =>
                                        paymentForm.setData("payments", [
                                            {
                                                ...paymentForm.data.payments[0],
                                                amount: e.target.value,
                                            },
                                        ])
                                    }
                                    className="control-input"
                                />
                            </div>
                            <div aria-live="assertive">
                                {paymentAttempted && paymentProblems.length > 0 && (
                                    <p className="mt-2 text-sm text-danger">
                                        {paymentProblems[0].field === "method" ? t("payfix.selectMethod") : t("payfix.entryAccount").replace("{number}", "1")}
                                    </p>
                                )}
                                {Object.values(paymentForm.errors).map((message) => message && <p key={message} className="mt-2 text-sm text-danger">{message}</p>)}
                            </div>
                            <Button
                                className="mt-3"
                                loading={paymentForm.processing}
                                onClick={recordPayment}
                            >
                                {t("payments.record")}
                            </Button>
                        </section>
                    )}
                {can.process &&
                    can.refund &&
                    exchange.status === "awaiting_settlement" &&
                    difference < 0 && Number(settlementSummary?.remaining) > 0 && (
                        <section className="surface-card p-5">
                            <h2 className="font-semibold">
                                {t("exchanges.refund")}
                            </h2>
                            <div className="mt-3 grid gap-3 sm:grid-cols-2">
                                <select
                                    value={refundForm.data.payment_id}
                                    onChange={(e) =>
                                        refundForm.setData(
                                            "payment_id",
                                            e.target.value,
                                        )
                                    }
                                    className="control-select"
                                >
                                    <option value="">
                                        {t("exchanges.originalPayment")}
                                    </option>
                                    {payments.map((p) => (
                                        <option key={p.id} value={p.id}>
                                            {p.payment_number} ·{" "}
                                            {formatMoney(p.amount, currency)}
                                        </option>
                                    ))}
                                </select>
                                <input
                                    value={refundForm.data.amount}
                                    onChange={(e) =>
                                        refundForm.setData(
                                            "amount",
                                            e.target.value,
                                        )
                                    }
                                    className="control-input"
                                />
                            </div>
                            {Object.values(refundForm.errors).map((message) => message && <p key={message} role="alert" className="mt-2 text-sm text-danger">{message}</p>)}
                            <Button
                                className="mt-3"
                                loading={refundForm.processing}
                                disabled={!refundForm.data.payment_id}
                                onClick={recordRefund}
                            >
                                {t("returns.saveRefund")}
                            </Button>
                        </section>
                    )}
                {can.process &&
                    !["completed", "cancelled"].includes(exchange.status) &&
                    !exchange.sales_order_addendum_id && (
                        <section className="surface-card p-5">
                            <h2 className="font-semibold">
                                {t("exchanges.stop")}
                            </h2>
                            <input
                                value={cancelForm.data.reason}
                                onChange={(e) =>
                                    cancelForm.setData("reason", e.target.value)
                                }
                                placeholder={t("exchanges.reasonRequired")}
                                className="control-input mt-3 w-full"
                            />
                            <Button
                                variant="secondary"
                                className="mt-3"
                                onClick={() =>
                                    cancelForm.post(
                                        `/sales/exchanges/${exchange.id}/cancel`,
                                    )
                                }
                            >
                                {t("exchanges.cancel")}
                            </Button>
                        </section>
                    )}
            </div>
        </SalesLayout>
    );
}
