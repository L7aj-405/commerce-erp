import SandboxReturnsBadge from "@/components/SandboxReturnsBadge";
import { Button } from "@/components/ui/Button";
import { useDebouncedValue } from "@/components/pos/useDebouncedValue";
import SalesLayout from "@/layouts/SalesLayout";
import { useI18n } from "@/i18n";
import { formatMoney, formatQuantity } from "@/utils/format";
import { Head, Link, useForm } from "@inertiajs/react";
import { useEffect, useState } from "react";
import { newOperationId } from '@/utils/uuid';
import axios from 'axios';

type ReturnLine = {
    id: number;
    product_variant_id: number;
    product_name: string;
    variant_name: string | null;
    reference: string | null;
    sku: string | null;
    quantity: string;
    already_returned: string;
    returnable: string;
    total_incl_tax: string;
};
type Variant = {
    id: number;
    product_name: string;
    variant_name: string | null;
    reference: string | null;
    sku: string | null;
    unit_price_incl_tax: string | null;
    local_stock_available: string;
    config_missing: boolean;
};
type Position = { net_commercial: string; collected: string; refunded: string; net_collected: string; outstanding: string; refund_obligation: string };
type Simulation = {
    position: Position;
    returned: { sales_order_line_id: number; article: string; quantity: string; value: string }[];
    replacement: { product_variant_id: number; article: string; quantity: string; value: string }[];
    returned_total: string;
    replacement_total: string;
    difference: string;
    projected_net_commercial: string;
    projected_outstanding: string;
    projected_refund_obligation: string;
};
type Props = {
    order: {
        id: number;
        order_number: string;
        customer_name: string | null;
        currency_code: string;
    };
    policy: {
        within_policy: boolean;
        deadline: string | null;
        enabled: boolean;
        default_disposition: string;
    };
    lines: ReturnLine[];
    canOverride: boolean;
    position: Position | null;
    simulateUrl: string | null;
    searchUrl: string;
    submitUrl: string;
};

const D = (value: string) => Number(value);

/** Projected (not yet recorded) financial consequences of the selected exchange, built by the server. */
function SimulationPanel({ position, sim, state, error, currency }: { position: Position; sim: Simulation | null; state: 'idle' | 'loading' | 'error'; error: string | null; currency: string }) {
    const { t } = useI18n();
    const money = (value: string) => <span dir="ltr">{formatMoney(value, currency)}</span>;
    const row = (label: string, value: string, strong = false) => (
        <div className="flex items-baseline justify-between gap-3 py-1">
            <dt className="text-sm text-ink-muted">{label}</dt>
            <dd className={strong ? 'text-base font-bold text-ink' : 'text-sm font-semibold text-ink'}>{money(value)}</dd>
        </div>
    );
    return (
        <div className="mt-3 grid gap-4 lg:grid-cols-2" data-testid="exchange-simulation">
            <section aria-labelledby="sim-current" className="rounded-card border border-line p-4">
                <h3 id="sim-current" className="text-sm font-semibold text-ink">{t('exchanges.sim.current')}</h3>
                <p className="text-xs text-ink-muted">{t('exchanges.sim.currentHelp')}</p>
                <dl className="mt-2 divide-y divide-line">
                    {row(t('orders.show.recapNetCommercial'), position.net_commercial)}
                    {row(t('orders.show.recapCollected'), position.collected)}
                    {row(t('orders.show.recapRefunded'), position.refunded)}
                    {row(t('orders.show.recapNetCollected'), position.net_collected)}
                    {row(t('exchanges.sim.outstanding'), position.outstanding)}
                    {row(t('orders.show.recapRefundObligation'), position.refund_obligation)}
                </dl>
            </section>
            <section aria-labelledby="sim-projected" aria-live="polite" className="rounded-card border border-dashed border-primary/50 bg-raised/40 p-4">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h3 id="sim-projected" className="text-sm font-semibold text-ink">{t('exchanges.sim.projected')}</h3>
                    <span className="rounded-full bg-warning-soft px-2.5 py-0.5 text-xs font-medium text-warning">{t('exchanges.sim.notRecorded')}</span>
                </div>
                {state === 'loading' && <p className="mt-2 text-sm text-ink-muted">{t('exchanges.sim.loading')}</p>}
                {state === 'error' && error && <p role="alert" className="mt-2 rounded-field bg-danger-soft px-3 py-2 text-sm text-danger">{error}</p>}
                {!sim && state === 'idle' && <p className="mt-2 text-sm text-ink-muted">{t('exchanges.sim.empty')}</p>}
                {sim && (
                    <>
                        <div className="mt-2 grid gap-3 sm:grid-cols-2">
                            <div>
                                <p className="text-xs font-medium text-ink-muted">{t('exchanges.returnedProducts')}</p>
                                <ul className="text-sm">{sim.returned.map((item) => <li key={item.sales_order_line_id} className="flex justify-between gap-2"><span dir="auto">{item.article} <span dir="ltr">× {formatQuantity(item.quantity)}</span></span>{money(item.value)}</li>)}</ul>
                            </div>
                            <div>
                                <p className="text-xs font-medium text-ink-muted">{t('exchanges.replacementProducts')}</p>
                                <ul className="text-sm">{sim.replacement.map((item) => <li key={item.product_variant_id} className="flex justify-between gap-2"><span dir="auto">{item.article} <span dir="ltr">× {formatQuantity(item.quantity)}</span></span>{money(item.value)}</li>)}</ul>
                            </div>
                        </div>
                        <dl className="mt-2 divide-y divide-line">
                            {row(t('exchanges.returnedValue'), sim.returned_total)}
                            {row(t('exchanges.sim.replacementValue'), sim.replacement_total)}
                            {row(D(sim.difference) < 0 ? t('exchanges.sim.differenceNegative') : t('exchanges.priceDifference'), sim.difference, true)}
                            {row(t('exchanges.sim.projectedNet'), sim.projected_net_commercial)}
                            {row(t('exchanges.sim.projectedOutstanding'), sim.projected_outstanding, true)}
                            {row(t('exchanges.sim.projectedRefund'), sim.projected_refund_obligation)}
                        </dl>
                        <p className="mt-2 text-xs text-ink-muted">{t('exchanges.sim.disclaimer')}</p>
                    </>
                )}
            </section>
        </div>
    );
}

