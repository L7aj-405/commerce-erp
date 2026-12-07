import { Button } from '@/components/ui/Button';
import { useConfirm } from '@/components/ui/ConfirmDialog';
import { Disclosure, StatusPill } from '@/components/ui/FinanceVisuals';
import PageHeader from '@/components/ui/PageHeader';
import { useI18n } from '@/i18n';
import type { TranslationKey } from '@/i18n/translations';
import ApplicationShell from '@/layouts/ApplicationShell';
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

type Preset = 'essential' | 'standard' | 'advanced';
type Profile = Preset | 'custom';
type Feature = { id: string; group: string; locked: boolean; signal: boolean; requires: string[] };
type Props = {
    organization: { id: number; name: string };
    profile: Profile | null;
    custom: { base: Preset; features: string[] } | null;
    features: Feature[];
    groups: string[];
    presets: Record<Preset, string[]>;
    inUse: string[];
    revision: string;
    canUpdate: boolean;
};

const PRESETS: Preset[] = ['essential', 'standard', 'advanced'];

/** Where each feature shows up, for the preview. Mirrors the Finance destinations of the navigation. */
const AREAS: { key: string; ids: string[] }[] = [
    { key: 'home', ids: ['fin.home', 'fin.home.month_activity', 'fin.home.trend', 'fin.overview.summary'] },
    { key: 'clients', ids: ['fin.customers.accounts', 'fin.receivables.list', 'fin.collection.schedules', 'fin.collection.aging', 'fin.collection.reminders', 'fin.collection.forecast', 'fin.risk.credit'] },
    { key: 'payments', ids: ['fin.payments.settlements', 'fin.payments.advances', 'fin.payments.refunds', 'fin.payments.instruments', 'fin.payments.monthly_analysis'] },
    { key: 'invoicing', ids: ['fin.invoicing.invoices', 'fin.invoicing.credit_notes', 'fin.invoicing.to_invoice', 'fin.reports.vat_reconciliation'] },
    { key: 'reports', ids: ['fin.reports.sales', 'fin.reports.journal', 'fin.reports.profitability', 'fin.reports.trends', 'fin.closing.accounting_package'] },
    { key: 'management', ids: ['fin.treasury.accounts', 'fin.closing.month_situation', 'fin.closing.treasury_projection', 'fin.charges.recurring', 'fin.suppliers.invoices', 'fin.suppliers.installments', 'fin.commissions'] },
];

