import { Button, ButtonLink } from '@/components/ui/Button';
import { SelectField, TextField } from '@/components/ui/form';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import ApplicationShell from '@/layouts/ApplicationShell';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent, ReactNode } from 'react';

type Effective<T> = { value: T; source: string; inherited_value?: T };
type Option = { value: string; label: string };
type Purchasing = { supplier_invoices: boolean | null; supplier_invoices_effective: boolean; approval_threshold: string | null; count_quantity_threshold: string | null; count_value_threshold: string | null; currency: string };
type Props = {
    organization: { id: number; name: string };
    policies: {
        invoicing: { individual: Effective<string>; company: Effective<string>; deposit_percent: Effective<string>; timing: Effective<string> };
        payment_terms: { sales_order_days: Effective<number>; invoice_days: Effective<number> };
        credit: { enforcement: 'off' | 'warn' | 'block'; deduct_advances: boolean };
        delivery: { partial_delivery_notes: Effective<boolean> };
        invoicing_modes: { partial_invoices: Effective<boolean>; consolidated_invoices: Effective<boolean> };
    };
    stored: { individual: string | null; company: string | null; deposit_percent: string | null; timing: string | null };
    options: { requirements: Option[]; timings: Option[] };
    returns: { organization: Record<string, unknown>; store: { id: number; name: string } | null; resolved: Record<string, unknown> | null };
    purchasing: Purchasing | null;
    overrides: { id: number; display_name: string; type: string; invoicing_policy: string | null; invoice_timing: string | null; min_deposit_percent: string | null; payment_term_days: number | null; credit_enabled: number | boolean; credit_limit: string | null }[];
    history: { id: number; event: string; at: string; actor: string | null; old: unknown; new: unknown }[];
    can: { updateInvoicing: boolean; updateTerms: boolean };
};

const SECTIONS = ['general', 'invoicing', 'delivery', 'payments', 'purchasing', 'returns', 'pricing', 'customers', 'history'] as const;
type Section = (typeof SECTIONS)[number];

type SectionField = { key: string; label: string; help: string; effective: Effective<boolean> };

/** CP-03..CP-06 organization switches: tri-state (inherit platform default / allow / refuse), audited with a reason. */
function SectionForm({ section, fields, canEdit }: { section: 'delivery' | 'invoicing_modes'; fields: SectionField[]; canEdit: boolean }) {
    const { t } = useI18n();
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const [values, setValues] = useState<Record<string, string>>(() => Object.fromEntries(fields.map((f) => [f.key, f.effective.source === 'platform' ? '' : f.effective.value ? '1' : '0'])));
    const [reason, setReason] = useState('');
    const submit = (e: FormEvent) => {
        e.preventDefault();
        const payload: Record<string, string | boolean | null> = { reason };
        fields.forEach((f) => { payload[f.key] = values[f.key] === '' ? null : values[f.key] === '1'; });
        router.put(`/settings/commercial-policies/section/${section}`, payload, { preserveScroll: true, onSuccess: () => setReason('') });
    };
    return (
        <form onSubmit={submit} className="space-y-3">
            {fields.map((f) => (
                <div key={f.key}>
                    <SelectField label={f.label} value={values[f.key]} disabled={!canEdit} error={errors[f.key]} onChange={(e) => setValues({ ...values, [f.key]: e.target.value })}>
                        <option value="">{t('cp.inherit')} — {t('cp.refused')}</option>
                        <option value="1">{t('cp.allowed')}</option>
                        <option value="0">{t('cp.refused')}</option>
                    </SelectField>
                    <p className="mt-1 text-[12px] text-ink-muted">{f.help} · {t('cp.effective')} : <strong>{t(f.effective.value ? 'cp.allowed' : 'cp.refused')}</strong> ({t(`cp.source.${f.effective.source}` as TranslationKey)})</p>
                </div>
            ))}
            {errors[section] && <p role="alert" className="text-[13px] text-danger">{errors[section]}</p>}
            {canEdit ? (
                <>
                    <TextField label={t('cp.reason')} value={reason} error={errors.reason} required onChange={(e) => setReason(e.target.value)} />
                    <p className="text-[12px] text-ink-muted">{t('cp.notRetroactive')}</p>
                    <Button type="submit">{t('common.save')}</Button>
                </>
            ) : (
                <p role="note" className="text-[13px] text-ink-muted">{t('cp.readOnly')}</p>
            )}
        </form>
    );
}

