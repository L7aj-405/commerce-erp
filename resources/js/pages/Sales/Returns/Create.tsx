import ReturnAvailabilityNotice from "@/components/sales/ReturnAvailabilityNotice";
import SandboxReturnsBadge from "@/components/SandboxReturnsBadge";
import { Button } from "@/components/ui/Button";
import SalesLayout from "@/layouts/SalesLayout";
import { useI18n } from "@/i18n";
import {
    formatDateTime as formatDate,
    formatMoney,
    formatQuantity,
} from "@/utils/format";
import { hasReturnSelection, returnPolicyKey, type ReturnState } from "@/utils/returns";
import { Head, Link, useForm } from "@inertiajs/react";
import type { FormEvent } from "react";
import { newOperationId } from '@/utils/uuid';

type Line = {
    id: number;
    product_name: string;
    variant_name: string | null;
    sku: string | null;
    reference: string | null;
    unit_label: string | null;
    quantity: string;
    unit_price_incl_tax: string;
    total_incl_tax: string;
    already_returned: string;
    returnable: string;
};
type Policy = {
    enabled: boolean;
    status: string;
    within_policy: boolean;
    deadline: string | null;
    fulfilled_at: string | null;
    allow_partial: boolean;
    allow_full: boolean;
    manager_override_allowed: boolean;
    require_reason: boolean;
    default_disposition: "restock" | "damaged";
};
type Props = {
    order: {
        id: number;
        order_number: string;
        customer_name: string | null;
        fulfilled_at: string;
        currency_code: string;
        invoices: { invoice_number: string }[];
    };
    policy: Policy;
    lines: Line[];
    canOverride: boolean;
    submitUrl: string;
    returnState: ReturnState;
};
export default function ReturnCreate({
    order,
    policy,
    lines,
    canOverride,
    submitUrl,
    returnState,
}: Props) {
    const { t } = useI18n();
    const form = useForm({
        client_operation_id: newOperationId(),
        reason: "",
        disposition: policy.default_disposition,
        override_policy: false,
        override_reason: "",
        lines: lines.map((line) => ({
            sales_order_line_id: line.id,
            quantity: "",
        })),
    });
    const setQty = (id: number, value: string) =>
        form.setData(
            "lines",
            form.data.lines.map((line) =>
                line.sales_order_line_id === id
                    ? { ...line, quantity: value }
                    : line,
            ),
        );
    const all = () =>
        form.setData(
            "lines",
            lines.map((line) => ({
                sales_order_line_id: line.id,
                quantity: Number(line.returnable) > 0 ? line.returnable : "",
            })),
        );
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((data) => ({
            ...data,
            lines: data.lines.filter((line) => Number(line.quantity) > 0),
        }));
        form.post(submitUrl);
    };
    const nothingLeft = returnState !== "available";
    const blocked =
        nothingLeft ||
        !hasReturnSelection(form.data.lines, lines) ||
        !policy.enabled ||
        (!policy.within_policy &&
            !(
                canOverride &&
                policy.manager_override_allowed &&
                form.data.override_policy
            ));
    return (
        <SalesLayout>
            <Head title={`${t("returns.return")} ${order.order_number}`} />
            <div className="mx-auto max-w-5xl space-y-6">
                <header>
                    <Link
                        href={`/sales/orders/${order.id}`}
                        className="text-sm text-ink-muted"
                    >
                        ← <bdi>{order.order_number}</bdi>
                    </Link>
                    <SandboxReturnsBadge kind="return" />
                    <h1 className="text-2xl font-semibold">
                        {t("returns.returnItems")}
                    </h1>
                    <p className="text-sm text-ink-muted">
                        {order.customer_name || t("common.counterCustomer")} ·{" "}
                        {t("creditNotes.invoice")}{" "}
                        {order.invoices
                            .map((i) => i.invoice_number)
                            .join(", ") || t("returns.notIssued")}
                    </p>
                </header>
                <ReturnAvailabilityNotice state={returnState} />
                {!nothingLeft && <section
                    className={`rounded-card border p-4 ${policy.within_policy ? "border-success/30 bg-success/5" : "border-danger/30 bg-danger/5"}`}
                >
                    <p className="font-medium">
                        {policy.within_policy ? "✓" : "⛔"} {t(returnPolicyKey(policy.status))}
                    </p>
                    <p className="text-sm">
                        {t("returns.deliveredOn")} :{" "}
                        {formatDate(order.fulfilled_at)} ·{" "}
                        {t("returns.allowedUntil")} :{" "}
                        {policy.deadline ? formatDate(policy.deadline) : "—"}
                    </p>
                    {!policy.within_policy &&
                        policy.enabled &&
                        canOverride &&
                        policy.manager_override_allowed && (
                            <div className="mt-3">
                                <label className="flex gap-2 text-sm">
                                    <input
                                        type="checkbox"
                                        checked={form.data.override_policy}
                                        onChange={(e) =>
                                            form.setData(
                                                "override_policy",
                                                e.target.checked,
                                            )
                                        }
                                    />
                                    {t("returns.forceAcceptance")}
                                </label>
                                {form.data.override_policy && (
                                    <textarea
                                        value={form.data.override_reason}
                                        onChange={(e) =>
                                            form.setData(
                                                "override_reason",
                                                e.target.value,
                                            )
                                        }
                                        placeholder={t(
                                            "returns.overrideReason",
                                        )}
                                        className="control-input mt-2 w-full py-2"
                                    />
                                )}
                            </div>
                        )}
                </section>}
                <form onSubmit={submit} className="space-y-5">
                    <section className="overflow-x-auto surface-card">
                        <div className="flex justify-between p-4">
                            <h2 className="font-semibold">
                                {t("returns.deliveredItems")}
                            </h2>
                            {!nothingLeft && <button
                                type="button"
                                onClick={all}
                                className="text-sm font-medium text-primary"
                            >
                                {t("returns.returnAll")}
                            </button>}
                        </div>
                        <table className="erp-table w-full text-sm">
                            <thead className="bg-raised text-start text-[13px] text-ink-muted font-medium">
                                <tr>
                                    {[
                                        "item",
                                        "purchased",
                                        "alreadyReturned",
                                        "returnable",
                                        "historicalPrice",
                                        "quantity",
                                    ].map((key) => (
                                        <th key={key} className="p-3">
                                            {t(
                                                `returns.column.${key}` as Parameters<
                                                    typeof t
                                                >[0],
                                            )}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {lines.map((line, index) => (
                                    <tr
                                        key={line.id}
                                        className="border-t border-line"
                                    >
                                        <td className="p-3">
                                            <strong>
                                                <bdi>
                                                    {line.reference ||
                                                        line.sku ||
                                                        "—"}
                                                </bdi>
                                            </strong>
                                            <span className="block">
                                                {line.product_name}
                                                {line.variant_name
                                                    ? ` — ${line.variant_name}`
                                                    : ""}
                                            </span>
                                        </td>
                                        <td className="p-3">
                                            {formatQuantity(line.quantity)}
                                        </td>
                                        <td className="p-3">
                                            {formatQuantity(
                                                line.already_returned,
                                            )}
                                        </td>
                                        <td className="p-3">
                                            {formatQuantity(line.returnable)}
                                        </td>
                                        <td className="p-3">
                                            {formatMoney(
                                                line.unit_price_incl_tax,
                                                order.currency_code,
                                            )}
                                        </td>
                                        <td className="p-3">
                                            <input
                                                type="number"
                                                min="0"
                                                max={line.returnable}
                                                step="0.0001"
                                                value={
                                                    form.data.lines[index]
                                                        ?.quantity ?? ""
                                                }
                                                onChange={(e) =>
                                                    setQty(
                                                        line.id,
                                                        e.target.value,
                                                    )
                                                }
                                                disabled={
                                                    Number(line.returnable) <= 0
                                                }
                                                aria-label={`${t("returns.column.quantity")} · ${line.product_name}`}
                                                className="control-input w-28"
                                            />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </section>
                    {!nothingLeft && <section className="grid gap-4 surface-card p-5 sm:grid-cols-2">
                        <label className="text-sm font-medium">
                            {t("returns.itemDisposition")}
                            <select
                                value={form.data.disposition}
                                onChange={(e) =>
                                    form.setData(
                                        "disposition",
                                        e.target.value as "restock" | "damaged",
                                    )
                                }
                                className="control-select mt-1 w-full"
                            >
                                <option value="restock">
                                    {t("returns.sellableRestock")}
                                </option>
                                <option value="damaged">
                                    {t("returns.damagedDisposition")}
                                </option>
                            </select>
                        </label>
                        <label className="text-sm font-medium">
                            {t("returns.reason")}
                            <textarea
                                value={form.data.reason}
                                onChange={(e) =>
                                    form.setData("reason", e.target.value)
                                }
                                className="control-input mt-1 w-full py-2"
                                rows={3}
                            />
                        </label>
                        <div className="sm:col-span-2">
                            {Object.values(form.errors).map(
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
                                type="submit"
                                disabled={blocked}
                                loading={form.processing}
                            >
                                {t("returns.create")}
                            </Button>
                            <p className="mt-2 text-xs text-ink-muted">
                                {t("returns.noStockBeforeReceipt")}
                            </p>
                        </div>
                    </section>}
                </form>
            </div>
        </SalesLayout>
    );
}
