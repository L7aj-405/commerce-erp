import { Alert } from '@/components/ui/Alert';
import { Button, ButtonLink } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { Checkbox, SelectField, TextAreaField, TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { SearchableSelect } from '@/components/ui/SearchableSelect';
import type { SelectOption } from '@/components/ui/SearchableSelect';
import { Badge } from '@/components/ui/StatusBadge';
import { TablePager, TableShell } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import { useI18n } from '@/i18n';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { formatQuantity } from '@/utils/format';
import { editablePrice, normalizePriceInput } from '@/utils/purchaseOrderPricing';
import { newOperationId } from '@/utils/uuid';
import { Head, useForm } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';
import type { FormEvent } from 'react';

type Named = { id: number; name: string };
type Warehouse = { id: number; name: string; code: string | null };
type Variant = { id: number; sku: string | null; label: string | null; product_name: string | null };
type Rule = {
    id: number;
    warehouse: Warehouse | null;
    variant: Variant;
    min_quantity: string;
    max_quantity: string;
    preferred_supplier: Named | null;
    active: boolean;
};
type Proposal = {
    rule_id: number;
    warehouse: Warehouse | null;
    variant: Variant;
    min_quantity: string;
    max_quantity: string;
    on_hand: string;
    reserved: string;
    available: string;
    incoming: string;
    projected: string;
    suggested_quantity: string;
    supplier: Named | null;
};
type LinkData = { url: string | null; label: string; active: boolean };
type Props = {
    rules: { data: Rule[]; links: LinkData[]; from?: number | null; to?: number | null; total?: number };
    proposals: Proposal[];
    filters: { warehouse_id?: string | number };
    warehouses: Warehouse[];
    suppliers: Named[];
    store_id: number | null;
    can: { manage_rules: boolean; create_requests: boolean };
};
type ProposalEdit = { selected?: boolean; quantity?: string; supplier_id?: string };

const variantLabel = (variant: Variant) => [variant.product_name, variant.label].filter(Boolean).join(' · ') || `#${variant.id}`;

export default function ReplenishmentIndex({ rules, proposals, filters, warehouses, suppliers, store_id, can }: Props) {
    const { t } = useI18n();
    const query = { warehouse_id: filters.warehouse_id ? String(filters.warehouse_id) : undefined };
    const f = useQueryFilters('/procurement/replenishment', query, { keys: ['warehouse_id'] });
    const [editedRule, setEditedRule] = useState<Rule | 'new' | null>(null);
    const [deletedRule, setDeletedRule] = useState<Rule | null>(null);
    const [manual, setManual] = useState(false);
    const canRequest = can.create_requests && store_id !== null;

    return (
        <ProcurementLayout>
            <Head title={t('repl.title')} />
            <PageHeader
                title={t('repl.title')}
                description={t('repl.description')}
                actions={
                    <>
                        <ButtonLink href="/procurement/purchase-requests" variant="secondary">
                            {t('preq.title')}
                        </ButtonLink>
                        {can.manage_rules && (
                            <Button type="button" variant="secondary" onClick={() => setEditedRule('new')}>
                                {t('repl.rules.new')}
                            </Button>
                        )}
                        {canRequest && (
                            <Button type="button" onClick={() => setManual(true)}>
                                {t('repl.manual.title')}
                            </Button>
                        )}
                    </>
                }
            />

            {can.create_requests && store_id === null && (
                <Alert tone="warning" className="mb-4">
                    {t('repl.noStore')}
                </Alert>
            )}

            <div className="mb-4 max-w-xs">
                <SelectField label={t('repl.warehouse')} value={query.warehouse_id ?? ''} onChange={(e) => f.set('warehouse_id', e.target.value || undefined)}>
                    <option value="">{t('repl.allWarehouses')}</option>
                    {warehouses.map((warehouse) => (
                        <option key={warehouse.id} value={warehouse.id}>
                            {warehouse.name}
                        </option>
                    ))}
                </SelectField>
            </div>

            <Proposals proposals={proposals} suppliers={suppliers} canRequest={canRequest} busy={f.loading} />

            <h2 className="mb-2 mt-8 text-sm font-semibold text-ink">{t('repl.rules.title')}</h2>
            <TableShell
                label={t('repl.rules.title')}
                state={rules.data.length === 0 ? 'empty' : 'ready'}
                busy={f.loading}
                emptyTitle={t('repl.rules.empty')}
                footer={rules.data.length === 0 ? undefined : <TablePager links={rules.links} from={rules.from} to={rules.to} total={rules.total} />}
            >
                <table className="erp-table min-w-[760px] text-sm">
                    <thead>
                        <tr>
                            <th className="px-4 py-3">{t('purchaseOrders.article')}</th>
                            <th className="px-4 py-3">{t('repl.warehouse')}</th>
                            <th className="num px-4 py-3">{t('repl.min')}</th>
                            <th className="num px-4 py-3">{t('repl.max')}</th>
                            <th className="px-4 py-3">{t('repl.preferredSupplier')}</th>
                            <th className="px-4 py-3">{t('common.status')}</th>
                            {can.manage_rules && <th className="px-4 py-3">{t('common.actions')}</th>}
                        </tr>
                    </thead>
                    <tbody>
                        {rules.data.map((rule) => (
                            <tr key={rule.id}>
                                <td className="px-4 py-3">
                                    <span className="font-medium text-ink">{variantLabel(rule.variant)}</span>
                                    {rule.variant.sku && <bdi className="block text-xs text-ink-muted">{rule.variant.sku}</bdi>}
                                </td>
                                <td className="px-4 py-3 text-ink-muted">{rule.warehouse?.name ?? '—'}</td>
                                <td className="num px-4 py-3">{formatQuantity(rule.min_quantity)}</td>
                                <td className="num px-4 py-3">{formatQuantity(rule.max_quantity)}</td>
                                <td className="px-4 py-3 text-ink-muted">{rule.preferred_supplier?.name ?? '—'}</td>
                                <td className="px-4 py-3">
                                    <Badge variant={rule.active ? 'success' : 'neutral'}>{t(rule.active ? 'status.active' : 'status.inactive')}</Badge>
                                </td>
                                {can.manage_rules && (
                                    <td className="px-4 py-3">
                                        <div className="flex gap-2">
                                            <Button type="button" size="sm" variant="ghost" onClick={() => setEditedRule(rule)}>
                                                {t('common.edit')}
                                            </Button>
                                            <Button type="button" size="sm" variant="ghost" onClick={() => setDeletedRule(rule)}>
                                                {t('common.remove')}
                                            </Button>
                                        </div>
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </TableShell>

            {editedRule !== null && can.manage_rules && (
                <RuleDialog rule={editedRule === 'new' ? null : editedRule} warehouses={warehouses} suppliers={suppliers} onClose={() => setEditedRule(null)} />
            )}
            {deletedRule !== null && can.manage_rules && <DeleteRuleDialog rule={deletedRule} onClose={() => setDeletedRule(null)} />}
            {manual && canRequest && <ManualRequestDialog warehouses={warehouses} suppliers={suppliers} onClose={() => setManual(false)} />}
        </ProcurementLayout>
    );
}

function Proposals({ proposals, suppliers, canRequest, busy }: { proposals: Proposal[]; suppliers: Named[]; canRequest: boolean; busy: boolean }) {
    const { t } = useI18n();
    const [edits, setEdits] = useState<Record<number, ProposalEdit>>({});
    const form = useForm({ notes: '' });
    const errors = form.errors as Record<string, string>;
    const quantityOf = (p: Proposal) => edits[p.rule_id]?.quantity ?? editablePrice(p.suggested_quantity);
    const supplierOf = (p: Proposal) => edits[p.rule_id]?.supplier_id ?? (p.supplier ? String(p.supplier.id) : '');
    const selected = proposals.filter((p) => edits[p.rule_id]?.selected);
    const allSelected = proposals.length > 0 && selected.length === proposals.length;

    const patch = (ruleId: number, values: ProposalEdit) => setEdits((current) => ({ ...current, [ruleId]: { ...current[ruleId], ...values } }));
    const select = (ids: number[], value: boolean) => {
        // Server errors are indexed by position in the selection.
        form.clearErrors();
        setEdits((current) => ids.reduce((next, id) => ({ ...next, [id]: { ...next[id], selected: value } }), current));
    };

    const submit = () => {
        form.transform((data) => ({
            source: 'reorder',
            notes: data.notes || null,
            lines: selected.map((p) => ({
                product_variant_id: p.variant.id,
                warehouse_id: p.warehouse?.id ?? null,
                quantity: normalizePriceInput(quantityOf(p)),
                suggested_supplier_id: supplierOf(p) ? Number(supplierOf(p)) : null,
                replenishment_rule_id: p.rule_id,
            })),
        }));
        form.post('/procurement/purchase-requests', { preserveScroll: true });
    };

    return (
        <>
            <h2 className="mb-2 text-sm font-semibold text-ink">{t('repl.proposals.title')}</h2>
            {Object.keys(errors).length > 0 && (
                <Alert tone="danger" className="mb-3">
                    {[...new Set(Object.values(errors))].join(' ')}
                </Alert>
            )}
            <TableShell label={t('repl.proposals.title')} state={proposals.length === 0 ? 'empty' : 'ready'} busy={busy} emptyTitle={t('repl.proposals.empty')}>
                <table className="erp-table min-w-[1040px] text-sm">
                    <thead>
                        <tr>
                            {canRequest && (
                                <th className="px-4 py-3">
                                    <input
                                        type="checkbox"
                                        className="size-[18px] cursor-pointer accent-primary"
                                        aria-label={t('repl.proposals.selectAll')}
                                        checked={allSelected}
                                        onChange={(e) => select(proposals.map((p) => p.rule_id), e.target.checked)}
                                    />
                                </th>
                            )}
                            <th className="px-4 py-3">{t('purchaseOrders.article')}</th>
                            <th className="px-4 py-3">{t('repl.warehouse')}</th>
                            <th className="num px-4 py-3">{t('repl.minMax')}</th>
                            <th className="num px-4 py-3">{t('repl.available')}</th>
                            <th className="num px-4 py-3">{t('repl.incoming')}</th>
                            <th className="num px-4 py-3">{t('repl.projected')}</th>
                            <th className="px-4 py-3">{t('repl.toOrder')}</th>
                            <th className="px-4 py-3">{t('purchaseOrders.supplier')}</th>
                        </tr>
                    </thead>
                    <tbody>
                        {proposals.map((p) => {
                            const index = selected.indexOf(p);
                            const lineError = index < 0 ? undefined : Object.entries(errors).find(([key]) => key.startsWith(`lines.${index}.`))?.[1];
                            const name = variantLabel(p.variant);

                            return (
                                <tr key={p.rule_id}>
                                    {canRequest && (
                                        <td className="px-4 py-3">
                                            <input
                                                type="checkbox"
                                                className="size-[18px] cursor-pointer accent-primary"
                                                aria-label={`${t('repl.proposals.select')} ${name}`}
                                                checked={index >= 0}
                                                onChange={(e) => select([p.rule_id], e.target.checked)}
                                            />
                                        </td>
                                    )}
                                    <td className="px-4 py-3">
                                        <span className="font-medium text-ink">{name}</span>
                                        {p.variant.sku && <bdi className="block text-xs text-ink-muted">{p.variant.sku}</bdi>}
                                        {lineError && <span className="block text-xs text-danger">{lineError}</span>}
                                    </td>
                                    <td className="px-4 py-3 text-ink-muted">{p.warehouse?.name ?? '—'}</td>
                                    <td className="num px-4 py-3 whitespace-nowrap">
                                        <bdi>
                                            {formatQuantity(p.min_quantity)} / {formatQuantity(p.max_quantity)}
                                        </bdi>
                                    </td>
                                    <td className="num px-4 py-3">{formatQuantity(p.available)}</td>
                                    <td className="num px-4 py-3">{formatQuantity(p.incoming)}</td>
                                    <td className="num px-4 py-3">{formatQuantity(p.projected)}</td>
                                    <td className="px-4 py-3">
                                        {canRequest ? (
                                            <input
                                                className="control-input h-10 w-28 px-3"
                                                inputMode="decimal"
                                                aria-label={`${t('repl.toOrder')} ${name}`}
                                                value={quantityOf(p)}
                                                onChange={(e) => patch(p.rule_id, { quantity: e.target.value })}
                                            />
                                        ) : (
                                            <span className="tabular-nums">{formatQuantity(p.suggested_quantity)}</span>
                                        )}
                                    </td>
                                    <td className="px-4 py-3">
                                        {canRequest ? (
                                            <select
                                                className="control-select h-10 min-w-40"
                                                aria-label={`${t('purchaseOrders.supplier')} ${name}`}
                                                value={supplierOf(p)}
                                                onChange={(e) => patch(p.rule_id, { supplier_id: e.target.value })}
                                            >
                                                <option value="">{t('repl.noSupplier')}</option>
                                                {p.supplier && !suppliers.some((s) => s.id === p.supplier?.id) && <option value={p.supplier.id}>{p.supplier.name}</option>}
                                                {suppliers.map((s) => (
                                                    <option key={s.id} value={s.id}>
                                                        {s.name}
                                                    </option>
                                                ))}
                                            </select>
                                        ) : (
                                            <span className="text-ink-muted">{p.supplier?.name ?? '—'}</span>
                                        )}
                                    </td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </TableShell>
            {canRequest && proposals.length > 0 && (
                <div className="mt-3 flex flex-wrap items-end justify-between gap-3">
                    <TextAreaField label={t('purchaseOrders.notes')} maxLength={2000} className="w-full sm:max-w-md" value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
                    <Button type="button" loading={form.processing} disabled={selected.length === 0} onClick={submit}>
                        {t('repl.proposals.createRequest')}
                    </Button>
                </div>
            )}
        </>
    );
}

function RuleDialog({ rule, warehouses, suppliers, onClose }: { rule: Rule | null; warehouses: Warehouse[]; suppliers: Named[]; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({
        warehouse_id: rule?.warehouse ? String(rule.warehouse.id) : '',
        variant: rule?.variant ?? (null as Variant | null),
        min_quantity: rule ? editablePrice(rule.min_quantity) : '',
        max_quantity: rule ? editablePrice(rule.max_quantity) : '',
        preferred_supplier_id: rule?.preferred_supplier ? String(rule.preferred_supplier.id) : '',
        active: rule?.active ?? true,
    });
    const errors = form.errors as Record<string, string>;
    const formId = 'repl-rule-form';
    // Quantity format errors are not keyed by field: show whatever no input displays.
    const shown = ['warehouse_id', 'product_variant_id', 'min_quantity', 'max_quantity', 'preferred_supplier_id'];
    const otherErrors = Object.entries(errors)
        .filter(([key]) => !shown.includes(key))
        .map(([, message]) => message);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            warehouse_id: data.warehouse_id,
            product_variant_id: data.variant?.id ?? null,
            min_quantity: normalizePriceInput(data.min_quantity),
            max_quantity: normalizePriceInput(data.max_quantity),
            preferred_supplier_id: data.preferred_supplier_id || null,
            active: data.active,
        }));
        const options = { preserveScroll: true, onSuccess: onClose };
        if (rule) form.put(`/procurement/replenishment/rules/${rule.id}`, options);
        else form.post('/procurement/replenishment/rules', options);
    };

    return (
        <Dialog
            open
            onClose={onClose}
            size="md"
            title={t(rule ? 'repl.rules.edit' : 'repl.rules.new')}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} loading={form.processing}>
                        {t('common.save')}
                    </Button>
                </div>
            }
        >
            <form id={formId} onSubmit={submit} className="grid gap-4 px-4 py-4 sm:grid-cols-2 sm:px-6">
                {otherErrors.length > 0 && (
                    <div className="sm:col-span-2">
                        <Alert tone="danger">{otherErrors.join(' ')}</Alert>
                    </div>
                )}
                <div className="sm:col-span-2">
                    <VariantPicker value={form.data.variant} error={errors.product_variant_id} onSelect={(variant) => form.setData('variant', variant)} />
                </div>
                <SelectField
                    label={t('repl.warehouse')}
                    required
                    className="sm:col-span-2"
                    value={form.data.warehouse_id}
                    onChange={(e) => form.setData('warehouse_id', e.target.value)}
                    error={errors.warehouse_id}
                >
                    <option value="">{t('repl.chooseWarehouse')}</option>
                    {warehouses.map((warehouse) => (
                        <option key={warehouse.id} value={warehouse.id}>
                            {warehouse.name}
                        </option>
                    ))}
                </SelectField>
                <TextField label={t('repl.min')} inputMode="decimal" required value={form.data.min_quantity} onChange={(e) => form.setData('min_quantity', e.target.value)} error={errors.min_quantity} />
                <TextField label={t('repl.max')} inputMode="decimal" required value={form.data.max_quantity} onChange={(e) => form.setData('max_quantity', e.target.value)} error={errors.max_quantity} />
                <SelectField
                    label={t('repl.preferredSupplier')}
                    className="sm:col-span-2"
                    value={form.data.preferred_supplier_id}
                    onChange={(e) => form.setData('preferred_supplier_id', e.target.value)}
                    error={errors.preferred_supplier_id}
                >
                    <option value="">{t('repl.noSupplier')}</option>
                    {rule?.preferred_supplier && !suppliers.some((s) => s.id === rule.preferred_supplier?.id) && (
                        <option value={rule.preferred_supplier.id}>{rule.preferred_supplier.name}</option>
                    )}
                    {suppliers.map((s) => (
                        <option key={s.id} value={s.id}>
                            {s.name}
                        </option>
                    ))}
                </SelectField>
                <Checkbox label={t('repl.rules.active')} checked={form.data.active} onChange={(e) => form.setData('active', e.target.checked)} />
            </form>
        </Dialog>
    );
}

function DeleteRuleDialog({ rule, onClose }: { rule: Rule; onClose: () => void }) {
    const { t } = useI18n();
    const form = useForm({});
    const errors = Object.values(form.errors as Record<string, string>);

    return (
        <Dialog
            open
            danger
            onClose={onClose}
            size="sm"
            title={t('repl.rules.deleteTitle')}
            description={t('repl.rules.deleteHint')}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" data-autofocus onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button
                        type="button"
                        variant="danger-solid"
                        loading={form.processing}
                        onClick={() => form.delete(`/procurement/replenishment/rules/${rule.id}`, { preserveScroll: true, onSuccess: onClose })}
                    >
                        {t('common.remove')}
                    </Button>
                </div>
            }
        >
            <p className="px-4 py-4 text-sm text-ink sm:px-6">
                {variantLabel(rule.variant)} · {rule.warehouse?.name ?? '—'}
            </p>
            {errors.length > 0 && (
                <p role="alert" className="px-4 pb-4 text-sm text-danger sm:px-6">
                    {errors.join(' ')}
                </p>
            )}
        </Dialog>
    );
}

type ManualLine = { key: string; variant: Variant | null; warehouse_id: string; quantity: string; supplier_id: string };

function ManualRequestDialog({ warehouses, suppliers, onClose }: { warehouses: Warehouse[]; suppliers: Named[]; onClose: () => void }) {
    const { t } = useI18n();
    const emptyLine = (): ManualLine => ({
        key: newOperationId(),
        variant: null,
        warehouse_id: warehouses.length === 1 ? String(warehouses[0]!.id) : '',
        quantity: '1',
        supplier_id: '',
    });
    const form = useForm({ notes: '', lines: [emptyLine()] });
    const errors = form.errors as Record<string, string>;
    const lines: ManualLine[] = form.data.lines;
    const formId = 'repl-manual-form';
    const generalErrors = Object.entries(errors)
        .filter(([key]) => !key.startsWith('lines.'))
        .map(([, message]) => message);

    const patch = (key: string, values: Partial<ManualLine>) =>
        form.setData((data) => ({ ...data, lines: data.lines.map((line: ManualLine) => (line.key === key ? { ...line, ...values } : line)) }));

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            source: 'manual',
            notes: data.notes || null,
            lines: data.lines.map((line: ManualLine) => ({
                product_variant_id: line.variant?.id ?? null,
                warehouse_id: line.warehouse_id,
                quantity: normalizePriceInput(line.quantity),
                suggested_supplier_id: line.supplier_id || null,
            })),
        }));
        form.post('/procurement/purchase-requests', { preserveScroll: true });
    };

    return (
        <Dialog
            open
            onClose={onClose}
            title={t('repl.manual.title')}
            description={t('repl.manual.hint')}
            dismissible={!form.processing}
            footer={
                <div className="flex justify-end gap-2">
                    <Button type="button" variant="secondary" onClick={onClose} disabled={form.processing}>
                        {t('common.cancel')}
                    </Button>
                    <Button type="submit" form={formId} loading={form.processing}>
                        {t('repl.proposals.createRequest')}
                    </Button>
                </div>
            }
        >
            <form id={formId} onSubmit={submit} className="space-y-4 px-4 py-4 sm:px-6">
                {generalErrors.length > 0 && <Alert tone="danger">{generalErrors.join(' ')}</Alert>}
                <ul className="space-y-4">
                    {lines.map((line, index) => {
                        const error = (field: string) => errors[`lines.${index}.${field}`];

                        return (
                            <li key={line.key} className="grid gap-3 border-b border-line pb-4 sm:grid-cols-3">
                                <div className="sm:col-span-3">
                                    <VariantPicker value={line.variant} error={error('product_variant_id')} onSelect={(variant) => patch(line.key, { variant })} />
                                </div>
                                <SelectField label={t('repl.warehouse')} required value={line.warehouse_id} onChange={(e) => patch(line.key, { warehouse_id: e.target.value })} error={error('warehouse_id')}>
                                    <option value="">{t('repl.chooseWarehouse')}</option>
                                    {warehouses.map((warehouse) => (
                                        <option key={warehouse.id} value={warehouse.id}>
                                            {warehouse.name}
                                        </option>
                                    ))}
                                </SelectField>
                                <TextField label={t('purchaseOrders.quantity')} inputMode="decimal" required value={line.quantity} onChange={(e) => patch(line.key, { quantity: e.target.value })} error={error('quantity')} />
                                <SelectField label={t('purchaseOrders.supplier')} value={line.supplier_id} onChange={(e) => patch(line.key, { supplier_id: e.target.value })} error={error('suggested_supplier_id')}>
                                    <option value="">{t('repl.noSupplier')}</option>
                                    {suppliers.map((s) => (
                                        <option key={s.id} value={s.id}>
                                            {s.name}
                                        </option>
                                    ))}
                                </SelectField>
                                {lines.length > 1 && (
                                    <div className="sm:col-span-3">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            onClick={() => {
                                                form.clearErrors();
                                                form.setData((data) => ({ ...data, lines: data.lines.filter((other: ManualLine) => other.key !== line.key) }));
                                            }}
                                        >
                                            {t('common.remove')}
                                        </Button>
                                    </div>
                                )}
                            </li>
                        );
                    })}
                </ul>
                <Button type="button" size="sm" variant="secondary" onClick={() => form.setData('lines', [...lines, emptyLine()])}>
                    {t('po.form.addLine')}
                </Button>
                <TextAreaField label={t('purchaseOrders.notes')} maxLength={2000} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} />
            </form>
        </Dialog>
    );
}