/** PUR-03 purchasing policies: each one is saved on its own, with its own audited reason. */
function PurchasingForms({ purchasing }: { purchasing: Purchasing }) {
    const { t } = useI18n();
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const [invoices, setInvoices] = useState(purchasing.supplier_invoices === null ? '' : purchasing.supplier_invoices ? '1' : '0');
    const [threshold, setThreshold] = useState(purchasing.approval_threshold ?? '');
    const [reasons, setReasons] = useState({ invoices: '', threshold: '' });
    const [sent, setSent] = useState<'invoices' | 'threshold' | null>(null);
    const save = (form: 'invoices' | 'threshold', payload: Record<string, string | boolean | null>) => (e: FormEvent) => {
        e.preventDefault();
        setSent(form);
        router.put('/settings/commercial-policies/purchasing', { ...payload, reason: reasons[form] }, { preserveScroll: true, onSuccess: () => setReasons((r) => ({ ...r, [form]: '' })) });
    };
    return (
        <>
            <form onSubmit={save('invoices', { supplier_invoices_enabled: invoices === '' ? null : invoices === '1' })} className="space-y-3">
                <SelectField label={t('cp.purchasing.invoices')} value={invoices} error={errors.supplier_invoices_enabled} onChange={(e) => setInvoices(e.target.value)}>
                    <option value="">{t('cp.purchasing.invoices.platform')}</option>
                    <option value="1">{t('cp.purchasing.invoices.on')}</option>
                    <option value="0">{t('cp.purchasing.invoices.off')}</option>
                </SelectField>
                <p className="text-[12px] text-ink-muted">
                    {t('cp.purchasing.invoicesHelp')} · {t('cp.effective')} : <strong>{t(purchasing.supplier_invoices_effective ? 'cp.purchasing.invoices.on' : 'cp.purchasing.invoices.off')}</strong>
                </p>
                <TextField label={t('cp.reason')} value={reasons.invoices} error={sent === 'invoices' ? errors.reason : undefined} required onChange={(e) => setReasons({ ...reasons, invoices: e.target.value })} />
                <Button type="submit">{t('common.save')}</Button>
            </form>
            <form onSubmit={save('threshold', { purchase_approval_threshold: threshold.trim() === '' ? null : threshold.trim() })} className="space-y-3 border-t border-line pt-3">
                <TextField label={`${t('cp.purchasing.threshold')} (${purchasing.currency})`} inputMode="decimal" value={threshold} error={errors.purchase_approval_threshold}
                    placeholder={t('cp.purchasing.thresholdNone')} onChange={(e) => setThreshold(e.target.value)} />
                <p className="text-[12px] text-ink-muted">{t('cp.purchasing.thresholdHelp')}</p>
                <TextField label={t('cp.reason')} value={reasons.threshold} error={sent === 'threshold' ? errors.reason : undefined} required onChange={(e) => setReasons({ ...reasons, threshold: e.target.value })} />
                <Button type="submit">{t('common.save')}</Button>
            </form>
        </>
    );
}

