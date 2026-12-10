import PaymentsLayout from "@/layouts/PaymentsLayout";
import PaymentCorrectionPanel from "@/components/payments/PaymentCorrectionPanel";
import type { PaymentCorrectionData } from "@/components/payments/correction";
import SandboxPaymentBadge from '@/components/SandboxPaymentBadge';
import { useI18n } from "@/i18n";
import { formatDate, formatDateTime, formatMoney } from "@/utils/format";
import { Head, Link, useForm, usePage } from "@inertiajs/react";
import { carryFinanceReturn, safeFinanceReturn } from "@/utils/financeReturn";
import type { FormEvent } from "react";

type Payment = {
    id: number;
    payment_number: string;
    method: string;
    status: string;
    amount: string;
    currency_code: string;
    payment_date: string;
    reference: string | null;
    external_reference: string | null;
    financial_account_id: number;
    notes: string | null;
    reversal_reason: string | null;
    reversed_at: string | null;
    store: { name: string; code: string };
    financial_account: { name: string; code: string; type: string };
    received_by: { name: string };
    reversed_by: { name: string } | null;
    allocations: {
        id: number;
        amount: string;
        sales_order: {
            id: number;
            order_number: string;
            customer_name: string | null;
            customer_company: string | null;
            total_incl_tax: string;
            currency_code: string;
        };
    }[];
    refunds: {
        id: number;
        refund_number: string;
        amount: string;
        refund_date: string;
        reason: string;
        refunded_by: { name: string } | null;
    }[];
};
type Props = { payment: Payment; can: { reverse: boolean }; correction: PaymentCorrectionData };

