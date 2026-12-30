import { useConfirm } from '@/components/ui/ConfirmDialog';
import { Money } from '@/components/pos/primitives';
import { Sheet } from '@/components/ui/Sheet';
import { useToast } from '@/components/ui/toast';
import { useMediaQuery } from '@/hooks/useMediaQuery';
import { usePendingKeys } from '@/hooks/usePendingKeys';
import { useSerializedByKey } from '@/hooks/useSerializedByKey';
import { useI18n } from '@/i18n';
import PosLayout from '@/layouts/PosLayout';
import { Head, Link, router } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { abandonEmptyCartKeepalive, isStaleDraftError, posJson, type PosRequestError } from './api';
import HeldSalesDrawer from './HeldSalesDrawer';
import PosCartPanel from './PosCartPanel';
import PosCatalogue from './PosCatalogue';
import PosCheckoutPanel from './PosCheckoutPanel';
import { clearPaymentSnapshot } from './paymentStore';
import PosCustomerDialog from './PosCustomerDialog';
import PosCustomerPrompt from './PosCustomerPrompt';
import PosFilters, { emptyFilters, filtersActive, type CatalogueFilters } from './PosFilters';
import PosReceipt from './PosReceipt';
import PosReviewModal from './PosReviewModal';
import PosSuccessToast from './PosSuccessToast';
import PosAdditionalDiscountDialog from './PosAdditionalDiscountDialog';
import PosPriceChangeDialog from './PosPriceChangeDialog';
import { usePosCampaigns } from './usePosCampaigns';
import PosSourcingModal from './PosSourcingModal';
import type { SourcingTransport } from '@/pages/Quotations/Sourcing';
import { newOperationId } from './pos-shared';
import { useCustomerCheckoutGuard } from './useCustomerCheckoutGuard';
import type { Account, CheckoutState, CreditPreview, PosPending, ReviewData } from './pos-shared';
import type { ActiveSale, AdditionalDiscountConfirmation, BonusOffer, CartLine, Customer, HeldSale, Option, PriceChange, ProductResult, StockConflict, Supplier, Warehouse } from './types';

type Store = { id: number; name: string; code: string };
type CompletedOrder = {
    id: number;
    order_number: string;
    customer_name: string | null;
    ordered_at?: string;
    subtotal_excl_tax: string;
    discount_total: string;
    tax_total: string;
    total_incl_tax: string;
    currency_code: string;
    status: string;
    fulfillment_status: string;
    payment_status: string;
    paid: string;
    remaining: string;
    requires_replenishment: boolean;
    remote_required: string;
    payments: { id: number; payment_number: string; method: string; amount: string; reference: string | null; account: { name: string; code: string; type: string }; cash_received: string | null; change: string | null }[];
    lines: { id: number; description: string; quantity: string; unit_price_incl_tax: string; line_total: string }[];
};
type DraftStatePayload = { active_sale: ActiveSale | null; held_sales: HeldSale[] };

type Props = {
    store: Store | null;
    warehouses: Warehouse[];
    currencyCode: string;
    defaultWarehouseId: number | null;
    /** The member's own configured POS default (already validated server-side), or null. */
    memberDefaultWarehouseId: number | null;
    /** The Store's default POS inventory location (when configured and eligible), or null. */
    storeDefaultWarehouseId: number | null;
    activeSale: ActiveSale | null;
    heldSales: HeldSale[];
    brands: Option[];
    categories: Option[];
    suppliers: Supplier[];
    can: {
        createCustomer: boolean;
        updateCustomer: boolean;
        overridePrice: boolean;
        applyDiscount: boolean;
        createPayment: boolean;
        createDraft: boolean;
        updateDraft: boolean;
        holdDraft: boolean;
        cancelDraft: boolean;
        manageProcurement: boolean;
        requestSupplier: boolean;
        recordSupplier: boolean;
    };
    financialAccounts: Account[];
    createdCustomer: Customer | null;
    completedOrder: CompletedOrder | null;
    /** Finalization rejected because stock changed since the cart was opened. */
    stockConflict: StockConflict | null;
    /** Finalization refused because a promotion changed the amount; the cart was re-priced. */
    priceChange: PriceChange | null;
};

const PRINT_FLAG = 'pos.print_receipt';