/** INV-01 (D-C7c): second-approval thresholds of physical inventory variances, saved together with their audited reason. */
function CountThresholdForm({ purchasing }: { purchasing: Purchasing }) {
    const { t } = useI18n();
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const [quantity, setQuantity] = useState(purchasing.count_quantity_threshold ?? '');
    const [value, setValue] = useState(purchasing.count_value_threshold ?? '');
    const [reason, setReason] = useState('');
    const [sent, setSent] = useState(false);
    const submit = (e: FormEvent) => {
        e.preventDefault();
        setSent(true);
        router.put(
            '/settings/commercial-policies/purchasing',
            { inventory_count_quantity_threshold: quantity.trim() === '' ? null : quantity.trim(), inventory_count_value_threshold: value.trim() === '' ? null : value.trim(), reason },
            { preserveScroll: true, onSuccess: () => setReason('') },
        );
    };
    return (
        <form onSubmit={submit} className="space-y-3">
            <TextField label={t('cp.counts.quantityThreshold')} inputMode="decimal" value={quantity} error={errors.inventory_count_quantity_threshold}
                placeholder={t('cp.counts.none')} onChange={(e) => setQuantity(e.target.value)} />
            <TextField label={`${t('cp.counts.valueThreshold')} (${purchasing.currency})`} inputMode="decimal" value={value} error={errors.inventory_count_value_threshold}
                placeholder={t('cp.counts.none')} onChange={(e) => setValue(e.target.value)} />
            <p className="text-[12px] text-ink-muted">{t('cp.counts.help')}</p>
            <TextField label={t('cp.reason')} value={reason} error={sent ? errors.reason : undefined} required onChange={(e) => setReason(e.target.value)} />
            <Button type="submit">{t('common.save')}</Button>
        </form>
    );
}

function Card({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="surface-card space-y-3 p-5" aria-label={title}>
            <h2 className="text-base font-semibold text-ink">{title}</h2>
            {children}
        </section>
    );
}