export default function PaymentShow({ payment, can, correction }: Props) {
    const { t } = useI18n();
    const reversal = useForm({ reason: "" });
    const url = usePage().url;
    // Origin-aware return: the Finance page that sent the user here (its filters travel in the link) is offered by the shell's return bar;
    // the standalone register link is only the fallback when the user did not come from Finance.
    const cameFromFinance = safeFinanceReturn(new URLSearchParams(url.includes('?') ? url.slice(url.indexOf('?') + 1) : '').get('fc_return')) !== null;
    const reverse = (event: FormEvent) => {
        event.preventDefault();
        reversal.post(`/payments/${payment.id}/reverse`, {
            preserveScroll: true,
        });
    };
    return (
        <PaymentsLayout>
            <Head title={payment.payment_number} />
            <div className="mb-6">
                {!cameFromFinance && (
                    <Link href="/payments" className="text-sm text-ink-muted">
                        ← {t("payments.register")}
                    </Link>
                )}
                <h2 className="mt-2 text-xl font-semibold">
                    <bdi>{payment.payment_number}</bdi>
                    <SandboxPaymentBadge inline />
                </h2>
            </div>
            <section className="mb-6 grid gap-4 rounded-lg bg-raised p-5 md:grid-cols-4">
                <div>
                    {t("payments.businessDate")}
                    <br />
                    <strong>{formatDate(payment.payment_date)}</strong>
                </div>
                <div>
                    {t("common.status")}
                    <br />
                    <strong>
                        {t(
                            `payments.status.${payment.status}` as Parameters<
                                typeof t
                            >[0],
                        )}
                    </strong>
                </div>
                <div>
                    {t("payments.method")}
                    <br />
                    <strong>
                        {t(
                            `payments.method.${payment.method}` as Parameters<
                                typeof t
                            >[0],
                        )}
                    </strong>
                </div>
                <div>
                    {t("common.amount")}
                    <br />
                    <strong>
                        {formatMoney(payment.amount, payment.currency_code)}
                    </strong>
                </div>
                <div>
                    {t("payments.account")}
                    <br />
                    <strong>
                        {payment.financial_account.code} ·{" "}
                        {payment.financial_account.name}
                    </strong>
                </div>
                <div>
                    {t("common.store")}
                    <br />
                    <strong>
                        {payment.store.code} · {payment.store.name}
                    </strong>
                </div>
                <div>
                    {t("payments.receivedBy")}
                    <br />
                    <strong>{payment.received_by.name}</strong>
                </div>
                <div>
                    {t("common.reference")}
                    <br />
                    <strong>{payment.reference ?? "—"}</strong>
                </div>
            </section>
            <section className="mb-6 rounded-lg border p-5">
                <h3 className="mb-3 font-semibold">
                    {t("payments.allocation")}
                </h3>
                {payment.allocations.map((allocation) => (
                    <div
                        key={allocation.id}
                        className="flex flex-wrap justify-between gap-3"
                    >
                        <div>
                            <Link
                                href={carryFinanceReturn(`/sales/orders/${allocation.sales_order.id}`, url)}
                                className="font-medium underline"
                            >
                                <bdi>{allocation.sales_order.order_number}</bdi>
                            </Link>
                            <br />
                            <span className="text-sm text-ink-muted">
                                {allocation.sales_order.customer_name ??
                                    allocation.sales_order.customer_company ??
                                    t("common.counterCustomer")}
                            </span>
                        </div>
                        <strong>
                            {formatMoney(
                                allocation.amount,
                                payment.currency_code,
                            )}
                        </strong>
                    </div>
                ))}
            </section>
            {payment.status === "posted" && (
                <details className="mb-6 rounded-lg border border-line">
                    <summary className="flex min-h-11 cursor-pointer items-center gap-2 px-4 py-2 text-sm font-medium text-ink-muted">
                        {t("ux20.pay.moreActions")}
                        <span className="text-[13px] font-normal text-ink-faint">· {t("ux20.pay.moreActionsHelp")}</span>
                    </summary>
                    <div className="p-4">
                        <PaymentCorrectionPanel payment={payment} data={correction} />
                        {can.reverse && (
                            <form
                                onSubmit={reverse}
                                className="max-w-xl space-y-3 rounded-lg border border-danger/30 p-5"
                            >
                                <h3 className="font-semibold text-danger">
                                    {t("payments.reverse")}
                                </h3>
                                <p className="text-sm text-ink-muted">
                                    {t("payments.reverseHelp")}
                                </p>
                                <textarea
                                    required
                                    maxLength={2000}
                                    value={reversal.data.reason}
                                    onChange={(event) =>
                                        reversal.setData("reason", event.target.value)
                                    }
                                    placeholder={t("payments.reverseReason")}
                                    className="w-full rounded border px-3 py-2"
                                />
                                {reversal.errors.reason && (
                                    <p className="text-sm text-danger">
                                        {reversal.errors.reason}
                                    </p>
                                )}
                                <button
                                    disabled={reversal.processing}
                                    className="rounded border border-danger/30 px-4 py-2 text-danger disabled:opacity-50"
                                >
                                    {t("payments.reverse")}
                                </button>
                            </form>
                        )}
                    </div>
                </details>
            )}
            {payment.refunds.length > 0 && (
                <section className="mb-6 rounded-lg border border-danger/30 bg-danger-soft p-5">
                    <h3 className="mb-3 font-semibold text-danger">
                        {t("payments.refunds")}
                    </h3>
                    <p className="mb-3 text-sm text-ink-muted">
                        {t("payments.refundHelp")}
                    </p>
                    {payment.refunds.map((refund) => (
                        <div
                            key={refund.id}
                            className="flex flex-wrap justify-between gap-3 border-t border-danger/30 py-2 first:border-0"
                        >
                            <div>
                                <strong>
                                    <bdi>{refund.refund_number}</bdi>
                                </strong>
                                <br />
                                <span className="text-sm text-ink-muted">
                                    {formatDate(refund.refund_date)} ·{" "}
                                    {refund.reason} ·{" "}
                                    {refund.refunded_by?.name ??
                                        t("payments.deletedUser")}
                                </span>
                            </div>
                            <strong className="text-danger">
                                −{" "}
                                {formatMoney(
                                    refund.amount,
                                    payment.currency_code,
                                )}
                            </strong>
                        </div>
                    ))}
                </section>
            )}
            {(payment.external_reference || payment.notes) && (
                <section className="mb-6 rounded-lg border p-5">
                    <h3 className="mb-2 font-semibold">
                        {t("payments.details")}
                    </h3>
                    {payment.external_reference && (
                        <p>
                            {t("payments.externalReference")} :{" "}
                            <bdi>{payment.external_reference}</bdi>
                        </p>
                    )}
                    {payment.notes && (
                        <p className="mt-2 whitespace-pre-wrap">
                            {payment.notes}
                        </p>
                    )}
                </section>
            )}
            {payment.status === "reversed" && (
                <section className="rounded-lg border border-warning/30 bg-warning-soft p-5">
                    <h3 className="font-semibold">{t("payments.reversed")}</h3>
                    <p className="mt-2">{payment.reversal_reason}</p>
                    <p className="mt-1 text-sm text-ink-muted">
                        {t("payments.by")}{" "}
                        {payment.reversed_by?.name ?? t("payments.unknown")}
                        {payment.reversed_at
                            ? ` ${t("payments.on")} ${formatDateTime(payment.reversed_at)}`
                            : ""}
                    </p>
                </section>
            )}
        </PaymentsLayout>
    );
}