const toOption = (variant: Variant): SelectOption => ({ value: String(variant.id), label: variantLabel(variant), description: variant.sku ?? undefined });

/** Debounced article search on the purchase-order picker endpoint (active articles, min 2 characters). */
function VariantPicker({ value, error, onSelect }: { value: Variant | null; error?: string; onSelect: (variant: Variant | null) => void }) {
    const { t } = useI18n();
    const [query, setQuery] = useState('');
    const [hits, setHits] = useState<Variant[]>([]);
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        const term = query.trim();
        setHits([]);
        setFailed(false);
        if (term.length < 2) {
            setLoading(false);
            return;
        }
        const controller = new AbortController();
        setLoading(true);
        const timer = window.setTimeout(async () => {
            try {
                const response = await fetch(`/procurement/purchase-orders/variant-search?${new URLSearchParams({ q: term })}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                if (!response.ok) throw new Error(String(response.status));
                const json = (await response.json()) as { data?: Variant[] };
                setHits(json.data ?? []);
            } catch (caught) {
                if ((caught as { name?: string }).name === 'AbortError') return;
                setFailed(true);
            } finally {
                if (!controller.signal.aborted) setLoading(false);
            }
        }, 250);
        return () => {
            controller.abort();
            window.clearTimeout(timer);
        };
    }, [query]);

    const options = useMemo(() => {
        const list = hits.map(toOption);
        if (value && !list.some((option) => option.value === String(value.id))) list.unshift(toOption(value));
        return list;
    }, [hits, value]);

    return (
        <SearchableSelect
            label={t('purchaseOrders.article')}
            required
            options={options}
            value={value ? String(value.id) : null}
            onChange={(next) => {
                const hit = hits.find((candidate) => String(candidate.id) === next);
                onSelect(next === null || !hit ? null : { id: hit.id, sku: hit.sku, label: hit.label, product_name: hit.product_name });
            }}
            onQueryChange={setQuery}
            loading={loading}
            placeholder={t('po.form.searchPlaceholder')}
            emptyLabel={failed ? t('po.form.searchError') : query.trim().length < 2 ? t('po.form.searchMin') : t('po.form.searchEmpty')}
            error={error}
        />
    );
}