/** CP-01 « Paramètres commerciaux »: effective values + source, from CommercialPolicyResolver. */
export default function CommercialPolicies({ organization, policies, stored, options, returns, purchasing, overrides, history, can }: Props) {
    const { t } = useI18n();
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const [section, setSection] = useState<Section>('general');
    const [inv, setInv] = useState({ individual: stored.individual ?? '', company: stored.company ?? '', deposit_percent: stored.deposit_percent ?? '', timing: stored.timing ?? '', reason: '' });
    const [terms, setTerms] = useState({
        sales_order_payment_term_days: policies.payment_terms.sales_order_days.source === 'organization' ? String(policies.payment_terms.sales_order_days.value) : '',
        invoice_payment_term_days: policies.payment_terms.invoice_days.source === 'organization' ? String(policies.payment_terms.invoice_days.value) : '',
        reason: '',
    });
    // Localized labels (FR/AR); the server's French enum label is only a fallback.
    const label = (list: Option[], value: string | null | undefined) => {
        if (!value) return '—';
        const key = (list === options.timings ? `cp.timing.${value}` : `fc2.terms.invoicing.${value}`) as TranslationKey;
        return t(key) ?? list.find((o) => o.value === value)?.label ?? value;
    };
    const source = (s: string) => t(`cp.source.${s}` as TranslationKey);
    const Badge = ({ s }: { s: string }) => (
        <span className={`ms-2 rounded-full px-2 py-0.5 text-[11px] font-medium ${s === 'platform' ? 'bg-surface-muted text-ink-muted' : 'bg-accent-soft text-accent'}`}>
            {s === 'platform' ? t('cp.inherited') : t('cp.customized')} · {source(s)}
        </span>
    );
    const Row = ({ name, value, s, help }: { name: string; value: ReactNode; s?: string; help: string }) => (
        <div className="border-b border-line py-2 last:border-0">
            <div className="flex flex-wrap items-center text-sm">
                <span className="me-auto text-ink-muted">{name}</span>
                <span className="font-medium text-ink">{value}</span>
                {s && <Badge s={s} />}
            </div>
            <p className="mt-1 text-[12px] text-ink-muted">{help}</p>
        </div>
    );
    const saveInvoicing = (e: FormEvent) => {
        e.preventDefault();
        const nullable = (v: string) => (v === '' ? null : v);
        router.put('/settings/commercial-policies/invoicing', { individual: nullable(inv.individual), company: nullable(inv.company), deposit_percent: nullable(inv.deposit_percent), timing: nullable(inv.timing), reason: inv.reason }, { preserveScroll: true });
    };
    const saveTerms = (e: FormEvent) => {
        e.preventDefault();
        router.put('/settings/commercial-policies/terms', terms, { preserveScroll: true });
    };
    const i = policies.invoicing;
    const usesDeposit = [inv.individual, inv.company].includes('after_deposit') || overrides.some((o) => o.invoicing_policy === 'after_deposit');

    return (
        <ApplicationShell>
            <Head title={t('nav.commercialPolicies')} />
            <PageHeader title={t('nav.commercialPolicies')} description={`${organization.name} — ${t('cp.description')}`} />
            <div className="grid gap-4 lg:grid-cols-[14rem_1fr]">
                <nav aria-label={t('nav.commercialPolicies')} className="surface-card h-fit p-2">
                    <ul className="flex gap-1 overflow-x-auto lg:flex-col lg:overflow-visible">
                        {SECTIONS.filter((key) => key !== 'purchasing' || purchasing).map((key) => (
                            <li key={key}>
                                <button type="button" onClick={() => setSection(key)} aria-current={section === key ? 'page' : undefined}
                                    className={`w-full whitespace-nowrap lg:whitespace-normal rounded-field px-3 py-2 text-start text-sm focus-visible:outline-2 focus-visible:outline-accent ${section === key ? 'bg-accent-soft font-medium text-accent' : 'text-ink hover:bg-surface-muted'}`}>
                                    {t(`cp.section.${key}` as TranslationKey)}
                                </button>
                            </li>
                        ))}
                    </ul>
                </nav>
                <div className="min-w-0 space-y-4">
                    {section === 'general' && (
                        <Card title={t('cp.section.general')}>
                            <p className="text-sm text-ink-muted">{t('cp.precedence')}</p>
                            <Row name={t('cp.req.individual')} value={label(options.requirements, i.individual.value)} s={i.individual.source} help={t('cp.req.help')} />
                            <Row name={t('cp.req.company')} value={label(options.requirements, i.company.value)} s={i.company.source} help={t('cp.req.help')} />
                            {[i.individual.value, i.company.value].includes('after_deposit') && (
                                <Row name={t('cp.deposit')} value={`${i.deposit_percent.value} %`} s={i.deposit_percent.source} help={t('cp.deposit.help')} />
                            )}
                            <Row name={t('cp.timing')} value={label(options.timings, i.timing.value)} s={i.timing.source} help={t('cp.timing.help')} />
                            <Row name={t('cp.terms.order')} value={`${policies.payment_terms.sales_order_days.value} ${t('cp.days')}`} s={policies.payment_terms.sales_order_days.source} help={t('cp.terms.orderHelp')} />
                            <Row name={t('cp.terms.invoice')} value={`${policies.payment_terms.invoice_days.value} ${t('cp.days')}`} s={policies.payment_terms.invoice_days.source} help={t('cp.terms.invoiceHelp')} />
                            <Row name={t('cp.credit')} value={t(`fc4.policy.${policies.credit.enforcement}` as TranslationKey)} help={t('cp.credit.help')} />
                        </Card>
                    )}
                    {section === 'invoicing' && (
                        <Card title={t('cp.section.invoicing')}>
                            <form onSubmit={saveInvoicing} className="space-y-3">
                                {(['individual', 'company'] as const).map((k) => (
                                    <SelectField key={k} label={t(`cp.req.${k}` as TranslationKey)} value={inv[k]} disabled={!can.updateInvoicing} error={errors[k]} onChange={(e) => setInv({ ...inv, [k]: e.target.value })}>
                                        <option value="">{t('cp.inherit')} — {label(options.requirements, i[k].inherited_value)}</option>
                                        {options.requirements.map((o) => <option key={o.value} value={o.value}>{label(options.requirements, o.value)}</option>)}
                                    </SelectField>
                                ))}
                                {usesDeposit && (
                                    <TextField label={t('cp.deposit')} inputMode="decimal" value={inv.deposit_percent} disabled={!can.updateInvoicing} error={errors.deposit_percent}
                                        placeholder={`${t('cp.inherit')} — ${i.deposit_percent.inherited_value} %`} onChange={(e) => setInv({ ...inv, deposit_percent: e.target.value })} />
                                )}
                                {usesDeposit && <p className="text-[12px] text-ink-muted">{t('cp.deposit.help')}</p>}
                                <SelectField label={t('cp.timing')} value={inv.timing} disabled={!can.updateInvoicing} error={errors.timing} onChange={(e) => setInv({ ...inv, timing: e.target.value })}>
                                    <option value="">{t('cp.inherit')} — {label(options.timings, i.timing.inherited_value)}</option>
                                    {options.timings.map((o) => <option key={o.value} value={o.value}>{label(options.timings, o.value)}</option>)}
                                </SelectField>
                                <p className="text-[12px] text-ink-muted">{t('cp.timing.help')}</p>
                                {can.updateInvoicing ? (
                                    <>
                                        <TextField label={t('cp.reason')} value={inv.reason} error={errors.reason} required onChange={(e) => setInv({ ...inv, reason: e.target.value })} />
                                        <p className="text-[12px] text-ink-muted">{t('cp.notRetroactive')}</p>
                                        <Button type="submit">{t('common.save')}</Button>
                                    </>
                                ) : (
                                    <p role="note" className="text-[13px] text-ink-muted">{t('cp.readOnly')}</p>
                                )}
                            </form>
                        </Card>
                    )}
                    {section === 'delivery' && (
                        <Card title={t('cp.section.delivery')}>
                            <SectionForm section="delivery" canEdit={can.updateInvoicing} fields={[
                                { key: 'partial_delivery_notes', label: t('cp.delivery.partial'), help: t('cp.delivery.partialHelp'), effective: policies.delivery.partial_delivery_notes },
                            ]} />
                        </Card>
                    )}
                    {section === 'invoicing' && (
                        <Card title={t('cp.modes.title')}>
                            <SectionForm section="invoicing_modes" canEdit={can.updateInvoicing} fields={[
                                { key: 'partial_invoices', label: t('cp.modes.partial'), help: t('cp.modes.partialHelp'), effective: policies.invoicing_modes.partial_invoices },
                                { key: 'consolidated_invoices', label: t('cp.modes.consolidated'), help: t('cp.modes.consolidatedHelp'), effective: policies.invoicing_modes.consolidated_invoices },
                            ]} />
                            <p className="text-[12px] text-ink-muted">{t('cp.modes.settlement')}</p>
                        </Card>
                    )}
                    {section === 'payments' && (
                        <Card title={t('cp.section.payments')}>
                            <form onSubmit={saveTerms} className="space-y-3">
                                <TextField label={t('cp.terms.order')} inputMode="numeric" value={terms.sales_order_payment_term_days} disabled={!can.updateTerms} error={errors.sales_order_payment_term_days}
                                    placeholder={`${t('cp.inherit')}`} onChange={(e) => setTerms({ ...terms, sales_order_payment_term_days: e.target.value })} />
                                <TextField label={t('cp.terms.invoice')} inputMode="numeric" value={terms.invoice_payment_term_days} disabled={!can.updateTerms} error={errors.invoice_payment_term_days}
                                    placeholder={`${t('cp.inherit')}`} onChange={(e) => setTerms({ ...terms, invoice_payment_term_days: e.target.value })} />
                                <p className="text-[12px] text-ink-muted">{t('cp.terms.frozen')}</p>
                                {can.updateTerms && (
                                    <>
                                        <TextField label={t('cp.reason')} value={terms.reason} error={errors.reason} required onChange={(e) => setTerms({ ...terms, reason: e.target.value })} />
                                        <Button type="submit">{t('common.save')}</Button>
                                    </>
                                )}
                            </form>
                            <Row name={t('cp.credit')} value={t(`fc4.policy.${policies.credit.enforcement}` as TranslationKey)} help={t('cp.credit.help')} />
                            <ButtonLink href="/customer-credit-settings" variant="outline" size="sm">{t('cp.credit.edit')}</ButtonLink>
                        </Card>
                    )}
                    {section === 'purchasing' && purchasing && (
                        <>
                            <Card title={t('cp.section.purchasing')}>
                                <PurchasingForms purchasing={purchasing} />
                            </Card>
                            <Card title={t('cp.counts.title')}>
                                <CountThresholdForm purchasing={purchasing} />
                            </Card>
                        </>
                    )}
                    {section === 'returns' && (
                        <Card title={t('cp.section.returns')}>
                            <p className="text-sm text-ink-muted">{t('cp.returns.help')}</p>
                            <p className="text-sm text-ink-muted">{t('cp.returns.sourced')}</p>
                            {returns.store && <p className="text-sm">{t('cp.returns.store')} : <strong>{returns.store.name}</strong></p>}
                            <ButtonLink href="/return-policy" variant="outline" size="sm">{t('cp.returns.edit')}</ButtonLink>
                        </Card>
                    )}
                    {section === 'pricing' && (
                        <Card title={t('cp.section.pricing')}>
                            <p className="text-sm text-ink-muted">{t('cp.pricing.help')}</p>
                        </Card>
                    )}
                    {section === 'customers' && (
                        <Card title={t('cp.section.customers')}>
                            {overrides.length === 0 ? (
                                <p className="text-sm text-ink-muted">{t('cp.customers.empty')}</p>
                            ) : (
                                <div className="overflow-x-auto">
                                    <table className="w-full text-sm">
                                        <thead><tr className="text-start text-ink-muted">
                                            <th className="py-2 text-start">{t('cp.customers.customer')}</th><th className="text-start">{t('cp.req.short')}</th><th className="text-start">{t('cp.timing')}</th><th className="text-start">{t('cp.terms.short')}</th>
                                        </tr></thead>
                                        <tbody>
                                            {overrides.map((o) => (
                                                <tr key={o.id} className="border-t border-line">
                                                    <td className="py-2"><Link className="underline" href={`/finance/clients/comptes/${o.id}?section=terms`}>{o.display_name}</Link></td>
                                                    <td>{o.invoicing_policy ? label(options.requirements, o.invoicing_policy) : t('cp.inherit')}{o.invoicing_policy === 'after_deposit' && o.min_deposit_percent ? ` (${o.min_deposit_percent} %)` : ''}</td>
                                                    <td>{o.invoice_timing ? label(options.timings, o.invoice_timing) : t('cp.inherit')}</td>
                                                    <td>{o.payment_term_days !== null ? `${o.payment_term_days} ${t('cp.days')}` : t('cp.inherit')}</td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </Card>
                    )}
                    {section === 'history' && (
                        <Card title={t('cp.section.history')}>
                            {history.length === 0 ? <p className="text-sm text-ink-muted">{t('cp.history.empty')}</p> : (
                                <ul className="space-y-2 text-sm">
                                    {history.map((h) => (
                                        <li key={h.id} className="border-b border-line pb-2">
                                            <div className="flex flex-wrap gap-2"><span className="font-medium">{h.event}</span><span className="text-ink-muted">{h.at}</span><span className="text-ink-muted">{h.actor ?? '—'}</span></div>
                                            <pre className="mt-1 overflow-x-auto whitespace-pre-wrap text-[11px] text-ink-muted" dir="ltr">{JSON.stringify({ avant: h.old, après: h.new })}</pre>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Card>
                    )}
                </div>
            </div>
        </ApplicationShell>
    );
}