export default function PosIndex({
    store,
    warehouses,
    currencyCode,
    defaultWarehouseId,
    memberDefaultWarehouseId,
    storeDefaultWarehouseId,
    activeSale: initialActiveSale,
    heldSales: initialHeldSales,
    brands,
    categories,
    can,
    financialAccounts,
    completedOrder,
    stockConflict: initialStockConflict,
    priceChange: initialPriceChange,
}: Props) {
    const { t } = useI18n();
    const confirm = useConfirm();
    const toast = useToast();
    const pending = usePendingKeys();
    const serialized = useSerializedByKey();

    const [warehouseId, setWarehouseId] = useState<number | null>(initialActiveSale?.warehouse?.id ?? defaultWarehouseId ?? null);
    const [activeSale, setActiveSale] = useState<ActiveSale | null>(initialActiveSale);
    const [heldSales, setHeldSales] = useState<HeldSale[]>(initialHeldSales);
    const [filters, setFilters] = useState<CatalogueFilters>(emptyFilters);
    const { campaigns } = usePosCampaigns();
    const selectPromotion = useCallback((promotion: number | 'all' | null) => setFilters((current) => ({ ...current, promotion })), []);
    // A filter on a campaign that has since ended must not leave the catalogue empty and stuck.
    useEffect(() => {
        if (typeof filters.promotion === 'number' && !campaigns.some((campaign) => campaign.id === filters.promotion)) selectPromotion(null);
        if (filters.promotion === 'all' && campaigns.length === 0) selectPromotion(null);
    }, [campaigns, filters.promotion, selectPromotion]);
    const [panelMode, setPanelMode] = useState<'cart' | 'checkout'>('cart');
    const [reviewData, setReviewData] = useState<ReviewData | null>(null);
    const [reviewError, setReviewError] = useState<string | null>(null);
    const [creditPreview, setCreditPreview] = useState<CreditPreview | null>(null);
    const creditSeqRef = useRef(0);
    const [completing, setCompleting] = useState(false);
    const [showHeld, setShowHeld] = useState(false);
    const [successVisible, setSuccessVisible] = useState(true);
    const isDesktop = useMediaQuery('(min-width: 1024px)');
    // The filter column only fits beside catalogue + cart from 1280px; below that it
    // lives in the same sheet as on mobile so the catalogue keeps usable card widths.
    const filtersInline = useMediaQuery('(min-width: 1280px)');
    const [customerDialog, setCustomerDialog] = useState<null | 'search' | 'create' | 'edit'>(null);
    const [mobileCartOpen, setMobileCartOpen] = useState(false);
    const [mobileFiltersOpen, setMobileFiltersOpen] = useState(false);
    const [stockConflict, setStockConflict] = useState<StockConflict | null>(initialStockConflict);
    const [priceChange, setPriceChange] = useState<PriceChange | null>(initialPriceChange);
    // A manual discount asked on an article that already has a promotion waits here for the seller's confirmation.
    const [extraDiscount, setExtraDiscount] = useState<{ lineId: number; overrides: Record<string, string | number | boolean | null>; confirmation: AdditionalDiscountConfirmation } | null>(null);
    useEffect(() => {
        setPriceChange(initialPriceChange);
        if (initialPriceChange) {
            setReviewData(null);
            setCompleting(false);
            setPanelMode('cart');
            setMobileCartOpen(true);
        }
    }, [initialPriceChange]);
    const [sourcingOpen, setSourcingOpen] = useState(false);
    const [converting, setConverting] = useState(false);

    // A rejected finalization lands back here on the SAME (untouched) cart: close
    // the review, show the cart with the affected articles.
    useEffect(() => {
        setStockConflict(initialStockConflict);
        if (initialStockConflict) {
            setReviewData(null);
            setCompleting(false);
            setPanelMode('cart');
            setMobileCartOpen(true);
        }
    }, [initialStockConflict]);

    // Immediate, optimistic quantity per line so +/- feels instant even while the
    // authoritative server write is in flight. Cleared once the server response
    // for that exact value lands (server value then becomes the source of truth).
    const [optimisticQty, setOptimisticQty] = useState<Record<number, number>>({});
    // Product ids showing a brief "added" pulse on their catalogue card.
    const [addedFlash, setAddedFlash] = useState<Record<number, number>>({});

    // Warehouse the cashier explicitly picked for the current sale. It survives
    // ordinary Inertia prop refreshes, but completion starts a new sale context
    // and therefore returns to the server-resolved member default.
    const manualWarehouseRef = useRef<number | null>(null);
    const activeSaleRef = useRef<ActiveSale | null>(initialActiveSale);
    const ensureDraftRef = useRef<Promise<ActiveSale> | null>(null);
    const operationIdRef = useRef<string>('');
    activeSaleRef.current = activeSale;
    const customerGuard = useCustomerCheckoutGuard(activeSale);
    const resetCustomerGuard = customerGuard.reset;

    // An EMPTY cart that the cashier leaves (tab close / reload / navigating away from the POS) is
    // abandoned server-side. Read through a ref so the listener always sees the current cart; the
    // server revalidates (still empty, no history) so a stale or duplicate call can never delete a
    // cart that has products.
    useEffect(() => {
        const abandon = () => {
            const sale = activeSaleRef.current;
            if (sale && sale.lines.length === 0) abandonEmptyCartKeepalive(sale.id);
        };
        window.addEventListener('pagehide', abandon);
        return () => {
            window.removeEventListener('pagehide', abandon);
            abandon();
        };
    }, []);

    useEffect(() => {
        setActiveSale(initialActiveSale);
        setHeldSales(initialHeldSales);
        if (completedOrder) manualWarehouseRef.current = null;
        const manual = completedOrder ? null : manualWarehouseRef.current;
        const manualStillAvailable = manual !== null && warehouses.some((warehouse) => warehouse.id === manual) ? manual : null;
        setWarehouseId(initialActiveSale?.warehouse?.id ?? manualStillAvailable ?? defaultWarehouseId ?? null);
        setOptimisticQty({});
    }, [initialActiveSale, initialHeldSales, defaultWarehouseId, warehouses, completedOrder]);

    // On completion the server redirects back with `completedOrder`; reset the panel
    // and honour a pending "print" request from "Valider & imprimer".
    useEffect(() => {
        if (!completedOrder) return;
        resetCustomerGuard();
        setPanelMode('cart');
        setMobileCartOpen(false);
        setReviewData(null);
        setReviewError(null);
        setCompleting(false);
        setSuccessVisible(true);
        let printed = false;
        try {
            if (sessionStorage.getItem(PRINT_FLAG) === '1') {
                sessionStorage.removeItem(PRINT_FLAG);
                printed = true;
            }
        } catch {
            /* storage unavailable */
        }
        if (printed) {
            toast.info(t('pos.prepareReceipt'), { duration: 1400 });
            window.setTimeout(() => window.print(), 150);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [completedOrder, t, toast, resetCustomerGuard]);

    const sync = useCallback((payload: DraftStatePayload) => {
        activeSaleRef.current = payload.active_sale;
        setActiveSale(payload.active_sale);
        setHeldSales(payload.held_sales);
    }, []);

    /** One-shot POS action with a scoped pending key + toast error surface. */
    const perform = useCallback(
        async (key: string, fn: () => Promise<void>, options: { success?: string } = {}) => {
            const outcome = await pending.run(key, async () => {
                try {
                    await fn();
                    if (options.success) toast.success(options.success);
                    return true;
                } catch (error) {
                    toast.error(posErrorMessage(error, t('pos.operationFailed')));
                    return false;
                }
            });
            return outcome === true;
        },
        [pending, t, toast],
    );

    async function ensureDraft(): Promise<ActiveSale> {
        if (activeSaleRef.current) return activeSaleRef.current;
        if (ensureDraftRef.current) return ensureDraftRef.current;
        if (!warehouseId) throw new Error(t('pos.selectOperationalWarehouse'));

        const creation = (async () => {
            const payload = await posJson<DraftStatePayload>('/pos/drafts', { method: 'POST', body: { warehouse_id: warehouseId } });
            sync(payload);
            if (!payload.active_sale) throw new Error(t('pos.openSaleFailed'));
            return payload.active_sale;
        })();
        ensureDraftRef.current = creation;
        try {
            return await creation;
        } finally {
            ensureDraftRef.current = null;
        }
    }

    function currentLine(lineId: number, fallback: CartLine): CartLine {
        return activeSaleRef.current?.lines.find((line) => line.id === lineId) ?? fallback;
    }

    function lineBody(line: CartLine, overrides: Record<string, string | number | boolean | null>) {
        return {
            line_type: line.line_type,
            product_variant_id: line.product_variant_id ?? null,
            warehouse_id: activeSaleRef.current?.warehouse?.id ?? warehouseId ?? null,
            description: line.line_type === 'custom' ? line.description : null,
            reference: line.reference ?? null,
            unit_label: line.unit_label ?? null,
            quantity: canonicalQuantity(line.quantity),
            unit_price_excl_tax: line.line_type === 'custom' ? line.unit_price_excl_tax : null,
            tax_rate_id: line.tax_rate_id ?? null,
            discount_type: line.discount_type,
            discount_value: line.discount_value,
            ...overrides,
        };
    }

    function addProduct(product: ProductResult) {
        void perform(`product:add:${product.id}`, async () => {
            const body = { line_type: 'catalog', product_variant_id: product.id, warehouse_id: warehouseId, quantity: '1', discount_type: 'none', discount_value: '0.0000' };
            try {
                const draft = await ensureDraft();
                sync(await posJson<DraftStatePayload>(`/pos/drafts/${draft.id}/lines`, { method: 'POST', body }));
            } catch (error) {
                if (!isStaleDraftError(error)) throw error;
                // The cart was expired/removed server-side: drop the stale id, open a fresh one, retry once.
                activeSaleRef.current = null;
                setActiveSale(null);
                const draft = await ensureDraft();
                sync(await posJson<DraftStatePayload>(`/pos/drafts/${draft.id}/lines`, { method: 'POST', body }));
            }
            const stamp = Date.now();
            setAddedFlash((current) => ({ ...current, [product.id]: stamp }));
            window.setTimeout(() => {
                setAddedFlash((current) => (current[product.id] === stamp ? omitKey(current, product.id) : current));
            }, 1000);
        });
    }

    /** Serialised, latest-wins per line: rapid +/- or discount edits never land out of order. */
    function enqueueLineWrite(lineId: number, overrides: Record<string, string | number | boolean | null>, optimistic?: number) {
        const key = `line:update:${lineId}`;
        if (optimistic !== undefined) {
            setOptimisticQty((current) => ({ ...current, [lineId]: optimistic }));
        }
        serialized.enqueue(key, async () => {
            pending.start(key);
            try {
                const line = currentLine(lineId, { id: lineId } as CartLine);
                sync(await posJson<DraftStatePayload>(`/pos/drafts/${activeSaleRef.current?.id}/lines/${lineId}`, { method: 'PATCH', body: lineBody(line, overrides) }));
                if (optimistic !== undefined) {
                    setOptimisticQty((current) => (current[lineId] === optimistic ? omitKey(current, lineId) : current));
                }
            } catch (error) {
                setOptimisticQty((current) => omitKey(current, lineId));
                const failure = error as PosRequestError;
                if (failure.status === 409 && failure.code === 'additional_discount_confirmation_required' && failure.payload?.confirmation) {
                    setExtraDiscount({ lineId, overrides, confirmation: { ...(failure.payload.confirmation as Omit<AdditionalDiscountConfirmation, 'message'>), message: String(failure.payload.message ?? '') } });
                    return;
                }
                toast.error(posErrorMessage(error, t('pos.operationFailed')));
            } finally {
                pending.stop(key);
            }
        });
    }

    function changeQuantity(line: CartLine, quantity: number) {
        if (!activeSaleRef.current) return;
        const target = Math.max(1, Math.trunc(quantity) || 1);
        enqueueLineWrite(line.id, { quantity: String(target) }, target);
    }

    function changeLineDiscount(line: CartLine, type: CartLine['discount_type'], value: string) {
        if (!activeSaleRef.current) return;
        enqueueLineWrite(line.id, { discount_type: type, discount_value: type === 'none' ? '0' : value });
    }

    function removeLine(line: CartLine) {
        if (!activeSaleRef.current) return;
        void perform(`line:remove:${line.id}`, async () => {
            setOptimisticQty((current) => omitKey(current, line.id));
            sync(await posJson<DraftStatePayload>(`/pos/drafts/${activeSaleRef.current?.id}/lines/${line.id}`, { method: 'DELETE' }));
        });
    }

    /** The seller confirms a Buy X get Y bonus; the server adds the "Offert" line and returns the cart. */
    function acceptBonus(offer: BonusOffer) {
        if (!activeSaleRef.current) return;
        void perform(`bonus:${offer.promotion_id}:${offer.source_line_id}`, async () => {
            sync(await posJson<DraftStatePayload>(`/pos/drafts/${activeSaleRef.current?.id}/bonus-offers`, {
                body: { promotion_id: offer.promotion_id, source_line_id: offer.source_line_id },
            }));
        });
    }

    async function updateDraftFields(fields: Record<string, string | null>) {
        if (!activeSaleRef.current) return;
        sync(await posJson<DraftStatePayload>(`/pos/drafts/${activeSaleRef.current.id}`, { method: 'PATCH', body: fields }));
    }

    /**
     * The Devis sourcing dialogs, pointed at the cart's JSON routes. Every
     * mutation returns the authoritative cart state, so "Articles à sourcer"
     * re-renders with the line's new sourcing state and stays open.
     */
    const cartTransport = useMemo<SourcingTransport>(() => {
        const base = () => `/pos/drafts/${activeSaleRef.current?.id ?? 0}`;
        const run = (call: () => Promise<DraftStatePayload>, callbacks: { onError?: (e: Record<string, string>) => void; onSuccess?: () => void; onFinish?: () => void }) => {
            call()
                .then((payload) => {
                    sync(payload);
                    callbacks.onSuccess?.();
                })
                .catch((error: unknown) => {
                    const errors = (error as { errors?: Record<string, string[]> }).errors;
                    const flat = errors ? Object.fromEntries(Object.entries(errors).map(([key, value]) => [key, value[0]])) : { order: posErrorMessage(error, t('pos.operationFailed')) };
                    callbacks.onError?.(flat);
                })
                .finally(() => callbacks.onFinish?.());
        };

        return {
            recommendationsUrl: (lineId) => `${base()}/lines/${lineId}/supplier-recommendations`,
            optionsUrl: (lineId) => `${base()}/lines/${lineId}/supplier-options`,
            createRequest: (lineId, payload, callbacks) =>
                run(() => posJson<DraftStatePayload>(`${base()}/lines/${lineId}/supplier-requests`, { body: payload }), callbacks),
            recordResult: (requestId, payload, callbacks) =>
                run(() => posJson<DraftStatePayload>(`${base()}/supplier-requests/${requestId}`, { method: 'PATCH', body: payload }), callbacks),
            cancelRequest: (requestId, callbacks) =>
                run(() => posJson<DraftStatePayload>(`${base()}/supplier-requests/${requestId}/cancel`, {}), {
                    ...callbacks,
                    onError: (e) => toast.error(Object.values(e)[0] ?? t('pos.operationFailed')),
                }),
        };
    }, [sync, t, toast]);

    /** "Créer la commande": hand the fully sourced cart over as a Sales Order Draft. */
    async function convertCart() {
        const sale = activeSaleRef.current;
        if (!sale || converting) return;
        setConverting(true);
        try {
            const result = await posJson<DraftStatePayload & { sales_order: { id: number; order_number: string; url: string } }>(`/pos/drafts/${sale.id}/convert`, {});
            sync(result);
            setSourcingOpen(false);
            setStockConflict(null);
            toast.success(t('pos.orderCreated').replace('{number}', result.sales_order.order_number));
            router.visit(result.sales_order.url);
        } catch (error) {
            toast.error(posErrorMessage(error, t('pos.operationFailed')));
        } finally {
            setConverting(false);
        }
    }

    function changeGlobalDiscount(type: 'none' | 'fixed' | 'percentage', value: string) {
        const key = 'discount:global';
        serialized.enqueue(key, async () => {
            pending.start(key);
            try {
                await updateDraftFields({ global_discount_type: type, global_discount_value: type === 'none' ? '0' : value });
            } catch (error) {
                toast.error(posErrorMessage(error, t('pos.operationFailed')));
            } finally {
                pending.stop(key);
            }
        });
    }

    function holdCurrent(startNewSale = false) {
        if (!activeSaleRef.current) return;
        void perform(
            'sale:hold',
            async () => {
                sync(await posJson<DraftStatePayload>(`/pos/drafts/${activeSaleRef.current?.id}/hold`, { method: 'POST', body: { start_new_sale: startNewSale, warehouse_id: warehouseId } }));
                customerGuard.reset();
                setPanelMode('cart');
                setOptimisticQty({});
            },
            { success: t('pos.saleHeld') },
        );
    }

    async function createNewSale() {
        if (activeSaleRef.current && activeSaleRef.current.lines.length > 0) {
            if (!(await confirm({ title: t('pos.holdConfirm') }))) return;
            holdCurrent(true);
            return;
        }
        void perform('sale:new', async () => {
            sync(await posJson<DraftStatePayload>('/pos/drafts', { method: 'POST', body: { warehouse_id: warehouseId } }));
            customerGuard.reset();
            setPanelMode('cart');
            setOptimisticQty({});
        });
    }

    function selectWarehouse(next: number | null) {
        const sale = activeSaleRef.current;
        if (sale?.lines.length) return;

        const previous = sale?.warehouse?.id ?? warehouseId;
        manualWarehouseRef.current = next;
        setWarehouseId(next);
        if (!sale || !next) return;

        void (async () => {
            const saved = await perform('warehouse:change', async () => {
                const payload = await posJson<DraftStatePayload>(`/pos/drafts/${sale.id}`, {
                    method: 'PATCH',
                    body: { warehouse_id: next },
                });
                sync(payload);
                manualWarehouseRef.current = payload.active_sale?.warehouse?.id ?? next;
            });
            if (!saved) {
                manualWarehouseRef.current = previous;
                setWarehouseId(previous);
            }
        })();
    }

    function resumeHeldSale(sale: HeldSale) {
        void perform(
            `sale:resume:${sale.id}`,
            async () => {
                sync(await posJson<DraftStatePayload>(`/pos/drafts/${sale.id}/resume`, { method: 'POST' }));
                customerGuard.reset();
                setShowHeld(false);
                setPanelMode('cart');
                setOptimisticQty({});
            },
            { success: t('pos.saleResumed').replace('{order}', sale.order_number) },
        );
    }

    async function deleteHeldSale(sale: HeldSale) {
        if (!(await confirm({ title: t('pos.deleteHeldConfirm').replace('{order}', sale.order_number), danger: true }))) return;
        void perform(`sale:delete:${sale.id}`, async () => {
            sync(await posJson<DraftStatePayload>(`/pos/drafts/${sale.id}`, { method: 'DELETE', body: { confirm: true } }));
            clearPaymentSnapshot(sale.id);
        });
    }

    /** Resolves true only when the customer is really attached to the draft. */
    async function selectCustomer(customer: Customer): Promise<boolean> {
        if (!activeSaleRef.current) {
            try {
                await ensureDraft();
            } catch (error) {
                toast.error(posErrorMessage(error, t('pos.operationFailed')));
                return false;
            }
        }
        return perform('customer:attach', () => updateDraftFields({ customer_id: String(customer.id) }));
    }

    function detachCustomer() {
        void perform('customer:detach', () => updateDraftFields({ customer_id: null }));
    }

    /** "Passer au paiement", identical in the desktop and mobile layouts. */
    function requestCheckout() {
        const sale = activeSaleRef.current;
        // A customer being attached or removed is not settled yet.
        if (!sale || pending.anyPending('customer:')) return;
        if (customerGuard.allow(sale)) setPanelMode('checkout');
    }

    function identifyCustomer(view: 'search' | 'create') {
        customerGuard.identify();
        setCustomerDialog(view);
    }

    /** Dialog selection: resumes a pending checkout only once the draft really holds the customer. */
    async function chooseCustomer(customer: Customer): Promise<boolean> {
        const attached = await selectCustomer(customer);
        if (attached && customerGuard.consumeResume(activeSaleRef.current, customer.id)) setPanelMode('checkout');
        return attached;
    }

    async function updateCustomerLocal(customer: Customer) {
        setActiveSale((current) => (current ? { ...current, customer } : current));
    }

    async function saveCheckoutState(state: CheckoutState) {
        // perform() reports failures with a toast and resolves false: surface that to the
        // checkout panel so it never believes a rejected save succeeded.
        const saved = await perform('checkout:save', () =>
            updateDraftFields({
                fulfillment_mode: state.fulfillment_mode,
                fulfillment_origin: state.fulfillment_origin,
                shipping_fee: state.shipping_fee || '0',
                delivery_address: state.delivery_address || null,
                delivery_phone: state.delivery_phone || null,
                delivery_notes: state.delivery_notes || null,
            }),
        );
        if (!saved) throw new Error('checkout state not saved');
    }

    function openReview(data: ReviewData) {
        // The customer may have been removed inside the checkout panel.
        if (!activeSaleRef.current || !customerGuard.allow(activeSaleRef.current)) return;
        operationIdRef.current = newOperationId();
        setReviewError(null);
        setCreditPreview(null);
        setReviewData(data);
        // Only the latest review's answer counts (Back, change tenders, reopen: an older response must not win).
        const seq = ++creditSeqRef.current;
        // UAT-FIX-03: show the credit decision for THESE tenders before the irreversible confirmation (read-only; the
        // checkout re-checks under lock). A failed preview never blocks the sale: the server remains the authority.
        if (data.customer) {
            const saleId = activeSaleRef.current.id;
            posJson<CreditPreview>(`/pos/drafts/${saleId}/credit-preview`, {
                body: { payments: data.payments.map((payment) => ({ method: payment.method, amount: payment.amount })) },
            })
                .then((preview) => { if (creditSeqRef.current === seq && activeSaleRef.current?.id === saleId) setCreditPreview(preview); })
                .catch(() => { if (creditSeqRef.current === seq) setCreditPreview(null); });
        }
    }

    function confirmSale(print: boolean) {
        if (completing || !activeSaleRef.current || !reviewData) return;
        setCompleting(true);
        setReviewError(null);
        const previousCompletedId = completedOrder?.id ?? null;
        const submittedDraftId = activeSaleRef.current.id;
        try {
            if (print) sessionStorage.setItem(PRINT_FLAG, '1');
        } catch {
            /* storage unavailable */
        }
        router.post(
            '/pos/sales',
            {
                client_operation_id: operationIdRef.current,
                order_id: activeSaleRef.current.id,
                // What the seller reviewed: the server refuses to charge a different amount.
                expected_total: reviewData.totals.total,
                fulfillment_mode: reviewData.fulfillment_mode,
                fulfillment_origin: reviewData.fulfillment_origin,
                payments: reviewData.payments.map((payment) => ({
                    method: payment.method,
                    financial_account_id: payment.financial_account_id,
                    amount: payment.amount,
                    cash_received: payment.method === 'cash' ? payment.cash_received : null,
                    reference: payment.reference,
                })),
            },
            {
                preserveScroll: true,
                // Only a confirmed completion (a NEW completed order came back) discards the remembered
                // payment choice; a rejected finalization lands on the same cart and keeps it.
                onSuccess: (page) => {
                    const returned = (page.props as { completedOrder?: { id: number } | null }).completedOrder;
                    if (returned && returned.id !== previousCompletedId) clearPaymentSnapshot(submittedDraftId);
                },
                onError: (pageErrors) => {
                    // Keep the review open with the specific error so the cashier can
                    // correct and retry — the cart and payment context are untouched.
                    setCompleting(false);
                    try {
                        sessionStorage.removeItem(PRINT_FLAG);
                    } catch {
                        /* noop */
                    }
                    const messages = Object.values(pageErrors).flatMap((value) => (Array.isArray(value) ? value : [value]));
                    setReviewError(messages[0] ?? t('pos.saleFailed'));
                },
            },
        );
    }

    const posPending: PosPending = {
        line: (lineId) => pending.isPending(`line:update:${lineId}`),
        removing: (lineId) => pending.isPending(`line:remove:${lineId}`),
        globalDiscount: pending.isPending('discount:global'),
        recalculating: pending.anyPending('line:update:') || pending.isPending('discount:global') || pending.isPending('checkout:save'),
        hold: pending.isPending('sale:hold') || pending.isPending('sale:new'),
    };

    // Cart lines decorated with any optimistic quantity for instant feedback.
    const decoratedSale = useMemo<ActiveSale | null>(() => {
        if (!activeSale) return null;
        if (Object.keys(optimisticQty).length === 0) return activeSale;
        return {
            ...activeSale,
            lines: activeSale.lines.map((line) => (optimisticQty[line.id] !== undefined ? { ...line, quantity: String(optimisticQty[line.id]) } : line)),
        };
    }, [activeSale, optimisticQty]);

    const mobileCartCount = (decoratedSale?.lines ?? []).reduce((carry, line) => carry + Math.trunc(Number(line.quantity) || 0), 0);

    if (!store) {
        return (
            <PosLayout>
                <Head title={t('pos.pointOfSale')} />
                <div className="flex h-full items-center justify-center p-6">
                    <div className="max-w-md rounded-card border border-line bg-surface p-6 shadow-card">
                        <h2 className="text-lg font-semibold text-ink">{t('pos.selectActiveStore')}</h2>
                        <p className="mt-2 text-sm text-ink-muted">{t('pos.selectActiveStoreHelp')}</p>
                        <Link href="/platform" className="mt-4 inline-flex rounded-field bg-primary px-4 py-2 text-sm font-medium text-primary-fg">
                            {t('pos.backDashboard')}
                        </Link>
                    </div>
                </div>
            </PosLayout>
        );
    }

    return (
        <PosLayout>
            <Head title={t('pos.pointOfSale')} />

            <div className="flex h-full min-h-0 flex-col gap-2 p-3">
                {/* Slim workspace strip */}
                <div className="flex shrink-0 flex-wrap items-center gap-2">
                    <label className="flex items-center gap-2 text-[12px] text-ink-muted">
                        {t('pos.warehouse')}
                        <select
                            value={warehouseId ?? ''}
                            onChange={(event) => {
                                const next = event.target.value ? Number(event.target.value) : null;
                                selectWarehouse(next);
                            }}
                            disabled={Boolean(activeSale?.lines.length) || pending.isPending('warehouse:change')}
                            className="h-9 rounded-field border border-line-strong bg-surface px-2 text-[13px] text-ink outline-none focus:border-primary lg:h-8"
                        >
                            <option value="">{t('pos.select')}</option>
                            {warehouses.map((warehouse) => (
                                <option key={warehouse.id} value={warehouse.id}>
                                    {warehouse.name} · {warehouse.code}
                                    {warehouse.kind ? ` — ${t(warehouse.kind === 'depot' ? 'pos.locationKind.depot' : 'pos.locationKind.store')}` : ''}
                                    {warehouse.id === (storeDefaultWarehouseId ?? memberDefaultWarehouseId) ? ` (${t('pos.default')})` : ''}
                                </option>
                            ))}
                        </select>
                    </label>
                    {!filtersInline && (
                        <button
                            type="button"
                            onClick={() => setMobileFiltersOpen(true)}
                            className="relative flex h-9 items-center gap-1.5 rounded-field border border-line-strong bg-surface px-3 text-[13px] font-medium text-ink-muted transition-soft hover:text-ink"
                        >
                            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.8"><path d="M4 6h16M7 12h10M10 18h4" /></svg>
                            {t('pos.filters')}
                            {filtersActive(filters) && <span className="absolute -end-1 -top-1 size-2.5 rounded-full bg-primary" />}
                        </button>
                    )}
                </div>

                {isDesktop ? (
                    /* 3-zone workspace */
                    <div className="flex min-h-0 flex-1 gap-3">
                        {filtersInline && <PosFilters brands={brands} categories={categories} value={filters} onChange={setFilters} campaigns={campaigns} />}

                        <div className="flex min-h-0 min-w-0 flex-1">
                            <PosCatalogue
                                warehouseId={warehouseId}
                                filters={filters}
                                isAdding={(id) => pending.isPending(`product:add:${id}`)}
                                justAdded={(id) => addedFlash[id] !== undefined}
                                onAdd={addProduct}
                                campaigns={campaigns}
                                onSelectPromotion={selectPromotion}
                            />
                        </div>

                        <div className="flex w-[23rem] shrink-0 flex-col overflow-hidden rounded-card border border-line bg-surface shadow-card xl:w-[26rem]">
                            {panelMode === 'cart' || !activeSale ? (
                                <PosCartPanel
                                    sale={decoratedSale}
                                    currencyCode={currencyCode}
                                    pending={posPending}
                                    canApplyDiscount={can.applyDiscount}
                                    heldCount={heldSales.length}
                                    stockConflict={stockConflict}
                                    onDismissConflict={() => setStockConflict(null)}
                                    onOpenSourcing={() => setSourcingOpen(true)}
                                    onQuantityChange={changeQuantity}
                                    onDiscountChange={changeLineDiscount}
                                    onRemove={removeLine}
                                    onAcceptBonus={acceptBonus}
                                    onGlobalDiscountChange={changeGlobalDiscount}
                                    onHold={() => holdCurrent(false)}
                                    onNewSale={createNewSale}
                                    onOpenHeld={() => setShowHeld(true)}
                                    onCheckout={requestCheckout}
                                    customer={activeSale?.customer ?? null}
                                    attachingCustomer={pending.anyPending('customer:')}
                                    onOpenCustomer={() => setCustomerDialog('search')}
                                />
                            ) : (
                                <PosCheckoutPanel
                                    key={activeSale.id}
                                    sale={activeSale}
                                    currencyCode={currencyCode}
                                    financialAccounts={financialAccounts}
                                    canUpdateCustomer={can.updateCustomer}
                                    savingCheckout={pending.isPending('checkout:save')}
                                    attachingCustomer={pending.anyPending('customer:')}
                                    onBack={() => setPanelMode('cart')}
                                    onOpenCustomer={setCustomerDialog}
                                    onCustomerDetach={detachCustomer}
                                    onCheckoutStateSave={saveCheckoutState}
                                    onReview={openReview}
                                />
                            )}
                        </div>
                    </div>
                ) : (
                    /* Mobile: catalogue full-width, cart reachable via a sticky bar + full-screen overlay */
                    <div className="flex min-h-0 flex-1 flex-col gap-2">
                        <div className="flex min-h-0 flex-1">
                            <PosCatalogue
                                warehouseId={warehouseId}
                                filters={filters}
                                isAdding={(id) => pending.isPending(`product:add:${id}`)}
                                justAdded={(id) => addedFlash[id] !== undefined}
                                onAdd={addProduct}
                                campaigns={campaigns}
                                onSelectPromotion={selectPromotion}
                            />
                        </div>

                        {mobileCartCount > 0 && (
                            <button
                                type="button"
                                onClick={() => setMobileCartOpen(true)}
                                className="flex shrink-0 items-center justify-between gap-3 rounded-card bg-primary px-4 py-3.5 text-primary-fg shadow-pop transition-soft hover:bg-primary-hover"
                            >
                                <span className="flex items-center gap-2 text-sm font-semibold">
                                    <span className="grid size-6 shrink-0 place-items-center rounded-full bg-primary-fg/20 text-[12px]">{mobileCartCount}</span>
                                    {t('pos.viewCart')}
                                </span>
                                <span className="text-sm font-semibold">
                                    <Money value={decoratedSale?.summary?.total ?? '0'} currency={currencyCode} />
                                </span>
                            </button>
                        )}
                    </div>
                )}
            </div>

            {!isDesktop && mobileCartOpen && activeSale && (
                <div className="fixed inset-0 z-40 flex flex-col bg-surface">
                    {panelMode === 'cart' ? (
                        <PosCartPanel
                            sale={decoratedSale}
                            currencyCode={currencyCode}
                            pending={posPending}
                            canApplyDiscount={can.applyDiscount}
                            heldCount={heldSales.length}
                            stockConflict={stockConflict}
                            onDismissConflict={() => setStockConflict(null)}
                            onOpenSourcing={() => setSourcingOpen(true)}
                            onQuantityChange={changeQuantity}
                            onDiscountChange={changeLineDiscount}
                            onRemove={removeLine}
                            onAcceptBonus={acceptBonus}
                            onGlobalDiscountChange={changeGlobalDiscount}
                            onHold={() => holdCurrent(false)}
                            onNewSale={createNewSale}
                            onOpenHeld={() => setShowHeld(true)}
                            onCheckout={requestCheckout}
                            customer={activeSale?.customer ?? null}
                            attachingCustomer={pending.anyPending('customer:')}
                            onOpenCustomer={() => setCustomerDialog('search')}
                            onMobileBack={() => setMobileCartOpen(false)}
                        />
                    ) : (
                        <PosCheckoutPanel
                            key={activeSale.id}
                            sale={activeSale}
                            currencyCode={currencyCode}
                            financialAccounts={financialAccounts}
                            canUpdateCustomer={can.updateCustomer}
                            savingCheckout={pending.isPending('checkout:save')}
                            attachingCustomer={pending.anyPending('customer:')}
                            onBack={() => setPanelMode('cart')}
                            onOpenCustomer={setCustomerDialog}
                            onCustomerDetach={detachCustomer}
                            onCheckoutStateSave={saveCheckoutState}
                            onReview={openReview}
                        />
                    )}
                </div>
            )}

            <PosCustomerDialog
                open={customerDialog !== null}
                initialView={customerDialog ?? 'search'}
                current={activeSale?.customer ?? null}
                canCreate={can.createCustomer}
                canUpdate={can.updateCustomer}
                attaching={pending.anyPending('customer:')}
                onClose={() => {
                    customerGuard.cancel();
                    setCustomerDialog(null);
                }}
                onSelect={chooseCustomer}
                onUpdated={updateCustomerLocal}
                onRemove={detachCustomer}
            />

            <PosCustomerPrompt
                open={customerGuard.promptOpen}
                onSelect={() => identifyCustomer('search')}
                onWalkIn={() => {
                    customerGuard.continueAsWalkIn();
                    setPanelMode('checkout');
                }}
                onCancel={customerGuard.cancel}
            />

            <Sheet
                open={!filtersInline && mobileFiltersOpen}
                onClose={() => setMobileFiltersOpen(false)}
                side={isDesktop ? 'left' : 'bottom'}
                widthClassName="max-w-sm"
                footer={
                    <button
                        type="button"
                        onClick={() => setMobileFiltersOpen(false)}
                        className="flex min-h-11 w-full items-center justify-center rounded-field bg-primary px-4 text-sm font-semibold text-primary-fg transition-soft hover:bg-primary-hover"
                    >
                        {t('pos.viewResults')}
                    </button>
                }
            >
                <PosFilters variant="sheet" brands={brands} categories={categories} value={filters} onChange={setFilters} campaigns={campaigns} />
            </Sheet>

            <HeldSalesDrawer
                open={showHeld}
                sales={heldSales}
                resumingId={(id) => pending.isPending(`sale:resume:${id}`)}
                deletingId={(id) => pending.isPending(`sale:delete:${id}`)}
                onClose={() => setShowHeld(false)}
                onResume={resumeHeldSale}
                onDelete={deleteHeldSale}
            />

            {activeSale && sourcingOpen && (
                <PosSourcingModal
                    open
                    sale={activeSale}
                    transport={cartTransport}
                    can={{ request: can.requestSupplier, record: can.recordSupplier, convert: can.updateDraft }}
                    converting={converting}
                    onConvert={() => void convertCart()}
                    onClose={() => setSourcingOpen(false)}
                />
            )}

            {activeSale && (
                <PosReviewModal
                    open={reviewData !== null}
                    data={reviewData}
                    sale={activeSale}
                    currencyCode={currencyCode}
                    busy={completing}
                    error={reviewError}
                    credit={creditPreview}
                    onBack={() => {
                        setReviewData(null);
                        setReviewError(null);
                        setCreditPreview(null);
                    }}
                    onConfirm={confirmSale}
                />
            )}

            <PosPriceChangeDialog change={priceChange} currencyCode={currencyCode} onAcknowledge={() => setPriceChange(null)} />
            <PosAdditionalDiscountDialog
                confirmation={extraDiscount?.confirmation ?? null}
                currencyCode={currencyCode}
                onCancel={() => setExtraDiscount(null)}
                onConfirm={() => {
                    if (!extraDiscount) return;
                    const pendingRequest = extraDiscount;
                    setExtraDiscount(null);
                    enqueueLineWrite(pendingRequest.lineId, { ...pendingRequest.overrides, confirm_additional_discount: true });
                }}
            />

            {completedOrder && successVisible && (
                <PosSuccessToast
                    order={completedOrder}
                    onPrint={() => window.print()}
                    onNewSale={createNewSale}
                    onDismiss={() => setSuccessVisible(false)}
                />
            )}

            {completedOrder && (
                <PosReceipt
                    storeName={store.name}
                    order={{
                        order_number: completedOrder.order_number,
                        customer_name: completedOrder.customer_name,
                        ordered_at: completedOrder.ordered_at,
                        subtotal_excl_tax: completedOrder.subtotal_excl_tax,
                        discount_total: completedOrder.discount_total,
                        tax_total: completedOrder.tax_total,
                        total_incl_tax: completedOrder.total_incl_tax,
                        currency_code: completedOrder.currency_code,
                        paid: completedOrder.paid,
                        remaining: completedOrder.remaining,
                        payments: completedOrder.payments,
                    }}
                    lines={completedOrder.lines}
                />
            )}
        </PosLayout>
    );
}

/**
 * The POS line endpoint requires `quantity` on every update and validates it
 * against `^[1-9]\d*$` (whole physical units). The draft payload exposes it as a
 * DECIMAL(19,4) string ("2.0000"), so it must be sent back in canonical integer
 * form — never the display/server-cast value.
 */
function canonicalQuantity(value: string | number): string {
    const whole = Math.trunc(Number(value));
    return String(Number.isFinite(whole) && whole >= 1 ? whole : 1);
}

function omitKey<T extends Record<number, unknown>>(source: T, key: number): T {
    if (source[key] === undefined) return source;
    const next = { ...source };
    delete next[key];
    return next;
}

function posErrorMessage(error: unknown, fallback: string): string {
    if (error && typeof error === 'object' && 'errors' in error) {
        const values = Object.values((error as { errors?: Record<string, string[]> }).errors ?? {}).flat();
        if (values.length > 0) return values[0];
    }
    if (error instanceof Error && error.message) return error.message;
    return fallback;
}
