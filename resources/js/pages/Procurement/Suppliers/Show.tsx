import { AdvancesTab, AgingTab, CreditsTab, StatementTab } from '@/components/finance/supplier-fiche/FicheTabs';
import { AdvanceDialog, AllocateAdvanceDialog, DeallocateDialog, PayDialog } from '@/components/finance/supplier-fiche/PaymentDialogs';
import type { Advance, AdvanceAllocation, FicheAccess, FicheFilters, FicheTab, FicheTabData, Payables } from '@/components/finance/supplier-fiche/types';
import SupplierRelationDialog, { type SupplierRelation } from '@/components/procurement/SupplierRelationDialog';
import SupplierRelationTable from '@/components/procurement/SupplierRelationTable';
import { SupplierFiscalSummary } from '@/components/procurement/SupplierFiscalFields';
import { mapFiscalWarnings } from '@/components/procurement/supplierFiscal';
import type { FiscalWarningItem, SupplierFiscalRaw } from '@/components/procurement/supplierFiscal';
import { Button } from '@/components/ui/Button';
import EmptyState from '@/components/ui/EmptyState';
import PageHeader from '@/components/ui/PageHeader';
import { AdvancedFilterBar, ChoiceFilter, FilterSearch } from '@/components/ui/AdvancedFilterBar';
import type { FilterChip } from '@/components/ui/AdvancedFilterBar';
import { ButtonLink } from '@/components/ui/Button';
import { TablePager } from '@/components/ui/TableShell';
import { useQueryFilters } from '@/hooks/useQueryFilters';
import StatusBadge from '@/components/ui/StatusBadge';
import { useI18n } from '@/i18n';
import ProcurementLayout from '@/layouts/ProcurementLayout';
import { purchaseOrderReturnFrom } from '@/utils/purchaseOrderReturn';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';

type Supplier = {
    id: number;
    name: string;
    contact_person: string | null;
    phone: string | null;
    email: string | null;
    address: string | null;
    notes: string | null;
    active: boolean;
} & SupplierFiscalRaw;
type LinkData = { url: string | null; label: string; active: boolean };
type Props = {
    supplier: Supplier;
    warnings?: FiscalWarningItem[];
    relations: { data: SupplierRelation[]; links: LinkData[]; from?: number | null; to?: number | null; total: number } | null;
    filters: { search?: string; status?: string };
    can: { manage: boolean; editSupplier: boolean; viewPrices: boolean; viewPurchaseOrders?: boolean; viewInvoices?: boolean };
    defaultCurrency: string;
    /** Finance tabs the viewer may open; null in Test Mode. */
    finance?: FicheAccess | null;
    financeFilters?: FicheFilters;
    financeTab?: FicheTabData | null;
    /** Loaded on demand, when a payment dialog opens. */
    payables?: Payables | null;
};

const TABS: FicheTab[] = ['statement', 'aging', 'advances', 'credits'];
type MoneyDialog = { kind: 'pay' } | { kind: 'advance' } | { kind: 'allocate'; advance: Advance };