export default function CreateExchange({
    order,
    policy,
    lines,
    canOverride,
    position,
    simulateUrl,
    searchUrl,
    submitUrl,
}: Props) {
    const { t } = useI18n();
    const [returnQty, setReturnQty] = useState<Record<number, string>>({});
    const [query, setQuery] = useState("");
    const debounced = useDebouncedValue(query.trim(), 250);
    const [results, setResults] = useState<Variant[]>([]);
    const [cart, setCart] = useState<(Variant & { quantity: string })[]>([]);
    const [searching, setSearching] = useState(false);
    const [sim, setSim] = useState<Simulation | null>(null);
    const [simState, setSimState] = useState<'idle' | 'loading' | 'error'>('idle');
    const [simError, setSimError] = useState<string | null>(null);
    const form = useForm({
        client_operation_id: newOperationId(),
        reason: "",
        disposition: policy.default_disposition || "restock",
        override_policy: false,
        override_reason: "",
        returned_items: [] as {
            sales_order_line_id: number;
            quantity: string;
        }[],
        replacement_items: [] as {
            product_variant_id: number;
            quantity: string;
        }[],
    });

    useEffect(() => {
        if (!debounced) {
            setResults([]);
            setSearching(false);
            return;
        }
        const controller = new AbortController();
        setSearching(true);
        void fetch(`${searchUrl}?search=${encodeURIComponent(debounced)}`, {
            headers: {
                Accept: "application/json",
                "X-Requested-With": "XMLHttpRequest",
            },
            signal: controller.signal,
        })
            .then((response) =>
                response.ok ? response.json() : Promise.reject(),
            )
            .then((payload: { data: Variant[] }) =>
                setResults(payload.data ?? []),
            )
            .catch(() => {
                if (!controller.signal.aborted) setResults([]);
            })
            .finally(() => {
                if (!controller.signal.aborted) setSearching(false);
            });
        return () => controller.abort();
    }, [debounced, searchUrl]);

    // Server-side simulation (authoritative amounts, nothing is written). Debounced on every change.
    const returnedPayload = lines.filter((line) => Number(returnQty[line.id] || 0) > 0).map((line) => ({ sales_order_line_id: line.id, quantity: returnQty[line.id] }));
    const replacementPayload = cart.filter((line) => Number(line.quantity || 0) > 0).map((line) => ({ product_variant_id: line.id, quantity: line.quantity }));
    const simKey = JSON.stringify([returnedPayload, replacementPayload]);
    useEffect(() => {
        if (!simulateUrl) return;
        if (returnedPayload.length === 0 && replacementPayload.length === 0) {
            setSim(null);
            setSimState('idle');
            setSimError(null);
            return;
        }
        const controller = new AbortController();
        setSimState('loading');
        const timer = window.setTimeout(() => {
            axios
                .post(simulateUrl, { returned_items: returnedPayload, replacement_items: replacementPayload }, { signal: controller.signal })
                .then(({ data }) => {
                    setSim(data.data);
                    setSimError(null);
                    setSimState('idle');
                })
                .catch((error) => {
                    if (controller.signal.aborted) return;
                    const errors = error?.response?.data?.errors;
                    setSim(null);
                    setSimError((errors ? (Object.values(errors).flat()[0] as string) : null) ?? error?.response?.data?.message ?? t('exchanges.sim.error'));
                    setSimState('error');
                });
        }, 250);
        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [simKey, simulateUrl]);

    const returnedTotal = lines.reduce(
        (sum, line) =>
            sum +
            (Number(line.total_incl_tax) / Number(line.quantity)) *
                Number(returnQty[line.id] || 0),
        0,
    );
    const newTotal = cart.reduce(
        (sum, line) =>
            sum +
            Number(line.unit_price_incl_tax || 0) * Number(line.quantity || 0),
        0,
    );
    const difference = newTotal - returnedTotal;
    const plannedRestock = (variantId: number) =>
        form.data.disposition === "restock"
            ? lines
                  .filter((line) => line.product_variant_id === variantId)
                  .reduce(
                      (sum, line) => sum + Number(returnQty[line.id] || 0),
                      0,
                  )
            : 0;
    const submit = () => {
        form.transform((data) => ({
            ...data,
            returned_items: lines
                .filter((line) => Number(returnQty[line.id] || 0) > 0)
                .map((line) => ({
                    sales_order_line_id: line.id,
                    quantity: returnQty[line.id],
                })),
            replacement_items: cart.map((line) => ({
                product_variant_id: line.id,
                quantity: line.quantity,
            })),
            // The server recomputes the figures and refuses the exchange if they differ from what was simulated.
            ...(sim ? { expected_difference: sim.difference } : {}),
        }));
        form.post(submitUrl);
    };

    return (
        <SalesLayout>
            <Head title={`${t("exchanges.exchange")} ${order.order_number}`} />
            <div className="mx-auto max-w-6xl space-y-6">
                <header>
                    <Link
                        href={`/sales/orders/${order.id}`}
                        className="text-sm text-ink-muted"
                    >
                        ← <bdi>{order.order_number}</bdi>
                    </Link>
                    <SandboxReturnsBadge kind="exchange" />
                    <h1 className="mt-1 text-2xl font-semibold text-ink">
                        {t("exchanges.exchangeItems")}
                    </h1>
                    <p className="text-sm text-ink-muted">
                        {t("exchanges.physicalReturnHelp")}
                    </p>
                </header>
                {!policy.enabled && (
                    <p className="rounded-field border border-danger/30 bg-danger-soft p-3 text-sm text-danger">
                        {t("returns.disabled")}
                    </p>
                )}
                {policy.enabled && !policy.within_policy && !canOverride && (
                    <p className="rounded-field border border-danger/30 bg-danger-soft p-3 text-sm text-danger">
                        {t("returns.deadlineExceeded")}
                    </p>
                )}

                <section className="surface-card p-5">
                    <h2 className="font-semibold text-ink">
                        1 — {t("returns.returnedItems")}
                    </h2>
                    <div className="mt-3 divide-y divide-line">
                        {lines.map((line) => (
                            <div
                                key={line.id}
                                className="grid items-center gap-3 py-3 sm:grid-cols-[1fr_repeat(3,100px)]"
                            >
                                <div>
                                    <p className="font-medium text-ink">
                                        {line.product_name}
                                        {line.variant_name
                                            ? ` — ${line.variant_name}`
                                            : ""}
                                    </p>
                                    <p className="text-xs text-ink-muted">
                                        {line.reference ??
                                            line.sku ??
                                            t("products.noReference")}
                                    </p>
                                </div>
                                <div className="text-xs text-ink-muted">
                                    {t("returns.column.purchased")}
                                    <br />
                                    <strong>
                                        {formatQuantity(line.quantity)}
                                    </strong>
                                </div>
                                <div className="text-xs text-ink-muted">
                                    {t("returns.column.returnable")}
                                    <br />
                                    <strong>
                                        {formatQuantity(line.returnable)}
                                    </strong>
                                </div>
                                <label className="text-xs text-ink-muted">
                                    {t("exchanges.quantityToReturn")}
                                    <input
                                        value={returnQty[line.id] ?? ""}
                                        onChange={(e) =>
                                            setReturnQty({
                                                ...returnQty,
                                                [line.id]: e.target.value,
                                            })
                                        }
                                        inputMode="decimal"
                                        className="control-input mt-1 w-full"
                                    />
                                </label>
                            </div>
                        ))}
                    </div>
                </section>

                <section className="surface-card p-5">
                    <h2 className="font-semibold text-ink">
                        2 — {t("exchanges.newItems")}
                    </h2>
                    <input
                        autoFocus
                        value={query}
                        onChange={(e) => setQuery(e.target.value)}
                        placeholder={t("exchanges.searchPlaceholder")}
                        className="control-input mt-3 w-full"
                    />
                    <div className="mt-2 divide-y divide-line rounded-field border border-line">
                        {searching && (
                            <p className="p-3 text-sm text-ink-muted">
                                {t("common.searching")}
                            </p>
                        )}
                        {results.map((variant) => (
                            <div
                                key={variant.id}
                                className="flex items-center justify-between gap-3 p-3 text-sm"
                            >
                                <div>
                                    <p className="font-medium">
                                        {variant.product_name}
                                        {variant.variant_name
                                            ? ` — ${variant.variant_name}`
                                            : ""}
                                    </p>
                                    <p className="text-xs text-ink-muted">
                                        {variant.reference ??
                                            variant.sku ??
                                            t("products.noReference")}{" "}
                                        · {t("exchanges.localStock")}{" "}
                                        {formatQuantity(
                                            variant.local_stock_available,
                                        )}
                                        {plannedRestock(variant.id) > 0
                                            ? ` + ${t("exchanges.plannedReturn")} ${formatQuantity(plannedRestock(variant.id))}`
                                            : ""}
                                    </p>
                                </div>
                                <div className="flex items-center gap-3">
                                    <span>
                                        {variant.unit_price_incl_tax
                                            ? formatMoney(
                                                  variant.unit_price_incl_tax,
                                                  order.currency_code,
                                              )
                                            : "—"}
                                    </span>
                                    <button
                                        type="button"
                                        disabled={
                                            variant.config_missing ||
                                            Number(
                                                variant.local_stock_available,
                                            ) +
                                                plannedRestock(variant.id) <=
                                                0 ||
                                            cart.some(
                                                (line) =>
                                                    line.id === variant.id,
                                            )
                                        }
                                        onClick={() => {
                                            setCart([
                                                ...cart,
                                                { ...variant, quantity: "1" },
                                            ]);
                                            setQuery("");
                                            setResults([]);
                                        }}
                                        className="rounded-field border border-line-strong px-3 py-2 disabled:opacity-40"
                                    >
                                        {t("common.add")}
                                    </button>
                                </div>
                            </div>
                        ))}
                    </div>
                    <div className="mt-4 space-y-2">
                        {cart.map((line) => (
                            <div
                                key={line.id}
                                className="grid items-center gap-3 rounded-field bg-raised p-3 sm:grid-cols-[1fr_120px_auto]"
                            >
                                <span>{line.product_name}</span>
                                <input
                                    value={line.quantity}
                                    onChange={(e) =>
                                        setCart(
                                            cart.map((item) =>
                                                item.id === line.id
                                                    ? {
                                                          ...item,
                                                          quantity:
                                                              e.target.value,
                                                      }
                                                    : item,
                                            ),
                                        )
                                    }
                                    className="control-input"
                                />
                                <button
                                    type="button"
                                    onClick={() =>
                                        setCart(
                                            cart.filter(
                                                (item) => item.id !== line.id,
                                            ),
                                        )
                                    }
                                    className="text-danger"
                                >
                                    {t("common.remove")}
                                </button>
                            </div>
                        ))}
                    </div>
                </section>

                <section className="surface-card p-5">
                    <h2 className="font-semibold text-ink">
                        3 — {t("exchanges.summary")}
                    </h2>
                    {simulateUrl && position ? (
                        <SimulationPanel position={position} sim={sim} state={simState} error={simError} currency={order.currency_code} />
                    ) : (
                    <dl className="mt-3 grid gap-3 sm:grid-cols-3">
                            <div>
                                <dt className="text-sm text-ink-muted">
                                    {t("exchanges.returnedValue")}
                                </dt>
                                <dd className="font-semibold">
                                    {formatMoney(
                                        returnedTotal,
                                        order.currency_code,
                                    )}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-sm text-ink-muted">
                                    {t("exchanges.newItems")}
                                </dt>
                                <dd className="font-semibold">
                                    {formatMoney(newTotal, order.currency_code)}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-sm text-ink-muted">
                                    {difference > 0
                                        ? t("exchanges.differenceDue")
                                        : difference < 0
                                          ? t("exchanges.toRefund")
                                          : t("exchanges.balance")}
                                </dt>
                                <dd className="text-lg font-bold text-primary">
                                    {formatMoney(
                                        Math.abs(difference),
                                        order.currency_code,
                                    )}
                                </dd>
                            </div>
                        </dl>
                        )}
                    <div className="mt-4 grid gap-3 sm:grid-cols-2">
                        <label className="text-sm text-ink-muted">
                            {t("returns.reason")}
                            <input
                                value={form.data.reason}
                                onChange={(e) =>
                                    form.setData("reason", e.target.value)
                                }
                                className="control-input mt-1 w-full"
                            />
                        </label>
                        <label className="text-sm text-ink-muted">
                            {t("returns.disposition")}
                            <select
                                value={form.data.disposition}
                                onChange={(e) =>
                                    form.setData("disposition", e.target.value)
                                }
                                className="control-select mt-1 w-full"
                            >
                                <option value="restock">
                                    {t("exchanges.restock")}
                                </option>
                                <option value="damaged">
                                    {t("returns.damagedDisposition")}
                                </option>
                            </select>
                        </label>
                    </div>
                    {!policy.within_policy && canOverride && (
                        <div className="mt-3">
                            <label className="text-sm">
                                <input
                                    type="checkbox"
                                    checked={form.data.override_policy}
                                    onChange={(e) =>
                                        form.setData(
                                            "override_policy",
                                            e.target.checked,
                                        )
                                    }
                                />{" "}
                                {t("exchanges.managerOverride")}
                            </label>
                            {form.data.override_policy && (
                                <input
                                    value={form.data.override_reason}
                                    onChange={(e) =>
                                        form.setData(
                                            "override_reason",
                                            e.target.value,
                                        )
                                    }
                                    placeholder={t("exchanges.reasonRequired")}
                                    className="control-input mt-2 w-full"
                                />
                            )}
                        </div>
                    )}
                    {Object.values(form.errors).map(
                        (error) =>
                            error && (
                                <p
                                    key={error}
                                    className="mt-2 text-sm text-danger"
                                >
                                    {error}
                                </p>
                            ),
                    )}
                    <div className="mt-5 flex justify-end gap-2">
                        <Link
                            href={`/sales/orders/${order.id}`}
                            className="rounded-field border border-line-strong px-4 py-2"
                        >
                            {t("common.cancel")}
                        </Link>
                        <Button
                            disabled={
                                returnedTotal <= 0 ||
                                newTotal <= 0 ||
                                !policy.enabled ||
                                (!!simulateUrl && (simState !== 'idle' || sim === null))
                            }
                            loading={form.processing}
                            onClick={submit}
                        >
                            {t("exchanges.create")}
                        </Button>
                    </div>
                </section>
            </div>
        </SalesLayout>
    );
}
