import SandboxReturnsBadge from "@/components/SandboxReturnsBadge";
import { Button, ButtonLink } from "@/components/ui/Button";
import { Dialog } from "@/components/ui/Dialog";
import DocBadge from "@/components/ui/DocBadge";
import type { BadgeTone } from "@/utils/labels";
import { useState } from "react";
import SalesLayout from "@/layouts/SalesLayout";
import { useI18n } from "@/i18n";
import type { TranslationKey } from "@/i18n/translations";
import { currencyScale, formatDate, formatMoney, formatQuantity, formatRoundingDifference, roundDecimalString } from "@/utils/format";
import { Head, Link, useForm } from "@inertiajs/react";
import { newOperationId } from '@/utils/uuid';
import { parseInspection } from "@/utils/returns";

type PaymentOption = {
    id: number;
    payment_number: string;
    method: string;
    allocated_amount: string;
    refundable_amount: string;
    suggested_amount: string;
    financial_account: { name: string; code: string; type: string } | null;
};

type Props = {
    customerReturn: any;
    stage: "requested" | "financial_pending" | "refund_pending" | "refunded" | "closed" | "cancelled";
    creditIssued: boolean;
    // Null for users who may not see amounts (warehouse staff).
    creditSummary: { issued: string } | null;
    // UAT-FIX-01 T22: `remaining` is the refund OBLIGATION; returned value that reduced the balance is `debt_reduction`.
    refundSummary: { refunded: string; remaining: string; eligible: string; debt_reduction: string; order_outstanding: string; rounding_difference?: string } | null;
    payments: PaymentOption[];
    can: { receive: boolean; cancel: boolean; refund: boolean; processFinancials: boolean; viewOrder: boolean };
    conditions?: Record<number, { disposition: string | null; held: string; condition: string | null; invoice_number: string | null; released?: string; written_off?: string; history?: { kind: string; quantity: string; reason: string | null; by: string | null; at: string | null }[] }>;
    canInspect?: boolean;
};

/**
 * CP-06 / UAT-FIX-01 T24: inspection of held units. Each quantity is decided explicitly (restock, write off); the rest stays
 * held for a later inspection. A loss needs an explicit confirmation; the server enforces the same rules and audits it.
 */
function InspectForm({ returnId, lineId, held, condition }: { returnId: number; lineId: number; held: string; condition: string | null }) {
    const { t } = useI18n();
    const damaged = condition === "damaged";
    const form = useForm({ release: "0", write_off: "0", reason: "", confirm_write_off: false, operation_key: newOperationId() });
    const decision = parseInspection(held, form.data.release, form.data.write_off);
    const losing = Number(decision.writeOff) > 0;
    // Every server key is shown (release, write_off, reason, confirm_write_off, operation_key, line, return...): no silent refusal.
    const errors = [...new Set(Object.values(form.errors as Record<string, string | undefined>).filter(Boolean))];
    return (
        <form
            className="mt-2 flex flex-wrap items-end gap-2"
            onSubmit={(e) => {
                e.preventDefault();
                form.transform((data) => ({ ...data, release: decision.release, write_off: decision.writeOff }));
                form.post(`/sales/returns/${returnId}/lines/${lineId}/inspect`, {
                    preserveScroll: true,
                    onSuccess: () => form.setData({ release: "0", write_off: "0", reason: "", confirm_write_off: false, operation_key: newOperationId() }),
                });
            }}
            aria-label={t("cp6.inspect.title")}
        >
            {!damaged && (
                <label className="text-[13px]">
                    {t("cp6.inspect.release")}
                    <input className="control-input ms-2 h-9 w-24" inputMode="decimal" dir="ltr" value={form.data.release} onChange={(e) => form.setData("release", e.target.value)} />
                </label>
            )}
            <label className="text-[13px]">
                {t("cp6.inspect.writeOffQuantity")}
                <input className="control-input ms-2 h-9 w-24" inputMode="decimal" dir="ltr" value={form.data.write_off} onChange={(e) => form.setData("write_off", e.target.value)} />
            </label>
            <label className="text-[13px]">
                {t("cp6.inspect.reason")}
                <input className="control-input ms-2 h-9 w-56" value={form.data.reason} onChange={(e) => form.setData("reason", e.target.value)} required />
            </label>
            <p className="w-full text-[12px] text-ink-muted" aria-live="polite">
                {t(damaged ? "cp6.inspect.remainsDamaged" : "cp6.inspect.remainsQuarantined").replace("{n}", formatQuantity(decision.remaining))}
            </p>
            {losing && (
                <label className="flex w-full items-start gap-2 text-[13px] text-warning">
                    <input type="checkbox" className="mt-0.5" checked={form.data.confirm_write_off} onChange={(e) => form.setData("confirm_write_off", e.target.checked)} />
                    <span>{t("cp6.inspect.confirmLoss").replace("{n}", formatQuantity(decision.writeOff))}</span>
                </label>
            )}
            <Button type="submit" size="sm" variant="outline" disabled={form.processing || decision.problem !== null || (losing && !form.data.confirm_write_off)}>
                {t("cp6.inspect.submit")}
            </Button>
            {(decision.problem === "invalid" || decision.problem === "exceeds") && (
                <p role="alert" className="w-full text-[13px] text-danger">
                    {t(decision.problem === "invalid" ? "returns.inspect.invalidQuantity" : "returns.inspect.exceedsHeld").replace("{n}", formatQuantity(held))}
                </p>
            )}
            {errors.map((error) => <p key={error} role="alert" className="w-full text-[13px] text-danger">{error}</p>)}
        </form>
    );
}