export default function SupplierShow({ supplier, warnings, relations, filters, can, defaultCurrency, finance, financeFilters, financeTab, payables }: Props) {
    const { t } = useI18n();
    // PUR-UAT-FIX-01: opened from a purchase order.
    const poReturn = purchaseOrderReturnFrom(usePage().url);
    const relatedLinks = [
        can.viewPurchaseOrders ? { href: `/procurement/purchase-orders?supplier_id=${supplier.id}`, label: t('suppliers.related.purchaseOrders') } : null,
        relations ? { href: '#supplier-catalog', label: t('suppliers.related.catalog') } : null,
        can.viewInvoices ? { href: `/finance/factures-fournisseurs?supplier_id=${supplier.id}`, label: t('suppliers.related.invoices') } : null,
        can.viewInvoices ? { href: `/finance/supplier-credit-notes?supplier_id=${supplier.id}`, label: t('suppliers.related.creditNotes') } : null,
    ].filter((link): link is { href: string; label: string } => link !== null);
    const [dialog, setDialog] = useState<{ relation: SupplierRelation | null } | null>(null);
    const [money, setMoney] = useState<MoneyDialog | null>(null);
    const [removing, setRemoving] = useState<{ advance: Advance; allocation: AdvanceAllocation } | null>(null);
    const [tabLoading, setTabLoading] = useState(false);
    const activeTab = financeFilters?.tab ?? 'overview';
    const tabs = TABS.filter((tab) => finance?.[tab]);
    const openTab = (tab: 'overview' | FicheTab, extra: FicheFilters = {}) =>
        router.get(
            `/procurement/suppliers/${supplier.id}`,
            { ...(tab === 'overview' ? {} : { tab, ...extra }), ...(poReturn ? { po_return: poReturn } : {}) },
            { preserveState: true, preserveScroll: true, onStart: () => setTabLoading(true), onFinish: () => setTabLoading(false) },
        );
    const openMoney = (next: MoneyDialog) => {
        setMoney(next);
        router.reload({ only: ['payables'] });
    };
    // SupplierController@show validates `search` and `status` (active|inactive).
    const f = useQueryFilters(`/procurement/suppliers/${supplier.id}`, filters, { keys: ['search', 'status'] });
    const statusOptions = [
        { value: 'active', label: t('status.active') },
        { value: 'inactive', label: t('status.inactive') },
    ];
    const chips: FilterChip[] = [];
    if (filters.search) chips.push({ key: 'search', label: t('filters.search'), value: filters.search, onRemove: () => f.remove('search') });
    if (filters.status) {
        chips.push({
            key: 'status',
            label: t('common.status'),
            value: statusOptions.find((option) => option.value === filters.status)?.label ?? filters.status,
            onRemove: () => f.remove('status'),
        });
    }

    return (
        <ProcurementLayout>
            <Head title={supplier.name} />
            {poReturn && (
                <div className="mb-3 text-sm">
                    <Link href={poReturn} className="text-ink-muted hover:text-ink">
                        ← {t('variants.backToPurchaseOrder')}
                    </Link>
                </div>
            )}
            <PageHeader
                title={supplier.name}
                description={[supplier.contact_person, supplier.phone, supplier.email].filter(Boolean).join(' · ') || undefined}
                actions={
                    <>
                        {finance?.pay && (
                            <>
                                <Button onClick={() => openMoney({ kind: 'pay' })}>{t('supplierFiche.payTitle')}</Button>
                                <Button variant="secondary" onClick={() => openMoney({ kind: 'advance' })}>
                                    {t('supplierFiche.advanceTitle')}
                                </Button>
                            </>
                        )}
                        <ButtonLink href="/procurement/suppliers" variant="secondary">
                            {t('suppliers.backToList')}
                        </ButtonLink>
                    </>
                }
            />

            {relatedLinks.length > 0 && (
                <nav aria-label={t('suppliers.related.title')} className="mb-4 flex flex-wrap gap-2">
                    {relatedLinks.map((link) =>
                        link.href.startsWith('#') ? (
                            <a key={link.href} href={link.href} className="rounded-field border border-line bg-surface px-3 py-1.5 text-sm font-medium text-ink hover:bg-raised focus-visible:outline-2">
                                {link.label}
                            </a>
                        ) : (
                            <Link key={link.href} href={link.href} className="rounded-field border border-line bg-surface px-3 py-1.5 text-sm font-medium text-ink hover:bg-raised focus-visible:outline-2">
                                {link.label}
                            </Link>
                        ),
                    )}
                </nav>
            )}

            {tabs.length > 0 && (
                <div role="tablist" aria-label={supplier.name} className="mb-6 flex gap-1 overflow-x-auto border-b border-line">
                    {(['overview', ...tabs] as const).map((tab) => (
                        <button
                            key={tab}
                            type="button"
                            role="tab"
                            aria-selected={activeTab === tab}
                            onClick={() => openTab(tab)}
                            className={`-mb-px whitespace-nowrap border-b-2 px-4 py-2.5 text-sm font-semibold transition-soft focus-visible:outline-2 focus-visible:-outline-offset-2 ${activeTab === tab ? 'border-accent text-ink' : 'border-transparent text-ink-muted hover:text-ink'}`}
                        >
                            {t(`supplierFiche.tab.${tab}`)}
                        </button>
                    ))}
                </div>
            )}

            {activeTab !== 'overview' && (
                <div role="tabpanel" className={tabLoading ? 'opacity-55 transition-opacity' : 'transition-opacity'} aria-busy={tabLoading || undefined}>
                    {financeTab?.key !== activeTab ? (
                        <EmptyState title={t('supplierFiche.loadError')} actions={<Button variant="secondary" onClick={() => router.reload()}>{t('ui.retry')}</Button>} />
                    ) : financeTab.key === 'statement' ? (
                        <StatementTab statement={financeTab.data} onFilter={(next) => openTab('statement', next)} />
                    ) : financeTab.key === 'aging' ? (
                        <AgingTab aging={financeTab.data} onFilter={(next) => openTab('aging', next)} />
                    ) : financeTab.key === 'advances' ? (
                        <AdvancesTab
                            rows={financeTab.data.rows}
                            canPay={finance?.pay ?? false}
                            onAllocate={(advance) => openMoney({ kind: 'allocate', advance })}
                            onDeallocate={(advance, allocation) => setRemoving({ advance, allocation })}
                        />
                    ) : (
                        <CreditsTab rows={financeTab.data.rows} />
                    )}
                </div>
            )}

            {activeTab === 'overview' && (
                <>

            <section className="mb-6 grid gap-3 surface-card p-5 text-sm sm:grid-cols-2">
                <div>
                    <span className="mb-1 block text-[13px] text-ink-muted">{t('common.status')}</span>
                    <StatusBadge status={supplier.active ? 'active' : 'inactive'} />
                </div>
                <div>
                    <span className="mb-1 block text-[13px] text-ink-muted">{t('suppliers.address')}</span>
                    <span className="text-ink">{supplier.address ?? '—'}</span>
                </div>
                {supplier.notes && (
                    <div className="sm:col-span-2">
                        <span className="mb-1 block text-[13px] text-ink-muted">{t('suppliers.notes')}</span>
                        <span className="text-ink">{supplier.notes}</span>
                    </div>
                )}
            </section>

            {/* Fiscal block only when the server sent fiscal fields (it withholds them from users without access). */}
            {'ice' in supplier && <SupplierFiscalSummary supplier={supplier} warnings={mapFiscalWarnings(warnings)} />}

            {relations !== null && (
                <section id="supplier-catalog" className="scroll-mt-20">
                    <div className="mb-3 flex flex-wrap items-end justify-between gap-3">
                        <div>
                            <h2 className="text-lg font-semibold">{t('supplierCatalog.supplierSection')}</h2>
                            <p className="text-sm text-ink-muted">{t('supplierCatalog.supplierSectionHint')}</p>
                        </div>
                        {can.manage && supplier.active && <Button onClick={() => setDialog({ relation: null })}>{t('supplierCatalog.addProduct')}</Button>}
                    </div>
                    <div className="mb-4">
                        <AdvancedFilterBar
                            label={t('supplierCatalog.supplierSection')}
                            search={
                                <FilterSearch
                                    value={f.search}
                                    onChange={f.setSearch}
                                    loading={f.searching}
                                    label={t('common.search')}
                                    placeholder={t('supplierCatalog.searchPlaceholder')}
                                />
                            }
                            chips={chips}
                            activeCount={f.activeCount}
                            loading={f.loading && !f.searching}
                            onReset={f.reset}
                        >
                            <ChoiceFilter
                                label={t('common.status')}
                                allLabel={t('supplierCatalog.allStatuses')}
                                options={statusOptions}
                                value={filters.status}
                                onChange={(value) => f.set('status', value)}
                            />
                        </AdvancedFilterBar>
                    </div>
                    {relations.data.length === 0 ? (
                        <EmptyState
                            title={f.activeCount > 0 ? t('filters.noMatch') : t('supplierCatalog.noProducts')}
                            description={f.activeCount > 0 ? t('filters.noMatchHelp') : t('supplierCatalog.supplierSectionHint')}
                            actions={
                                f.activeCount > 0 ? (
                                    <Button variant="secondary" onClick={f.reset}>
                                        {t('filters.reset')}
                                    </Button>
                                ) : undefined
                            }
                        />
                    ) : (
                        <div className={f.loading ? 'opacity-55 transition-opacity' : 'transition-opacity'} aria-busy={f.loading || undefined}>
                            <SupplierRelationTable relations={relations.data} side="supplier" canManage={can.manage} onEdit={(relation) => setDialog({ relation })} />
                        </div>
                    )}
                    <div className="mt-3">
                        <TablePager links={relations.links} from={relations.from} to={relations.to} total={relations.total} />
                    </div>
                </section>
            )}

                </>
            )}

            {money && payables && money.kind === 'pay' && <PayDialog supplierId={supplier.id} payables={payables} onClose={() => setMoney(null)} />}
            {money && payables && money.kind === 'advance' && <AdvanceDialog supplierId={supplier.id} payables={payables} onClose={() => setMoney(null)} />}
            {money && payables && money.kind === 'allocate' && <AllocateAdvanceDialog advance={money.advance} payables={payables} onClose={() => setMoney(null)} />}
            {removing && <DeallocateDialog advance={removing.advance} allocation={removing.allocation} onClose={() => setRemoving(null)} />}

            {dialog && (
                <SupplierRelationDialog
                    open
                    onClose={() => setDialog(null)}
                    fixed={{ kind: 'supplier', id: supplier.id, label: supplier.name }}
                    relation={dialog.relation}
                    defaultCurrency={defaultCurrency}
                    viewPrices={can.viewPrices}
                    currentPreferred={dialog.relation?.variant_preferred ?? null}
                />
            )}
        </ProcurementLayout>
    );
}