/** UX-R12: Paramètres → Règles métier → Niveau de fonctionnalités Finance. Display only. */
export default function FinanceExperience({ organization, profile, custom, features, groups, presets, inUse, revision, canUpdate }: Props) {
    const { t } = useI18n();
    const confirm = useConfirm();
    const errors = usePage<{ errors?: Record<string, string> }>().props.errors ?? {};
    const tx = (key: string) => t(key as TranslationKey);
    const name = (id: string) => tx(`fx.f.${id}`);
    const names = (ids: string[]) => ids.map(name).join(', ');

    const initialProfile: Profile = profile ?? 'advanced';
    const [selected, setSelected] = useState<Profile>(initialProfile);
    const [draft, setDraft] = useState(custom);
    const [cascade, setCascade] = useState<{ id: string; on: boolean; others: string[] } | null>(null);
    const [saving, setSaving] = useState(false);

    const current = profile === null ? features.map((f) => f.id) : profile === 'custom' ? (custom?.features ?? presets.advanced) : presets[profile];
    const visible = selected === 'custom' ? (draft?.features ?? current) : presets[selected];
    const appears = visible.filter((id) => !current.includes(id));
    const disappears = current.filter((id) => !visible.includes(id));
    const stays = disappears.filter((id) => inUse.includes(id));
    const dirty = selected !== initialProfile || (selected === 'custom' && (appears.length > 0 || disappears.length > 0 || draft?.base !== custom?.base));

    const choose = (next: Profile) => {
        setCascade(null);
        if (next === 'custom' && !draft) {
            const base: Preset = selected === 'custom' ? 'advanced' : selected;
            setDraft({ base, features: presets[base] });
        }
        setSelected(next);
    };

    /** Editing a predefined level never changes it: the choice becomes « Personnalisé », started from that level. */
    const toggle = (feature: Feature, on: boolean) => {
        const base: Preset = selected === 'custom' ? (draft?.base ?? 'advanced') : selected;
        const set = new Set(visible);
        const others: string[] = [];
        if (on) {
            const pending = [feature.id];
            while (pending.length) {
                const id = pending.pop() as string;
                if (set.has(id)) continue;
                set.add(id);
                if (id !== feature.id) others.push(id);
                pending.push(...(features.find((f) => f.id === id)?.requires ?? []));
            }
        } else {
            set.delete(feature.id);
            let changed = true;
            while (changed) {
                changed = false;
                for (const f of features) {
                    if (set.has(f.id) && f.requires.some((r) => !set.has(r))) {
                        set.delete(f.id);
                        others.push(f.id);
                        changed = true;
                    }
                }
            }
        }
        setDraft({ base, features: features.map((f) => f.id).filter((id) => set.has(id)) });
        setSelected('custom');
        setCascade(others.length ? { id: feature.id, on, others } : null);
    };

    const cancel = () => {
        setSelected(initialProfile);
        setDraft(custom);
        setCascade(null);
    };

    const save = async () => {
        if (appears.length || disappears.length) {
            const lines = [
                appears.length ? `${t('fx.appears')} ${names(appears)}.` : '',
                disappears.length ? `${t('fx.disappears')} ${names(disappears)}.` : '',
                stays.length ? `${t('fx.stays')} ${names(stays)}.` : '',
                t('fx.confirmNote'),
            ];
            if (!(await confirm({ title: t('fx.confirmTitle'), description: lines.filter(Boolean).join(' '), confirmLabel: t('common.save') }))) return;
        }
        router.put(
            '/settings/finance-experience',
            { profile: selected, base: selected === 'custom' ? draft?.base : null, features: selected === 'custom' ? visible : null, revision },
            { preserveScroll: true, onStart: () => setSaving(true), onFinish: () => setSaving(false), onSuccess: () => setCascade(null) },
        );
    };

    return (
        <ApplicationShell>
            <Head title={t('fx.title')} />
            <div className="mx-auto max-w-4xl">
                <PageHeader title={t('fx.title')} description={`${organization.name} — ${t('fx.description')}`} />

                {!canUpdate && <p className="surface-card mb-4 p-4 text-sm text-ink-muted">{t('fx.readOnly')}</p>}
                {profile === null && <p className="surface-card mb-4 p-4 text-sm text-ink-muted" data-testid="fx-not-configured">{t('fx.notConfigured')}</p>}

                <fieldset disabled={!canUpdate} className="grid gap-3 sm:grid-cols-2" aria-label={t('fx.choose')}>
                    {([...PRESETS, 'custom'] as Profile[]).map((p) => (
                        <label key={p} className={`surface-card flex cursor-pointer gap-3 p-4 focus-within:ring-2 focus-within:ring-ink ${selected === p ? 'border-ink ring-1 ring-ink' : ''}`}>
                            <input type="radio" name="profile" value={p} checked={selected === p} onChange={() => choose(p)} className="mt-1" />
                            <span className="min-w-0">
                                <span className="block text-sm font-semibold text-ink">{tx(`fx.profile.${p}`)}</span>
                                <span className="mt-1 block text-[13px] leading-5 text-ink-muted">{tx(`fx.profileDesc.${p}`)}</span>
                            </span>
                        </label>
                    ))}
                </fieldset>

                <section className="surface-card mt-5 p-5" aria-labelledby="fx-preview" data-testid="fx-preview">
                    <h2 id="fx-preview" className="text-sm font-semibold text-ink">{t('fx.preview')}</h2>
                    <p className="mt-1 text-[13px] text-ink-muted">{t('fx.previewHint')}</p>
                    <dl className="mt-3 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {AREAS.map((area) => (
                            <div key={area.key} className="rounded-field bg-raised p-3">
                                <dt className="text-[13px] font-semibold text-ink">{tx(`fx.area.${area.key}`)}</dt>
                                <dd className="mt-1 text-xs leading-5 text-ink-muted">{names(area.ids.filter((id) => visible.includes(id)))}</dd>
                            </div>
                        ))}
                    </dl>
                    {stays.length > 0 && <p className="mt-3 text-[13px] text-ink">{t('fx.stays')} {names(stays)}</p>}
                </section>

                <div className="surface-card mt-5 p-5">
                    <Disclosure summary={t('fx.compare')}>
                        <div className="mt-2 overflow-x-auto">
                            <table className="w-full min-w-[28rem] text-[13px]">
                                <thead>
                                    <tr className="text-ink-muted">
                                        <th scope="col" className="py-2 text-start font-medium">{t('fx.feature')}</th>
                                        {PRESETS.map((p) => <th scope="col" key={p} className="px-2 py-2 text-center font-medium">{tx(`fx.profile.${p}`)}</th>)}
                                    </tr>
                                </thead>
                                <tbody>
                                    {features.filter((f) => !f.locked).map((f) => (
                                        <tr key={f.id} className="border-t border-line">
                                            <th scope="row" className="py-1.5 text-start font-normal text-ink">{name(f.id)}</th>
                                            {PRESETS.map((p) => {
                                                const on = presets[p].includes(f.id);
                                                return <td key={p} className="px-2 py-1.5 text-center"><span aria-hidden="true" className={on ? 'text-ink' : 'text-ink-muted'}>{on ? '✓' : '—'}</span><span className="sr-only">{on ? t('fx.shown') : t('fx.hidden')}</span></td>;
                                            })}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </Disclosure>
                </div>

                <section className="mt-5" aria-labelledby="fx-features">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h2 id="fx-features" className="text-sm font-semibold text-ink">{t('fx.features')}</h2>
                        {selected === 'custom' && canUpdate && (
                            <div className="flex flex-wrap items-center gap-2 text-[13px] text-ink-muted">
                                <span>{t('fx.customFrom')} : {tx(`fx.profile.${draft?.base ?? 'advanced'}`)}. {t('fx.resetTo')}</span>
                                {PRESETS.map((p) => (
                                    <Button key={p} type="button" size="sm" variant="outline" onClick={() => { setDraft({ base: p, features: presets[p] }); setCascade(null); }}>{tx(`fx.profile.${p}`)}</Button>
                                ))}
                            </div>
                        )}
                    </div>
                    <p role="status" aria-live="polite" className="mt-2 text-[13px] text-ink">
                        {cascade && `${name(cascade.id)} — ${cascade.on ? t('fx.alsoOn') : t('fx.alsoOff')} ${names(cascade.others)}`}
                    </p>
                    <fieldset disabled={!canUpdate} className="mt-2 space-y-3">
                        {groups.map((group) => (
                            <div key={group} className="surface-card p-4">
                                <h3 className="text-[13px] font-semibold text-ink-muted">{tx(`fx.group.${group}`)}</h3>
                                <ul className="mt-2 divide-y divide-line">
                                    {features.filter((f) => f.group === group).map((f) => (
                                        <li key={f.id}>
                                            <label className="flex cursor-pointer items-start justify-between gap-4 py-2.5">
                                                <span className="min-w-0">
                                                    <span className="block text-sm font-medium text-ink">{name(f.id)}</span>
                                                    <span className="block text-xs leading-5 text-ink-muted">{tx(`fx.d.${f.id}`)}</span>
                                                    {f.requires.length > 0 && <span className="block text-xs text-ink-muted">{t('fx.requires')} {names(f.requires)}</span>}
                                                    {inUse.includes(f.id) && !visible.includes(f.id) && <span className="mt-1 block text-xs text-ink">{t('fx.inUse')}</span>}
                                                </span>
                                                <span className="flex shrink-0 items-center gap-2">
                                                    {f.locked && <StatusPill tone="neutral">{t('fx.locked')}</StatusPill>}
                                                    <input type="checkbox" role="switch" data-feature={f.id} checked={visible.includes(f.id)} disabled={f.locked} onChange={(e) => toggle(f, e.target.checked)} className="size-5" />
                                                </span>
                                            </label>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        ))}
                    </fieldset>
                </section>

                {canUpdate && (
                    <div className="sticky bottom-20 mt-5 flex flex-wrap items-center justify-end gap-2 rounded-field border border-line bg-surface p-3 lg:bottom-4">
                        {Object.values(errors).map((error) => <p key={error} role="alert" className="me-auto text-sm text-danger">{error}</p>)}
                        <Button type="button" variant="secondary" onClick={cancel} disabled={!dirty || saving}>{t('common.cancel')}</Button>
                        <Button type="button" onClick={save} loading={saving} disabled={!dirty}>{t('common.save')}</Button>
                    </div>
                )}
            </div>
        </ApplicationShell>
    );
}