export default function ReturnShow({
    customerReturn: item,
    stage,
    creditIssued,
    creditSummary,
    refundSummary,
    payments,
    can,
    conditions = {},
    canInspect = false,
}: Props) {
    const { t } = useI18n();
    const cancel = useForm({ reason: "" });
    const receipt = useForm({});
    const financials = useForm({});
    const showAmounts = refundSummary !== null;
    // UAT-FIX-03 FIX-09: units still awaiting inspection mean the return is not "closed".
    const awaitingInspection = Object.values(conditions).some((c) => c.condition === "quarantine" && Number(c.held) > 0);
    const perLineDisposition = Object.values(conditions).some((c) => c.disposition);
    const headerDisposition = item.disposition === "restock" ? t("returns.restockDisposition") : t("returns.damagedDisposition");
    const [confirmReceive, setConfirmReceive] = useState(false);
    const [confirmCancel, setConfirmCancel] = useState(false);
    const statusTone: Record<string, BadgeTone> = { draft: "warning", received: "positive", cancelled: "danger" };
    const statusLabel: Record<string, string> = { draft: t("returns.draft"), received: t("returns.received"), cancelled: t("returns.cancelled") };
    // UAT-FIX-03 FIX-02: cash is refunded in the currency's minor units; amounts are shown and typed at that precision.
    const scale = currencyScale(item.currency_code);
    const amountStep = scale === 0 ? "1" : `0.${"0".repeat(scale - 1)}1`;
    const executable = (amount: string | undefined) => (amount ? roundDecimalString(amount, scale) : "");
    const refund = useForm({
        payment_id: payments[0]?.id ?? 0,
        amount: executable(payments[0]?.suggested_amount ?? refundSummary?.eligible),
        reason: "",
        client_operation_id: newOperationId(),
    });
    const [confirmRefund, setConfirmRefund] = useState(false);
    const selectedPayment = payments.find((candidate) => candidate.id === refund.data.payment_id);

    const selectPayment = (paymentId: number) => {
        const payment = payments.find(
            (candidate) => candidate.id === paymentId,
        );
        refund.setData((data) => ({
            ...data,
            payment_id: paymentId,
            amount: executable(payment?.suggested_amount),
        }));
    };

    // UAT-FIX-03 FIX-06: a refund is confirmed explicitly, and every recorded refund gets a NEW operation id. Reusing the
    // id made a second identical refund (same payment, same amount) an idempotent replay of the first: success shown,
    // nothing recorded.
    const submitRefund = () =>
        refund.post(`/sales/returns/${item.id}/refunds`, {
            preserveScroll: true,
            onSuccess: (page) => {
                setConfirmRefund(false);
                const next = ((page.props as { payments?: PaymentOption[] }).payments ?? []);
                const payment = next.find((candidate) => candidate.id === refund.data.payment_id) ?? next[0];
                refund.setData({ payment_id: payment?.id ?? 0, amount: executable(payment?.suggested_amount), reason: "", client_operation_id: newOperationId() });
            },
            onError: () => setConfirmRefund(false),
        });

    return (
        <SalesLayout>
            <Head title={item.return_number} />
            <div className="space-y-6">
                <header className="flex flex-wrap justify-between gap-3">
                    <div>
                        <ButtonLink href="/sales/returns" variant="ghost" size="sm" className="-ms-2 mb-1">
                            <svg aria-hidden="true" className="directional-icon rtl:rotate-180" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2"><path d="M14 6 8 12l6 6" /></svg>
                            {t("returns.title")}
                        </ButtonLink>
                        <SandboxReturnsBadge kind="return" />
                        <div className="flex flex-wrap items-center gap-2">
                            <h1 className="me-1 min-w-0 text-2xl font-semibold tracking-[-0.02em] text-ink [overflow-wrap:anywhere] sm:text-page">
                                <bdi>{item.return_number}</bdi>
                            </h1>
                            <DocBadge tone={statusTone[item.status] ?? "neutral"}>
                                {statusLabel[item.status] ?? String(item.status).replaceAll("_", " ")}
                            </DocBadge>
                            {!(stage === "closed" && awaitingInspection) && (
                                <DocBadge tone={stage === "financial_pending" || stage === "refund_pending" ? "warning" : "info"}>
                                    {t(`returns.stage.${stage}`)}
                                </DocBadge>
                            )}
                            {awaitingInspection && <DocBadge tone="warning">{t("cp6.held")}</DocBadge>}
                            {creditIssued && <DocBadge tone="positive">{t("returns.creditIssued")}</DocBadge>}
                        </div>
                        <p className="text-sm text-ink-muted">
                            {can.viewOrder ? (
                                <Link
                                    href={`/sales/orders/${item.sales_order.id}`}
                                    className="font-medium text-ink underline-offset-2 hover:text-accent hover:underline"
                                >
                                    {t("returns.order")}{" "}
                                    <bdi>{item.sales_order.order_number}</bdi>
                                </Link>
                            ) : (
                                <span className="font-medium text-ink">
                                    {t("returns.order")} <bdi>{item.sales_order.order_number}</bdi>
                                </span>
                            )}
                            {" · "}
                            {item.sales_order.customer_name ||
                                t("common.counterCustomer")}
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        {can.cancel && (
                            <Button variant="danger" onClick={() => setConfirmCancel(true)}>
                                {t("returns.cancelDraft")}
                            </Button>
                        )}
                        {can.receive && (
                            <Button onClick={() => setConfirmReceive(true)}>
                                {t("returns.receive")}
                            </Button>
                        )}
                    </div>
                </header>

                <section className="surface-card grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">
                    {showAmounts && creditSummary && (
                        <>
                            <Summary label={t("returns.returnedAmount")} value={formatMoney(item.total_incl_tax, item.currency_code)} />
                            <Summary label={t("returns.issuedCredit")} value={formatMoney(creditSummary.issued, item.currency_code)} />
                            <Summary label={t("returns.refunded")} value={formatMoney(refundSummary.refunded, item.currency_code)} />
                            <Summary label={t("returns.remainingRefund")} value={formatMoney(refundSummary.remaining, item.currency_code)} />
                            {item.status === "received" && (
                                <>
                                    <Summary label={t("returns.debtReduction")} value={formatMoney(refundSummary.debt_reduction, item.currency_code)} />
                                    <Summary label={t("returns.orderOutstanding")} value={formatMoney(refundSummary.order_outstanding, item.currency_code)} />
                                    {refundSummary.rounding_difference && Number(refundSummary.rounding_difference) !== 0 && (
                                        <div>
                                            <Summary label={t("returns.roundingDifference")} value={formatRoundingDifference(refundSummary.rounding_difference, item.currency_code)} />
                                            <p className="mt-1 text-xs text-ink-muted">{t("returns.roundingDifferenceHelp")}</p>
                                        </div>
                                    )}
                                </>
                            )}
                        </>
                    )}
                    <p className="sm:col-span-4 text-sm text-ink-muted">
                        {t("returns.disposition")} :{" "}
                        {perLineDisposition ? t("cp6.disposition.perLine") : headerDisposition}{" "}
                        · {t("returns.warehouse")} :{" "}
                        {[...new Set(item.lines.map((line: any) => (line.warehouse ?? item.warehouse)?.name).filter(Boolean))].join(", ") ||
                            t("returns.noStockItem")}
                    </p>
                </section>

                <section className="surface-card p-5">
                    <h2 className="font-semibold">
                        {t("returns.returnedItems")}
                    </h2>
                    {item.lines.map((line: any) => (
                        <div
                            key={line.id}
                            className="mt-2 flex flex-wrap justify-between border-t border-line pt-2 text-sm"
                        >
                            <span>
                                {line.reference || line.sku} ·{" "}
                                {line.product_name}
                                {line.variant_name
                                    ? ` — ${line.variant_name}`
                                    : ""}
                            </span>
                            <span dir="ltr">
                                {formatQuantity(line.quantity)}
                                {showAmounts && <> · {formatMoney(line.total_incl_tax, item.currency_code)}</>}
                            </span>
                            {(conditions[line.id]?.disposition || conditions[line.id]?.invoice_number || conditions[line.id]?.condition || (perLineDisposition && line.product_variant_id)) && (
                                <div className="w-full text-[13px] text-ink-muted">
                                    {conditions[line.id]?.disposition
                                        ? <span>{t(`cp6.disposition.${conditions[line.id]!.disposition}` as TranslationKey)}</span>
                                        : perLineDisposition && line.product_variant_id && <span>{headerDisposition}</span>}
                                    {conditions[line.id]?.invoice_number && <span> · {t("cp6.creditedOn")} {conditions[line.id]!.invoice_number}</span>}
                                    {Number(conditions[line.id]?.held) > 0 && (
                                        <span> · {t("cp6.held")} : {formatQuantity(conditions[line.id]!.held)} ({t(`cp6.disposition.${conditions[line.id]!.condition}` as TranslationKey)})</span>
                                    )}
                                    {Number(conditions[line.id]?.released) > 0 && <span> · {t("cp6.released")} : {formatQuantity(conditions[line.id]!.released!)}</span>}
                                    {Number(conditions[line.id]?.written_off) > 0 && <span> · {t("cp6.writtenOff")} : {formatQuantity(conditions[line.id]!.written_off!)}</span>}
                                    {canInspect && Number(conditions[line.id]?.held) > 0 && (
                                        <InspectForm returnId={item.id} lineId={line.id} held={conditions[line.id]!.held} condition={conditions[line.id]!.condition} />
                                    )}
                                    {(conditions[line.id]?.history?.length ?? 0) > 0 && (
                                        <ul className="mt-2 space-y-0.5 text-[12px] text-ink-muted" aria-label={t("cp6.history")}>
                                            {conditions[line.id]!.history!.map((entry, index) => (
                                                <li key={index} className={entry.kind === "written_off" ? "text-warning" : undefined}>
                                                    {t(entry.kind === "written_off" ? "cp6.writtenOff" : "cp6.released")} : {formatQuantity(entry.quantity)}
                                                    {entry.reason ? ` — ${entry.reason}` : ""}
                                                    {entry.by ? ` · ${entry.by}` : ""}
                                                    {entry.at ? ` · ${formatDate(entry.at)}` : ""}
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                </div>
                            )}
                        </div>
                    ))}
                </section>

                {item.credit_notes.length > 0 && (
                    <section className="surface-card p-5">
                        <h2 className="font-semibold">
                            {t("returns.accountingCredits")}
                        </h2>
                        {item.credit_notes.map((note: any) => (
                            <Link
                                key={note.id}
                                href={`/credit-notes/${note.id}`}
                                className="mt-2 flex justify-between border-t border-line pt-2"
                            >
                                <span>
                                    <bdi>
                                        {note.credit_note_number ||
                                            t("common.draft")}
                                    </bdi>{" "}
                                    · {t("creditNotes.invoice")}{" "}
                                    <bdi>
                                        {note.invoice.invoice_number}
                                        {note.invoice.version > 1
                                            ? ` V${note.invoice.version}`
                                            : ""}
                                    </bdi>
                                </span>
                                <span dir="ltr">
                                    -
                                    {formatMoney(
                                        note.total_incl_tax,
                                        item.currency_code,
                                    )}
                                </span>
                            </Link>
                        ))}
                    </section>
                )}

                {item.refunds.length > 0 && (
                    <section className="surface-card p-5">
                        <h2 className="font-semibold">
                            {t("returns.financialRefunds")}
                        </h2>
                        {item.refunds.map((entry: any) => (
                            <div
                                key={entry.id}
                                className="mt-2 flex justify-between border-t border-line pt-2 text-sm"
                            >
                                <span>
                                    <bdi>{entry.refund_number}</bdi> ·{" "}
                                    {formatDate(entry.refund_date)} ·{" "}
                                    {t("common.payment")}{" "}
                                    <bdi>{entry.payment.payment_number}</bdi>
                                    <span className="block text-xs text-ink-muted">
                                        {entry.reason}
                                    </span>
                                </span>
                                <span dir="ltr">
                                    -
                                    {formatMoney(
                                        entry.amount,
                                        item.currency_code,
                                    )}
                                </span>
                            </div>
                        ))}
                    </section>
                )}

                <Dialog
                    open={confirmReceive && can.receive}
                    onClose={() => setConfirmReceive(false)}
                    dismissible={!receipt.processing}
                    size="sm"
                    title={t("returns.receive")}
                    description={t("returns.receiveConfirmHelp")}
                >
                    <div className="space-y-4 p-4 sm:p-6">
                        {Object.values(receipt.errors as Record<string, string | undefined>).map((error) => error && <p key={error} className="text-sm text-danger">{error}</p>)}
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button type="button" variant="secondary" onClick={() => setConfirmReceive(false)} disabled={receipt.processing}>
                                {t("common.back")}
                            </Button>
                            <Button
                                type="button"
                                data-autofocus
                                loading={receipt.processing}
                                onClick={() => receipt.post(`/sales/returns/${item.id}/receive`, { onSuccess: () => setConfirmReceive(false) })}
                            >
                                {t("returns.receive")}
                            </Button>
                        </div>
                    </div>
                </Dialog>

                {can.processFinancials && (
                    <section className="surface-card space-y-3 p-5">
                        <p className="text-sm text-ink-muted">{t("returns.processFinancialsHelp")}</p>
                        {Object.values(financials.errors as Record<string, string | undefined>).map((error) => error && <p key={error} className="text-sm text-danger">{error}</p>)}
                        <Button loading={financials.processing} onClick={() => financials.post(`/sales/returns/${item.id}/financials`)}>
                            {t("returns.processFinancials")}
                        </Button>
                    </section>
                )}

                {item.status === "received" && stage !== "financial_pending" && refundSummary && Number(refundSummary.debt_reduction) > 0 && Number(refundSummary.remaining) <= 0 && (
                    <p className="surface-card p-5 text-sm text-ink-muted">{t("returns.nothingOwed")}</p>
                )}

                {can.refund && Number(refundSummary?.eligible) > 0 && payments.length === 0 && (
                    <p className="surface-card p-5 text-sm text-warning">{t("returns.noRefundablePayment")}</p>
                )}

                {can.refund &&
                    Number(refundSummary?.eligible) > 0 &&
                    payments.length > 0 && (
                        <section className="space-y-3 surface-card p-5">
                            <div>
                                <h2 className="font-semibold">
                                    {t("returns.refundCustomer")}
                                </h2>
                                <p className="text-xs text-ink-muted">
                                    {t("returns.refundHelp")}
                                </p>
                            </div>
                            <label className="block text-sm">
                                <span className="mb-1 block text-ink-muted">
                                    {t("returns.sourcePayment")}
                                </span>
                                <select
                                    value={refund.data.payment_id}
                                    onChange={(event) =>
                                        selectPayment(
                                            Number(event.target.value),
                                        )
                                    }
                                    className="control-select w-full"
                                >
                                    {payments.map((payment) => (
                                        <option
                                            key={payment.id}
                                            value={payment.id}
                                        >
                                            {payment.payment_number} ·{" "}
                                            {t(`payments.method.${payment.method}` as TranslationKey)} ·{" "}
                                            {payment.financial_account
                                                ? `${payment.financial_account.code} ${payment.financial_account.name}`
                                                : t(
                                                      "returns.accountUnavailable",
                                                  )}{" "}
                                            · {t("products.available")}{" "}
                                            {formatMoney(
                                                payment.refundable_amount,
                                                item.currency_code,
                                            )}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="block text-sm">
                                <span className="mb-1 block text-ink-muted">
                                    {t("returns.refundedAmount")}
                                </span>
                                <input
                                    type="number"
                                    step={amountStep}
                                    min={amountStep}
                                    value={refund.data.amount}
                                    onChange={(event) =>
                                        refund.setData(
                                            "amount",
                                            event.target.value,
                                        )
                                    }
                                    className="control-input w-full"
                                />
                            </label>
                            <textarea
                                required
                                value={refund.data.reason}
                                onChange={(event) =>
                                    refund.setData("reason", event.target.value)
                                }
                                placeholder={t("returns.refundReason")}
                                className="control-input w-full py-2"
                            />
                            {Object.values(refund.errors).map(
                                (error) =>
                                    error && (
                                        <p
                                            key={error}
                                            className="text-sm text-danger"
                                        >
                                            {error}
                                        </p>
                                    ),
                            )}
                            <Button
                                loading={refund.processing}
                                onClick={() => {
                                    refund.clearErrors();
                                    setConfirmRefund(true);
                                }}
                            >
                                {t("returns.saveRefund")}
                            </Button>
                            <Dialog
                                open={confirmRefund}
                                onClose={() => setConfirmRefund(false)}
                                dismissible={!refund.processing}
                                size="sm"
                                title={t("returns.confirmRefundTitle")}
                                description={item.return_number}
                            >
                                <div className="space-y-4 p-4 sm:p-6">
                                    <p className="text-sm text-ink">
                                        {t("returns.confirmRefundBody")}{" "}
                                        <strong dir="ltr">{formatMoney(refund.data.amount, item.currency_code)}</strong>
                                        {selectedPayment ? ` · ${selectedPayment.payment_number}` : ""}
                                    </p>
                                    {Object.values(refund.errors).map((error) => error && <p key={error} className="text-sm text-danger">{error}</p>)}
                                    <div className="flex flex-wrap justify-end gap-2">
                                        <Button type="button" variant="secondary" onClick={() => setConfirmRefund(false)} disabled={refund.processing}>
                                            {t("common.back")}
                                        </Button>
                                        <Button type="button" loading={refund.processing} onClick={submitRefund}>
                                            {t("returns.saveRefund")}
                                        </Button>
                                    </div>
                                </div>
                            </Dialog>
                        </section>
                    )}

                <Dialog
                    open={confirmCancel && can.cancel}
                    onClose={() => setConfirmCancel(false)}
                    dismissible={!cancel.processing}
                    danger
                    size="sm"
                    title={t("returns.cancelDraft")}
                    description={item.return_number}
                >
                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            cancel.post(`/sales/returns/${item.id}/cancel`, { onSuccess: () => setConfirmCancel(false) });
                        }}
                        className="space-y-4 p-4 sm:p-6"
                    >
                        <label htmlFor="return-cancel-reason" className="block text-sm font-medium text-ink">
                            {t("returns.cancelReason")}
                        </label>
                        <textarea
                            id="return-cancel-reason"
                            data-autofocus
                            value={cancel.data.reason}
                            onChange={(event) => cancel.setData("reason", event.target.value)}
                            className="control-base min-h-24 px-3 py-2 text-sm"
                        />
                        {Object.values(cancel.errors).map((error) => error && <p key={error} className="text-sm text-danger">{error}</p>)}
                        <div className="flex flex-wrap justify-end gap-2">
                            <Button type="button" variant="secondary" onClick={() => setConfirmCancel(false)} disabled={cancel.processing}>
                                {t("common.back")}
                            </Button>
                            <Button type="submit" variant="danger-solid" loading={cancel.processing}>
                                {t("returns.cancelDraft")}
                            </Button>
                        </div>
                    </form>
                </Dialog>
            </div>
        </SalesLayout>
    );
}

function Summary({ label, value }: { label: string; value: string }) {
    return (
        <div>
            <p className="text-[13px] text-ink-muted">{label}</p>
            <p className="metric-value mt-0.5 text-lg font-semibold text-ink" dir="ltr">{value}</p>
        </div>
    );
}
