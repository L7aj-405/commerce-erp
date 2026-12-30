<?php

namespace App\Http\Controllers;

use App\Actions\Pos\CancelCartSupplierRequestAction;
use App\Actions\Pos\ConvertPosCartToSalesOrderDraftAction;
use App\Actions\Pos\CreateCartSupplierRequestAction;
use App\Actions\Pos\CreatePosSaleAction;
use App\Actions\Pos\RecordCartSupplierAvailabilityAction;
use App\Actions\Sales\CancelSalesOrderAction;
use App\Actions\Sales\CreateSalesOrderAction;
use App\Actions\Sales\RemoveSalesOrderLineAction;
use App\Actions\Sales\SaveSalesOrderLineAction;
use App\Actions\Sales\UpdateSalesOrderAction;
use App\Enums\CatalogStatus;
use App\Enums\CustomerStatus;
use App\Enums\CustomerType;
use App\Enums\PaymentMethod;
use App\Enums\PosFulfillmentOrigin;
use App\Enums\SalesOrderDiscountType;
use App\Enums\SalesOrderSource;
use App\Enums\SalesOrderStatus;
use App\Enums\WarehouseStatus;
use App\Exceptions\Pos\PosStockConflictException;
use App\Http\Requests\Pos\CompletePosSaleRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\FinancialAccount;
use App\Models\InventoryBalance;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\QuotationSupplierAvailabilityRequest;
use App\Models\SalesOrder;
use App\Models\SalesOrderLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\ActiveTenantContext;
use App\Services\AuditLogger;
use App\Services\CustomerManager;
use App\Services\Finance\CustomerCreditGuard;
use App\Services\Pos\PosCartSourcing;
use App\Services\Pos\PosDraftLifecycle;
use App\Services\Pos\PosDraftPriceRevalidator;
use App\Services\Pos\PosLocations;
use App\Services\PosDraftCheckoutCalculator;
use App\Services\Procurement\SupplierAvailabilityRequestRules;
use App\Services\Procurement\SupplierCatalogQuery;
use App\Services\Procurement\SupplierOptionsQuery;
use App\Services\Procurement\SupplierRecommendationService;
use App\Services\ProductPriceResolver;
use App\Services\Promotions\PosPromotionPresenter;
use App\Services\Promotions\PromotionBonusService;
use App\Services\SalesOrderPaymentCalculator;
use App\Support\BusinessTime;
use App\Support\Decimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PosController extends Controller
{
    /**
     * Encrypted cookie identifying this POS terminal (browser/device). Each
     * terminal of a Store has its own active cart. It only selects among carts
     * of the active organisation + Store — never a source of tenancy.
     */
    public const TERMINAL_COOKIE = 'pos_terminal';

    public function index(
        Request $request,
        ActiveTenantContext $context,
        SalesOrderPaymentCalculator $paymentCalculator,
        PosDraftCheckoutCalculator $posSummary,
    ): Response {
        $organization = $context->organizationOrFail();
        $this->authorizePosAccess($request, $organization);
        $store = $context->store();

        // The terminal identity lives in a long-lived encrypted cookie; a browser
        // opening the POS for the first time gets one (used from its next call).
        $terminal = $this->terminalId($request);
        if ($terminal === null) {
            Cookie::queue(Cookie::make(self::TERMINAL_COOKIE, (string) Str::uuid(), 60 * 24 * 365 * 5));
        }

        $locations = app(PosLocations::class);
        $warehouses = $store
            ? $locations->eligible($organization, $store)->map(fn (Warehouse $w) => [
                'id' => $w->id, 'name' => $w->name, 'code' => $w->code, 'kind' => PosLocations::kind($w),
            ])->values()
            : collect();

        // Member's own default (shown as "(défaut)") and the resolved default:
        // Store default location → member default → first eligible location.
        $memberDefaultWarehouseId = $store ? $locations->memberDefaultId($organization, $store, $request->user()) : null;
        $storeDefaultWarehouseId = $store?->default_warehouse_id && $warehouses->contains('id', (int) $store->default_warehouse_id)
            ? (int) $store->default_warehouse_id : null;

        // Fallback to the client's abandon call: empty carts of this terminal idle past the short grace
        // (a refresh / closed tab / lost request) are removed instead of lingering as orphans.
        if ($store && $terminal && $request->user()->hasPermission($organization, 'sales_orders.update')) {
            $this->lifecycle()->abandonEmptyCarts($request->user(), $organization, $store, $terminal, null, (int) config('pos.drafts.empty_abandon_seconds', 20));
        }

        $activeSaleModel = $store ? $this->activeDraft($organization, $store, $terminal) : null;

        $initialWarehouseId = $store ? $locations->defaultId($organization, $store, $request->user()) : null;
        if (
            $activeSaleModel
            && $initialWarehouseId
            && $request->user()->hasPermission($organization, 'sales_orders.update')
        ) {
            $activeSaleModel = $this->initializeEmptyDraftWarehouse($activeSaleModel, (int) $initialWarehouseId);
        }

        $heldSaleModels = $store ? $this->heldDraftQuery($organization, $store)
            ->with(['customer:id,display_name', 'posWarehouse:id,name,code', 'lines'])
            ->latest('pos_held_at')
            ->limit(20)
            ->get() : collect();

        $completedOrderModel = $store && $request->session()->has('pos.completed_order_id')
            ? SalesOrder::query()
                ->where('organization_id', $organization->getKey())
                ->where('store_id', $store->getKey())
                ->where('source', SalesOrderSource::Pos->value)
                ->whereKey($request->session()->get('pos.completed_order_id'))
                ->with(['paymentAllocations.payment.financialAccount:id,name,code,type', 'lines.allocations'])
                ->first(['id', 'organization_id', 'order_number', 'client_operation_id', 'customer_name', 'ordered_at', 'subtotal_excl_tax', 'discount_total', 'tax_total', 'total_incl_tax', 'currency_code', 'status', 'fulfillment_status', 'payment_status', 'pos_warehouse_id'])
            : null;

        $canCreatePayment = $request->user()->hasPermission($organization, 'payments.create');
        $financialAccounts = $store && $canCreatePayment
            ? FinancialAccount::query()
                ->where('organization_id', $organization->getKey())
                ->where('status', 'active')
                ->where('currency_code', config('platform.currency_code', 'MAD'))
                ->orderBy('name')
                ->get(['id', 'name', 'code', 'type', 'currency_code', 'accepted_methods'])
            : collect();

        return Inertia::render('Pos/Index', [
            'store' => $store?->only(['id', 'name', 'code']),
            'warehouses' => $warehouses,
            'currencyCode' => config('platform.currency_code', 'MAD'),
            // A line-bearing sale keeps its warehouse. An empty draft is safely
            // reinitialized to the member default, then the legacy fallback.
            'defaultWarehouseId' => $activeSaleModel?->pos_warehouse_id ?? $initialWarehouseId,
            'memberDefaultWarehouseId' => $memberDefaultWarehouseId,
            'storeDefaultWarehouseId' => $storeDefaultWarehouseId,
            'activeSale' => $activeSaleModel ? $this->draftPayload($activeSaleModel, $posSummary) : null,
            'heldSales' => $heldSaleModels->map(fn (SalesOrder $order) => $this->heldSalePayload($order))->values(),
            'completedOrder' => $completedOrderModel ? $this->completedOrder($completedOrderModel, $paymentCalculator, $request->session()->get('pos.completed_tenders', [])) : null,
            'createdCustomer' => $request->session()->get('pos.created_customer'),
            // Set by a finalization rejected for a stock conflict: the operator is
            // back on the SAME cart, with the affected articles listed.
            'stockConflict' => $request->session()->get('pos.stock_conflict'),
            'priceChange' => $request->session()->get('pos.price_change'),
            'financialAccounts' => $financialAccounts,
            'brands' => Brand::query()->where('organization_id', $organization->getKey())->where('status', CatalogStatus::Active->value)->orderBy('name')->get(['id', 'name']),
            'categories' => Category::query()->where('organization_id', $organization->getKey())->where('status', CatalogStatus::Active->value)->orderBy('name')->get(['id', 'name']),
            'suppliers' => $request->user()->hasPermission($organization, 'procurement.manage')
                ? Supplier::query()->where('organization_id', $organization->getKey())->where('active', true)->orderBy('name')->get(['id', 'name'])
                : collect(),
            'can' => [
                'createCustomer' => $request->user()->hasPermission($organization, 'customers.create'),
                'updateCustomer' => $request->user()->hasPermission($organization, 'customers.update'),
                'overridePrice' => $request->user()->hasPermission($organization, 'sales_orders.override_price'),
                'applyDiscount' => $request->user()->hasPermission($organization, 'sales_orders.apply_discount'),
                'createPayment' => $canCreatePayment,
                'createDraft' => $request->user()->hasPermission($organization, 'sales_orders.create'),
                'updateDraft' => $request->user()->hasPermission($organization, 'sales_orders.update'),
                'holdDraft' => $request->user()->hasPermission($organization, 'sales_orders.update'),
                'cancelDraft' => $request->user()->hasPermission($organization, 'sales_orders.cancel'),
                'manageProcurement' => $request->user()->hasPermission($organization, 'procurement.manage'),
                // Same permissions the canonical cart sourcing actions enforce.
                'requestSupplier' => $request->user()->hasPermission($organization, 'sales_orders.update')
                    && $request->user()->hasPermission($organization, 'suppliers.view'),
                'recordSupplier' => $request->user()->hasPermission($organization, 'procurement.manage'),
            ],
        ]);
    }

    /**
     * Live campaigns of the active organisation/store, for the POS announcement bar and filters.
     * Evaluated against the clock on every call, so an ended campaign is simply absent.
     */
    public function promotions(Request $request, ActiveTenantContext $context, PosPromotionPresenter $promotions): JsonResponse
    {
        [$organization] = $this->operationalContext($request, $context);
        abort_unless(
            $request->user()->hasPermission($organization, 'products.view')
            && $request->user()->hasPermission($organization, 'inventory.view'),
            403,
        );

        return response()->json([
            'data' => $promotions->campaigns((int) $organization->getKey(), $context->store()?->getKey(), SalesOrderSource::Pos->value),
        ]);
    }

    public function products(Request $request, ActiveTenantContext $context, ProductPriceResolver $priceResolver, PosPromotionPresenter $promotions): JsonResponse
    {
        [$organization] = $this->operationalContext($request, $context);
        $store = $context->store();
        abort_unless(
            $request->user()->hasPermission($organization, 'products.view')
            && $request->user()->hasPermission($organization, 'inventory.view'),
            403,
        );

        $filters = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'search' => ['nullable', 'string', 'max:255'],
            'barcode' => ['nullable', 'string', 'max:255'],
            'brand_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'availability' => ['nullable', 'in:all,in_stock,out_of_stock'],
            'price_min' => ['nullable', 'numeric', 'min:0'],
            'price_max' => ['nullable', 'numeric', 'min:0'],
            'promotion' => ['nullable', 'string', 'regex:/^(all|[0-9]+)$/'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $warehouse = $this->warehouse($organization, (int) $filters['warehouse_id']);
        $storeId = $store?->getKey() ? (int) $store->getKey() : null;
        $liveCampaigns = $promotions->liveFor((int) $organization->getKey(), $storeId, SalesOrderSource::Pos->value);

        // Phase 4: Test Mode reads the Test stock ledger (routed table).
        $balances = InventoryBalance::environmentTable();
        $organizationAvailability = InventoryBalance::query()
            ->select($balances.'.product_variant_id')
            ->selectRaw("SUM({$balances}.on_hand - {$balances}.reserved) as total_available")
            ->join('warehouses', function ($join) use ($organization, $balances) {
                $join->on('warehouses.id', '=', $balances.'.warehouse_id')
                    ->where('warehouses.organization_id', '=', $organization->getKey())
                    ->where('warehouses.status', '=', WarehouseStatus::Active->value);
            })
            ->where($balances.'.organization_id', $organization->getKey())
            ->groupBy($balances.'.product_variant_id');

        $variants = ProductVariant::query()
            ->leftJoinSub($organizationAvailability, 'organization_stock', function ($join) {
                $join->on('organization_stock.product_variant_id', '=', 'product_variants.id');
            })
            ->where('product_variants.organization_id', $organization->getKey())
            ->where('product_variants.status', CatalogStatus::Active->value)
            ->whereHas('product', function ($query) use ($filters) {
                $query->where('status', CatalogStatus::Active->value)
                    ->when($filters['brand_id'] ?? null, fn ($q, $brandId) => $q->where('brand_id', $brandId))
                    ->when($filters['category_id'] ?? null, fn ($q, $categoryId) => $q->where('default_category_id', $categoryId));
            })
            ->when($filters['barcode'] ?? null, fn ($query, string $barcode) => $query->where('barcode', trim($barcode)))
            ->when($filters['promotion'] ?? null, fn ($query, string $promotion) => $promotions->constrainCatalogue($query, $promotion, $liveCampaigns, $storeId, SalesOrderSource::Pos->value))
            ->when(isset($filters['price_min']), fn ($query) => $query->where('default_sale_price', '>=', (string) $filters['price_min']))
            ->when(isset($filters['price_max']), fn ($query) => $query->where('default_sale_price', '<=', (string) $filters['price_max']))
            ->when($filters['search'] ?? null, fn ($query, string $search) => $query->where(fn ($query) => $query
                ->where('product_variants.sku', 'like', "%{$search}%")
                ->orWhere('product_variants.reference', 'like', "%{$search}%")
                ->orWhere('product_variants.barcode', 'like', "%{$search}%")
                ->orWhereHas('product', fn ($q) => $q
                    ->where('name', 'like', "%{$search}%")
                    ->orWhereHas('brand', fn ($brand) => $brand->where('name', 'like', "%{$search}%")))))
            ->when(($filters['availability'] ?? 'all') === 'in_stock', fn ($query) => $query
                ->whereRaw('COALESCE(organization_stock.total_available, 0) > 0'))
            ->when(($filters['availability'] ?? 'all') === 'out_of_stock', fn ($query) => $query
                ->whereRaw('COALESCE(organization_stock.total_available, 0) <= 0'))
            ->with([
                'product:id,name,image_url,brand_id,default_category_id',
                'product.brand:id,name',
                'taxRate:id,name,rate',
                'inventoryBalances' => fn ($query) => $query->where('warehouse_id', $warehouse->getKey()),
            ])
            ->select([
                'product_variants.id', 'product_variants.organization_id', 'product_variants.product_id',
                'product_variants.label', 'product_variants.sku', 'product_variants.reference',
                'product_variants.barcode', 'product_variants.image_url', 'product_variants.default_sale_price',
                'product_variants.public_price_ttc', 'product_variants.unit_price_ht', 'product_variants.tax_rate_id',
                'product_variants.regular_sale_price', 'product_variants.promotional_sale_price',
            ])
            ->selectRaw('COALESCE(organization_stock.total_available, 0) as organization_total_available')
            ->orderByRaw('CASE WHEN COALESCE(organization_stock.total_available, 0) > 0 THEN 0 ELSE 1 END')
            ->orderBy('product_variants.product_id')
            ->orderByRaw('CASE WHEN product_variants.sku IS NULL OR product_variants.sku = ? THEN 1 ELSE 0 END', [''])
            ->orderBy('product_variants.sku')
            ->paginate(($filters['barcode'] ?? null) ? 1 : 24)
            ->withQueryString();

        $defaultTaxRate = $priceResolver->defaultTaxRate($store, $organization->getKey());

        $items = $variants->getCollection()->map(function (ProductVariant $variant) use ($priceResolver, $defaultTaxRate, $promotions, $liveCampaigns, $storeId) {
            $balance = $variant->inventoryBalances->first();
            $price = $priceResolver->resolveWith($variant, $defaultTaxRate);

            return [
                'id' => $variant->getKey(),
                'product_name' => $variant->product->name,
                'variant_name' => $variant->label,
                'sku' => $variant->sku,
                'reference' => $variant->reference,
                'barcode' => $variant->barcode,
                // The variant's own WooCommerce (or manually set) image first —
                // never the parent Product's image unconditionally (§ variant
                // image bug fix). Falls back to the parent when the variant has
                // none of its own.
                'image_url' => $variant->image_url ?? $variant->product->image_url,
                'brand' => $variant->product->brand?->only(['id', 'name']),
                'unit_price_excl_tax' => $price['unit_price_ht'] ?? '0.0000',
                'unit_price_incl_tax' => $price['unit_price_ttc'] ?? $variant->default_sale_price,
                'default_sale_price' => $variant->default_sale_price,
                // Imported promotion (display only): original price + discount %, or null.
                'imported_promotion' => $priceResolver->importedPromotion($variant, $price),
                // A live ERP campaign (server-evaluated, quantity 1); null when none applies.
                'promotion' => $promotions->productPromotion($variant, $price, $storeId, SalesOrderSource::Pos->value, $liveCampaigns),
                // A "buy X get Y free" offer the card advertises (never a price change), or null.
                'bonus_offer' => $promotions->productBonus($variant, $storeId, SalesOrderSource::Pos->value, $liveCampaigns),
                'tax_rate' => $price['tax_rate_id'] ? ['id' => $price['tax_rate_id'], 'name' => $price['tax_name'], 'rate' => $price['tax_rate_value']] : null,
                'ht_source' => $price['ht_source'],
                'tax_config_missing' => $price['config_missing'],
                'stock' => [
                    'on_hand' => $balance?->on_hand ?? '0.0000',
                    'reserved' => $balance?->reserved ?? '0.0000',
                    'available' => $balance?->available ?? '0.0000',
                    'total_available' => Decimal::normalize($variant->getAttribute('organization_total_available') ?? '0'),
                ],
            ];
        })->values();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $variants->currentPage(),
                'has_more' => $variants->hasMorePages(),
                'next_page' => $variants->hasMorePages() ? $variants->currentPage() + 1 : null,
            ],
        ]);
    }

    public function customers(Request $request, ActiveTenantContext $context): JsonResponse
    {
        [$organization] = $this->operationalContext($request, $context);
        $this->authorize('viewAny', [Customer::class, $organization]);
        $filters = $request->validate(['search' => ['nullable', 'string', 'max:255']]);
        $search = trim((string) ($filters['search'] ?? ''));

        $customers = Customer::query()
            ->where('organization_id', $organization->getKey())
            ->where('status', CustomerStatus::Active->value)
            ->when($search !== '', fn ($query) => $query
                ->where(fn ($inner) => $inner
                    ->where('display_name', 'like', "%{$search}%")
                    ->orWhere('company_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")))
            ->when($search !== '', fn ($query) => $query->orderBy('display_name'), fn ($query) => $query->latest('updated_at'))
            ->limit(20)
            ->get(['id', 'type', 'display_name', 'company_name', 'phone', 'email', 'tax_identifier', 'billing_address']);

        return response()->json(['data' => $customers]);
    }

    public function storeCustomer(Request $request, ActiveTenantContext $context, CustomerManager $manager): JsonResponse|RedirectResponse
    {
        [$organization] = $this->operationalContext($request, $context);
        $this->authorize('create', [Customer::class, $organization]);

        $data = $request->validate([
            'type' => ['required', Rule::enum(CustomerType::class)],
            'display_name' => ['nullable', 'string', 'max:255', 'required_if:type,individual'],
            'company_name' => ['nullable', 'string', 'max:255', 'required_if:type,company'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:255'],
            'tax_identifier' => ['nullable', 'string', 'max:128'],
            'billing_address' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $customer = $manager->create($request->user(), $organization, $manager->quickAttributes($data));

        $payload = $customer->only([
            'id', 'type', 'display_name', 'company_name', 'phone', 'email', 'tax_identifier', 'billing_address',
        ]);

        if ($request->expectsJson()) {
            return response()->json(['data' => $payload], 201);
        }

        return redirect()->route('pos.index')->with('pos.created_customer', $payload);
    }

    public function updateCustomer(Request $request, ActiveTenantContext $context, Customer $customer, CustomerManager $manager): JsonResponse
    {
        [$organization] = $this->operationalContext($request, $context);
        abort_unless($customer->organization_id === $organization->getKey(), 404);
        $this->authorize('update', $customer);

        $data = $request->validate([
            'type' => ['required', Rule::enum(CustomerType::class)],
            'display_name' => ['nullable', 'string', 'max:255', 'required_if:type,individual'],
            'company_name' => ['nullable', 'string', 'max:255', 'required_if:type,company'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:64'],
            'email' => ['nullable', 'email', 'max:255'],
            'tax_identifier' => ['nullable', 'string', 'max:128'],
            'billing_address' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);

        $customer = $manager->update($request->user(), $customer, [
            'type' => $data['type'],
            'display_name' => $data['type'] === 'company'
                ? trim((string) ($data['company_name'] ?? $data['contact_name']))
                : trim((string) $data['display_name']),
            'company_name' => $data['type'] === 'company' ? trim((string) $data['company_name']) : null,
            // A field the client did not send is KEPT (a quick edit never clears advanced identity data it did not show);
            // a field sent empty is cleared on purpose.
            'phone' => $request->has('phone') ? (filled($data['phone'] ?? null) ? trim((string) $data['phone']) : null) : $customer->phone,
            'email' => $request->has('email') ? (filled($data['email'] ?? null) ? trim((string) $data['email']) : null) : $customer->email,
            'tax_identifier' => $request->has('tax_identifier') ? (filled($data['tax_identifier'] ?? null) ? trim((string) $data['tax_identifier']) : null) : $customer->tax_identifier,
            'billing_address' => $request->has('billing_address') ? (filled($data['billing_address'] ?? null) ? trim((string) $data['billing_address']) : null) : $customer->billing_address,
            'notes' => $request->has('notes') ? ($data['notes'] ?? null) : $customer->notes,
            'status' => $customer->status->value,
        ]);

        return response()->json([
            'data' => $customer->only([
                'id', 'type', 'display_name', 'company_name', 'phone', 'email', 'tax_identifier', 'billing_address',
            ]),
        ]);
    }

    public function storeDraft(Request $request, ActiveTenantContext $context, CreateSalesOrderAction $createOrder, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('create', [SalesOrder::class, $organization, $store]);
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer'],
            'customer_id' => ['nullable', 'integer'],
        ]);

        $warehouse = app(PosLocations::class)->assertEligible($organization, $store, (int) $data['warehouse_id']);
        $terminal = $this->terminalId($request);

        // Creation is serialized per Store: rapid double clicks, retries and two tabs of
        // the same terminal all queue on this lock and re-read, so only ONE draft exists.
        $active = DB::transaction(function () use ($request, $organization, $store, $terminal, $data, $warehouse, $createOrder) {
            Store::query()->whereKey($store->getKey())->lockForUpdate()->first();
            $active = $this->activeDraft($organization, $store, $terminal);

            if (! $active) {
                $active = $createOrder->execute($request->user(), $organization, $store, [
                    'customer_id' => $data['customer_id'] ?? null,
                    'sale_date' => BusinessTime::today($organization),
                    'currency_code' => config('platform.currency_code', 'MAD'),
                    'notes' => null,
                ], SalesOrderSource::Pos);
                $active->pos_warehouse_id = $warehouse->getKey();
                $active->pos_terminal_id = $terminal;
                $active->pos_global_discount_type = SalesOrderDiscountType::None->value;
                $active->pos_global_discount_value = '0.0000';
                $active->pos_fulfillment_mode = 'pickup';
                $active->pos_shipping_fee = '0.0000';
                $active->pos_last_activity_at = now();
                $active->save();
                $active->load($this->draftRelations());
            } elseif (! $active->lines()->exists()) {
                $this->syncDraftHeader($request, $active, $data);
            }

            return $active;
        });

        return $this->draftStateResponse($organization, $store, $active, $posSummary);
    }

    public function updateDraft(Request $request, ActiveTenantContext $context, SalesOrder $order, UpdateSalesOrderAction $updateOrder, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('update', $order);
        $this->ensurePosDraft($order);
        $data = $request->validate([
            'warehouse_id' => ['nullable', 'integer'],
            'customer_id' => ['nullable', 'integer'],
            'global_discount_type' => ['nullable', 'in:none,fixed,percentage'],
            'global_discount_value' => ['nullable', 'decimal:0,4', 'gte:0'],
            'fulfillment_mode' => ['nullable', 'in:pickup,delivery'],
            'fulfillment_origin' => ['nullable', Rule::enum(PosFulfillmentOrigin::class)],
            'shipping_fee' => ['nullable', 'decimal:0,4', 'gte:0'],
            'delivery_address' => ['nullable', 'string', 'max:5000'],
            'delivery_phone' => ['nullable', 'string', 'max:64'],
            'delivery_notes' => ['nullable', 'string', 'max:5000'],
        ]);

        if (array_key_exists('customer_id', $data)) {
            $updateOrder->execute($request->user(), $order, [
                'customer_id' => $data['customer_id'],
                'sale_date' => $order->sale_date->toDateString(),
                'currency_code' => $order->currency_code,
                'notes' => $order->notes,
            ]);
        }

        if (array_key_exists('warehouse_id', $data) && $data['warehouse_id'] !== null) {
            $warehouse = app(PosLocations::class)->assertEligible($organization, $store, (int) $data['warehouse_id']);
            $order = $order->fresh(['lines.allocations']);
            abort_if($order->lines->isNotEmpty(), 409, 'Changez l’entrepôt uniquement avant d’ajouter des articles.');
            $order->pos_warehouse_id = $warehouse->getKey();
        }

        if (array_key_exists('global_discount_type', $data)
            && ($data['global_discount_type'] ?? 'none') !== 'none' && Decimal::compare((string) ($data['global_discount_value'] ?? '0'), '0') > 0) {
            // A manual discount on the whole cart needs the discount permission (checked here, not only hidden in the UI) ...
            abort_unless($request->user()->hasPermission($organization, 'sales_orders.apply_discount'), 403);
            // ... and every campaign already earned by this cart must allow a discount on top.
            $ids = $order->lines()->whereNotNull('promotion_id')->pluck('promotion_id')
                ->merge(collect($order->cart_promotion_snapshot['campaigns'] ?? [])->pluck('promotion_id'))->unique()->values()->all();
            $blocking = $ids === [] ? collect() : Promotion::query()->withoutGlobalScopes()->where('organization_id', $order->organization_id)
                ->whereIn('id', $ids)->where('allows_manual_discount', false)->pluck('name');
            if ($blocking->isNotEmpty()) {
                throw ValidationException::withMessages(['global_discount_type' => 'La promotion « '.$blocking->implode(', ').' » n’autorise pas de remise supplémentaire sur le panier.']);
            }
        }

        if (array_key_exists('global_discount_type', $data)) {
            $order->pos_global_discount_type = $data['global_discount_type'] ?? SalesOrderDiscountType::None->value;
            $order->pos_global_discount_value = Decimal::normalize((string) ($data['global_discount_value'] ?? '0'));
        }

        if (array_key_exists('fulfillment_mode', $data)) {
            $order->pos_fulfillment_mode = $data['fulfillment_mode'] ?? 'pickup';
            // A new delivery method resets the origin to its default unless the
            // same request chooses one explicitly.
            if (! array_key_exists('fulfillment_origin', $data)) {
                $order->pos_fulfillment_origin = PosFulfillmentOrigin::defaultFor($order->pos_fulfillment_mode);
            }
        }

        if (array_key_exists('fulfillment_origin', $data)) {
            $order->pos_fulfillment_origin = $data['fulfillment_origin'] !== null
                ? PosFulfillmentOrigin::from($data['fulfillment_origin'])
                : PosFulfillmentOrigin::defaultFor($order->pos_fulfillment_mode);
        }

        if (array_key_exists('fulfillment_mode', $data) || array_key_exists('fulfillment_origin', $data)) {
            // Unsupported combination: refused, never silently switched.
            PosFulfillmentOrigin::assertSupported($order->pos_fulfillment_mode, $order->pos_fulfillment_origin);
        }

        if (array_key_exists('shipping_fee', $data)) {
            $order->pos_shipping_fee = Decimal::normalize((string) ($data['shipping_fee'] ?? '0'));
        }

        if (array_key_exists('delivery_address', $data)) {
            $order->pos_delivery_address = filled($data['delivery_address'] ?? null) ? trim((string) $data['delivery_address']) : null;
        }

        if (array_key_exists('delivery_phone', $data)) {
            $order->pos_delivery_phone = filled($data['delivery_phone'] ?? null) ? trim((string) $data['delivery_phone']) : null;
        }

        if (array_key_exists('delivery_notes', $data)) {
            $order->pos_delivery_notes = filled($data['delivery_notes'] ?? null) ? trim((string) $data['delivery_notes']) : null;
        }

        if (($order->pos_fulfillment_mode ?? 'pickup') !== 'delivery') {
            $order->pos_shipping_fee = '0.0000';
            $order->pos_delivery_address = null;
            $order->pos_delivery_phone = null;
            $order->pos_delivery_notes = null;
        }

        $order->pos_last_activity_at = now();
        $order->save();

        return $this->draftStateResponse($organization, $store, $order->fresh($this->draftRelations()), $posSummary);
    }

    public function storeDraftLine(Request $request, ActiveTenantContext $context, SalesOrder $order, SaveSalesOrderLineAction $saveLine, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('update', $order);
        $this->ensurePosDraft($order);
        $data = $this->validateDraftLine($request);

        if ($data['line_type'] === 'catalog') {
            $variant = $this->catalogVariantForPos($organization, (int) $data['product_variant_id']);
            // Find-or-increment under the cart row lock: two sessions adding the
            // same article at the same time serialize here and end up as ONE
            // line with the summed quantity, never two lines.
            DB::transaction(function () use ($request, $organization, $order, $variant, $data, $saveLine) {
                $cart = SalesOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
                $this->ensurePosDraft($cart);
                $warehouse = $this->draftWarehouseOrFail($organization, $cart, $this->lineWarehouseId($cart, $data));
                $this->assertCatalogAvailability($organization, $warehouse, $variant);
                $line = $this->findIncrementableCatalogLine($cart, $variant, $data);
                $quantity = $line ? Decimal::add($line->quantity, $data['quantity']) : $data['quantity'];
                $payload = array_replace($data, ['warehouse_id' => $warehouse->getKey(), 'quantity' => $quantity]);
                $saveLine->execute($request->user(), $cart, $payload, $line);
            });
        } else {
            $saveLine->execute($request->user(), $order, $data);
        }
        $this->lifecycle()->touch($order);

        return $this->draftStateResponse($organization, $store, $order->fresh($this->draftRelations()), $posSummary);
    }

    public function updateDraftLine(Request $request, ActiveTenantContext $context, SalesOrder $order, SalesOrderLine $line, SaveSalesOrderLineAction $saveLine, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('update', $order);
        $this->ensurePosDraft($order);
        abort_unless($line->sales_order_id === $order->getKey(), 404);
        $data = $this->validateDraftLine($request);

        if ($data['line_type'] === 'catalog') {
            $warehouse = $this->draftWarehouseOrFail($organization, $order, $this->lineWarehouseId($order, $data));
            $variant = $this->catalogVariantForPos($organization, (int) $data['product_variant_id']);
            $this->assertCatalogAvailability($organization, $warehouse, $variant);
            $data['warehouse_id'] = $warehouse->getKey();
        }

        $saveLine->execute($request->user(), $order, $data, $line);
        $this->lifecycle()->touch($order);

        return $this->draftStateResponse($organization, $store, $order->fresh($this->draftRelations()), $posSummary);
    }

    public function destroyDraftLine(Request $request, ActiveTenantContext $context, SalesOrder $order, SalesOrderLine $line, RemoveSalesOrderLineAction $removeLine, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('update', $order);
        $this->ensurePosDraft($order);
        abort_unless($line->sales_order_id === $order->getKey(), 404);
        $removeLine->execute($request->user(), $order, $line);
        // The (now possibly empty) cart is KEPT and reused by the next add: no new draft
        // number is burned per add/remove cycle. Empty carts are hidden from Sales Order
        // lists and swept by pos:cleanup-drafts after the empty-cart grace period.
        $this->lifecycle()->touch($order);

        return $this->draftStateResponse($organization, $store, $order->fresh($this->draftRelations()), $posSummary);
    }

    /** The seller confirms a Buy X get Y bonus that its campaign asks to be confirmed. */
    public function acceptBonusOffer(Request $request, ActiveTenantContext $context, SalesOrder $order, PromotionBonusService $bonus, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('update', $order);
        $this->ensurePosDraft($order);
        $data = $request->validate([
            'promotion_id' => ['required', 'integer'],
            'source_line_id' => ['required', 'integer'],
        ]);
        // Only a line of THIS draft can earn a bonus; the campaign must be one of this organisation's.
        abort_unless($order->lines()->whereKey($data['source_line_id'])->where('is_bonus', false)->exists(), 404);
        abort_unless(Promotion::query()->where('organization_id', $organization->getKey())->whereKey($data['promotion_id'])->exists(), 404);
        $bonus->sync($request->user(), $order, [['promotion_id' => (int) $data['promotion_id'], 'source_line_id' => (int) $data['source_line_id']]]);
        $this->lifecycle()->touch($order);

        return $this->draftStateResponse($organization, $store, $order->fresh($this->draftRelations()), $posSummary);
    }

    public function holdDraft(Request $request, ActiveTenantContext $context, SalesOrder $order, CreateSalesOrderAction $createOrder, AuditLogger $audit, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('update', $order);
        $this->ensurePosDraft($order);
        $data = $request->validate([
            'start_new_sale' => ['nullable', 'boolean'],
            'warehouse_id' => ['nullable', 'integer'],
        ]);

        if ($order->lines()->doesntExist()) {
            // Nothing to hold: an empty cart is transient working state, never parked as a held sale.
            $this->lifecycle()->discard($request->user(), $order, PosDraftLifecycle::REASON_ABANDONED);
        } else {
            $order->pos_held_at = now();
            $order->save();
            $audit->record('sales_order.pos_held', $request->user(), $organization, $store, $order, newValues: [
                'order_number' => $order->order_number,
                'pos_warehouse_id' => $order->pos_warehouse_id,
            ]);
        }

        $active = null;
        if (($data['start_new_sale'] ?? false) === true) {
            $locations = app(PosLocations::class);
            $warehouse = $locations->assertEligible($organization, $store, (int) ($data['warehouse_id'] ?? $locations->defaultId($organization, $store, $request->user())));
            $active = $createOrder->execute($request->user(), $organization, $store, [
                'customer_id' => null,
                'sale_date' => BusinessTime::today($organization),
                'currency_code' => config('platform.currency_code', 'MAD'),
                'notes' => null,
            ], SalesOrderSource::Pos);
            $active->pos_warehouse_id = $warehouse->getKey();
            $active->pos_terminal_id = $this->terminalId($request);
            $active->pos_global_discount_type = SalesOrderDiscountType::None->value;
            $active->pos_global_discount_value = '0.0000';
            $active->pos_fulfillment_mode = 'pickup';
            $active->pos_shipping_fee = '0.0000';
            $active->pos_last_activity_at = now();
            $active->save();
            $active->load($this->draftRelations());
        }

        return $this->draftStateResponse($organization, $store, $active, $posSummary);
    }

    public function resumeDraft(Request $request, ActiveTenantContext $context, SalesOrder $order, AuditLogger $audit, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('update', $order);
        $this->ensurePosDraft($order);

        $terminal = $this->terminalId($request);
        $current = $this->activeDraftQuery($organization, $store, $terminal)->where('id', '!=', $order->getKey())->first();
        if ($current && $current->lines()->doesntExist()) {
            // Switching away from an EMPTY cart removes it (revalidated under lock); a cart with
            // products is parked as a held sale exactly as before.
            $this->lifecycle()->discard($request->user(), $current, PosDraftLifecycle::REASON_ABANDONED);
        } elseif ($current) {
            $current->pos_held_at = now();
            $current->save();
            $audit->record('sales_order.pos_held', $request->user(), $organization, $store, $current, newValues: [
                'order_number' => $current->order_number,
                'pos_warehouse_id' => $current->pos_warehouse_id,
            ]);
        }

        $order->pos_held_at = null;
        // Resuming makes it THIS terminal's active cart.
        $order->pos_terminal_id = $terminal;
        $order->pos_last_activity_at = now();
        $order->touch();
        $order->save();
        $audit->record('sales_order.pos_resumed', $request->user(), $organization, $store, $order, newValues: [
            'order_number' => $order->order_number,
            'pos_warehouse_id' => $order->pos_warehouse_id,
        ]);

        return $this->draftStateResponse($organization, $store, $order->fresh($this->draftRelations()), $posSummary);
    }

    public function destroyDraft(Request $request, ActiveTenantContext $context, SalesOrder $order, CancelSalesOrderAction $cancelOrder, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('cancel', $order);
        $this->ensurePosDraft($order);
        $confirmed = $request->boolean('confirm');

        // Eligible POS drafts are removed outright (audited, reservations released
        // through the reservation service). A draft that already carries commercial
        // history (supplier procurement, ...) keeps the previous behaviour: the
        // existing cancellation workflow, which has its own safeguards.
        $result = $this->lifecycle()->discard($request->user(), $order, PosDraftLifecycle::REASON_MANUAL, $confirmed);
        match ($result['outcome']) {
            PosDraftLifecycle::OUTCOME_CONFIRMATION_REQUIRED => throw ValidationException::withMessages([
                'confirm' => 'Ce panier contient des articles : confirmez la suppression.',
            ]),
            PosDraftLifecycle::OUTCOME_BLOCKED => $cancelOrder->execute($request->user(), $order, 'POS hold discarded'),
            default => null,
        };

        return $this->draftStateResponse($organization, $store, $this->activeDraft($organization, $store, $this->terminalId($request)), $posSummary);
    }

    /**
     * The cashier left an empty cart (navigation, tab close, switch). Idempotent and race-safe:
     * the draft is removed only if it is STILL an empty, history-free POS draft under its row lock;
     * otherwise nothing happens. Best-effort for the browser, with the index sweep and the scheduled
     * command as fallbacks.
     */
    public function abandonDraft(Request $request, ActiveTenantContext $context, SalesOrder $order): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        abort_unless((int) $order->organization_id === (int) $organization->getKey() && (int) $order->store_id === (int) $store->getKey(), 404);
        $this->authorize('update', $order);

        $result = $this->lifecycle()->discard($request->user(), $order, PosDraftLifecycle::REASON_ABANDONED);

        return response()->json(['outcome' => $result['outcome']]);
    }

    private function lifecycle(): PosDraftLifecycle
    {
        return app(PosDraftLifecycle::class);
    }

    public function complete(CompletePosSaleRequest $request, ActiveTenantContext $context, CreatePosSaleAction $action, PosDraftPriceRevalidator $revalidator): RedirectResponse|JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $data = $request->validated();

        foreach (['sales_orders.create', 'sales_orders.update', 'sales_orders.confirm', 'payments.create'] as $permission) {
            abort_unless($request->user()->hasPermission($organization, $permission), 403);
        }

        // Promotions may have started or ended since the lines were added: re-price the draft now and
        // refuse to charge an amount the seller has not seen (the draft itself is already updated).
        if (isset($data['order_id'])) {
            $check = $revalidator->revalidate($request->user(), $organization, $store, (int) $data['order_id']);
            $seenDifferent = isset($data['expected_total']) && Decimal::compare(Decimal::normalize($data['expected_total']), $check['new_total']) !== 0;
            if ($check['changed'] || $seenDifferent) {
                $payload = [
                    'previous_total' => isset($data['expected_total']) ? Decimal::normalize($data['expected_total']) : $check['previous_total'],
                    'new_total' => $check['new_total'],
                    'changes' => $check['changes'],
                ];
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'Le prix du panier a changé.', 'price_change' => $payload], 409);
                }

                return redirect()->route('pos.index')->with('pos.price_change', $payload);
            }
        }

        try {
            $order = $action->execute($request->user(), $organization, $store, $data);
        } catch (PosStockConflictException $conflict) {
            // Nothing was written: the cart is intact and reopened as it was.
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => PosStockConflictException::MESSAGE,
                    'errors' => $conflict->errors(),
                    'stock_conflict' => $conflict->payload(),
                ], 422);
            }

            return redirect()->route('pos.index')
                ->withErrors($conflict->errors())
                ->with('pos.stock_conflict', $conflict->payload());
        }

        return redirect()->route('pos.index')->with([
            'pos.completed_order_id' => $order->getKey(),
            'pos.completed_tenders' => $this->tenderSummary($data['payments']),
        ]);
    }

    /** Supplier picker of "Demander au fournisseur" for one cart line (same query as the Devis). */
    public function supplierOptions(Request $request, ActiveTenantContext $context, SalesOrder $order, SalesOrderLine $line, SupplierOptionsQuery $options): JsonResponse
    {
        [$organization] = $this->operationalContext($request, $context);
        $this->authorize('update', $order);
        $this->ensurePosDraft($order);
        abort_unless($line->sales_order_id === $order->getKey(), 404);
        abort_unless($request->user()->hasPermission($organization, 'suppliers.view'), 403);
        $search = trim((string) ($request->validate(['search' => ['nullable', 'string', 'max:255']])['search'] ?? ''));

        return response()->json(['data' => $options->forVariant((int) $organization->getKey(), $line->product_variant_id, $search)]);
    }

    /** Advisory ranked suppliers for one cart shortage (read-only; nothing is created by viewing it). */
    public function supplierRecommendations(Request $request, ActiveTenantContext $context, SalesOrder $order, SalesOrderLine $line, PosCartSourcing $sourcing, SupplierRecommendationService $recommendations): JsonResponse
    {
        [$organization] = $this->operationalContext($request, $context);
        $this->authorize('view', $order);
        $this->ensurePosDraft($order);
        abort_unless($line->sales_order_id === $order->getKey(), 404);
        $user = $request->user();
        abort_unless($user->hasPermission($organization, 'suppliers.view') && $user->hasPermission($organization, 'products.view'), 403);

        $evaluation = $sourcing->evaluate($order)['lines'][$line->getKey()] ?? null;
        $items = $evaluation && $evaluation['requires_sourcing'] ? [$line->getKey() => [
            'product_variant_id' => (int) $line->product_variant_id,
            'requested_quantity' => app(SupplierAvailabilityRequestRules::class)->defaultQuantity($evaluation['shortage'], $evaluation['covered_quantity']),
            'pending_supplier_ids' => collect($evaluation['requests'])->where('status', 'pending')->pluck('supplier_id')->filter()->map(fn ($id) => (int) $id)->values()->all(),
        ]] : [];
        $result = $recommendations->recommendForVariants((int) $organization->getKey(), $items, SupplierCatalogQuery::canViewPrices($user, (int) $organization->getKey()));

        return response()->json(['data' => [
            'sales_order_line_id' => (int) $line->getKey(),
            'recommendation_needed' => $items !== [],
            ...($result[$line->getKey()] ?? ['requested_quantity' => $evaluation['shortage'] ?? '0.0000', 'recommendations' => []]),
        ]]);
    }

    public function storeSupplierRequest(Request $request, ActiveTenantContext $context, SalesOrder $order, SalesOrderLine $line, CreateCartSupplierRequestAction $action, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('update', $order);
        $this->ensurePosDraft($order);
        abort_unless($line->sales_order_id === $order->getKey(), 404);
        $data = $request->validate([
            'supplier_id' => ['required', 'integer'],
            'requested_quantity' => ['nullable', 'numeric', 'gt:0'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $action->execute($request->user(), $order, $line, $data);

        return $this->draftStateResponse($organization, $store, $order->fresh($this->draftRelations()), $posSummary);
    }

    public function recordSupplierRequest(Request $request, ActiveTenantContext $context, SalesOrder $order, QuotationSupplierAvailabilityRequest $supplierRequest, RecordCartSupplierAvailabilityAction $action, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('view', $order);
        $this->ensurePosDraft($order);
        abort_unless((int) $supplierRequest->sales_order_id === (int) $order->getKey(), 404);
        $data = $request->validate([
            'outcome' => ['required', 'in:available,unavailable'],
            'confirmed_quantity' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $action->execute($request->user(), $order, $supplierRequest, $data);

        return $this->draftStateResponse($organization, $store, $order->fresh($this->draftRelations()), $posSummary);
    }

    public function cancelSupplierRequest(Request $request, ActiveTenantContext $context, SalesOrder $order, QuotationSupplierAvailabilityRequest $supplierRequest, CancelCartSupplierRequestAction $action, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('view', $order);
        $this->ensurePosDraft($order);
        abort_unless((int) $supplierRequest->sales_order_id === (int) $order->getKey(), 404);

        $action->execute($request->user(), $order, $supplierRequest);

        return $this->draftStateResponse($organization, $store, $order->fresh($this->draftRelations()), $posSummary);
    }

    /** "Créer la commande": the fully sourced cart becomes a Sales Order Draft. */
    public function convertDraft(Request $request, ActiveTenantContext $context, SalesOrder $order, ConvertPosCartToSalesOrderDraftAction $action, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        [$organization, $store] = $this->operationalContext($request, $context);
        $this->authorize('update', $order);
        $this->ensurePosDraft($order);

        $converted = $action->execute($request->user(), $order);
        $state = $this->draftStateResponse($organization, $store, null, $posSummary)->getData(true);

        return response()->json([
            ...$state,
            'sales_order' => [
                'id' => $converted->getKey(),
                'order_number' => $converted->order_number,
                'url' => route('sales.orders.show', $converted),
            ],
        ]);
    }

    /** @return array{Organization, Store} */
    private function operationalContext(Request $request, ActiveTenantContext $context): array
    {
        $organization = $context->organizationOrFail();
        $this->authorizePosAccess($request, $organization);

        return [$organization, $context->storeOrFail()];
    }

    private function authorizePosAccess(Request $request, Organization $organization): void
    {
        abort_unless($request->user()->hasPermission($organization, 'pos.access'), 403);
    }

    private function warehouse(Organization $organization, int $warehouseId): Warehouse
    {
        return Warehouse::query()
            ->where('organization_id', $organization->getKey())
            ->where('status', WarehouseStatus::Active->value)
            ->whereKey($warehouseId)
            ->firstOrFail();
    }

    private function draftWarehouseOrFail(Organization $organization, SalesOrder $order, mixed $warehouseId): Warehouse
    {
        $warehouseId = $warehouseId ? (int) $warehouseId : (int) $order->pos_warehouse_id;
        if ($warehouseId <= 0) {
            throw ValidationException::withMessages([
                'warehouse_id' => 'Sélectionnez un entrepôt opérationnel avant d’ajouter des produits.',
            ]);
        }

        return $this->warehouse($organization, $warehouseId);
    }

    private function catalogVariantForPos(Organization $organization, int $variantId): ProductVariant
    {
        $variant = ProductVariant::query()
            ->where('organization_id', $organization->getKey())
            ->where('status', CatalogStatus::Active->value)
            ->whereKey($variantId)
            ->with('product')
            ->firstOrFail();

        abort_unless($variant->product->status === CatalogStatus::Active, 404);

        return $variant;
    }

    /**
     * UAT-FIX-03 — the credit decision the checkout WILL take for these tenders (CustomerCreditGuard::preview()), shown in the
     * review step before the irreversible confirmation. Read-only: nothing is locked, consumed, audited or flashed; the
     * checkout re-evaluates under the customer lock and stays the authority.
     */
    public function creditPreview(Request $request, ActiveTenantContext $context, SalesOrder $order, CustomerCreditGuard $credit): JsonResponse
    {
        [$organization] = $this->operationalContext($request, $context);
        abort_unless((int) $order->organization_id === (int) $organization->getKey(), 404);
        $this->authorize('update', $order);
        $this->ensurePosDraft($order);
        $data = $request->validate([
            'payments' => ['present', 'array', 'max:20'],
            'payments.*.method' => ['required', Rule::enum(PaymentMethod::class)],
            'payments.*.amount' => ['required', 'decimal:0,4', 'gte:0'],
        ]);

        return response()->json($credit->preview($order, CustomerCreditGuard::checkoutSettlement($data['payments'])));
    }

    private function ensurePosDraft(SalesOrder $order): void
    {
        abort_unless(
            $order->source === SalesOrderSource::Pos
            && $order->status === SalesOrderStatus::Draft
            && $order->pos_converted_at === null,
            404,
        );
    }

    /** @return array<string, mixed> */
    private function validateDraftLine(Request $request): array
    {
        $data = $request->validate([
            'line_type' => ['required', 'in:catalog,custom'],
            'product_variant_id' => ['nullable', 'required_if:line_type,catalog', 'integer'],
            'warehouse_id' => ['nullable', 'integer'],
            'description' => ['nullable', 'required_if:line_type,custom', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
            'unit_label' => ['nullable', 'string', 'max:255'],
            'quantity' => ['required', 'regex:/^[1-9]\d*$/'],
            'unit_price_excl_tax' => ['nullable', 'required_if:line_type,custom', 'decimal:0,4', 'gte:0'],
            'tax_rate_id' => ['nullable', 'integer'],
            'discount_type' => ['required', 'in:none,fixed,percentage'],
            'discount_value' => ['nullable', 'decimal:0,4', 'gte:0'],
            'confirm_additional_discount' => ['nullable', 'boolean'],
        ]);

        $data['quantity'] = Decimal::normalize($data['quantity']);
        $data['reference'] = filled($data['reference'] ?? null) ? trim((string) $data['reference']) : null;
        $data['unit_label'] = filled($data['unit_label'] ?? null) ? trim((string) $data['unit_label']) : null;
        $data['description'] = filled($data['description'] ?? null) ? trim((string) $data['description']) : null;
        $data['discount_value'] = Decimal::normalize($data['discount_value'] ?? '0');

        return $data;
    }

    /**
     * The cart's own inventory anchor wins over the requesting session's
     * selector: a cart has ONE operational location, whatever terminal adds the
     * article. The request's warehouse only seeds a cart that has none yet.
     *
     * @param  array<string, mixed>  $data
     */
    private function lineWarehouseId(SalesOrder $cart, array $data): mixed
    {
        return $cart->pos_warehouse_id ?: ($data['warehouse_id'] ?? null);
    }

    /**
     * The existing line an added article joins: same catalogue variant and the
     * same commercial conditions — the unit price and tax that this add would
     * get, no line discount. The supplying warehouse is NOT part of a line's
     * identity: where the units come from is the line's inventory allocation,
     * never a reason for a second customer-facing line.
     *
     * @param  array<string, mixed>  $data
     */
    private function findIncrementableCatalogLine(SalesOrder $cart, ProductVariant $variant, array $data): ?SalesOrderLine
    {
        if (($data['discount_type'] ?? 'none') !== 'none' || Decimal::compare((string) ($data['discount_value'] ?? '0'), '0') !== 0) {
            return null;
        }
        $price = app(ProductPriceResolver::class)->resolve($variant, $cart->store);
        $unitPrice = Decimal::normalize((string) ($data['unit_price_excl_tax'] ?? $price['unit_price_ht'] ?? '0'));

        return $cart->lines()
            ->where('line_type', 'catalog')
            ->where('product_variant_id', $variant->getKey())
            ->where('discount_type', 'none')
            ->where('discount_value', '0.0000')
            ->orderBy('position')->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->first(fn (SalesOrderLine $line) => Decimal::compare((string) $line->unit_price_excl_tax, $unitPrice) === 0
                && (bool) $line->tax_unresolved === (bool) $price['config_missing']
                && ($price['config_missing'] || Decimal::compare((string) $line->tax_rate, (string) ($price['tax_rate_value'] ?? '0')) === 0));
    }

    /**
     * Tenant-identity guard for a catalogue line. A company-stock shortfall is
     * NO LONGER a reason to reject the line: the missing quantity becomes a
     * supplier special-order requirement, surfaced in the cart as "À
     * approvisionner". The authoritative company-stock check happens at
     * confirmation (ConfirmSalesOrderAction) / POS checkout.
     */
    private function assertCatalogAvailability(Organization $organization, Warehouse $warehouse, ProductVariant $variant): void
    {
        abort_unless(
            $warehouse->organization_id === $organization->getKey()
            && $variant->organization_id === $organization->getKey(),
            404,
        );
    }

    private function syncDraftHeader(Request $request, SalesOrder $order, array $data): void
    {
        $order->pos_warehouse_id = (int) $data['warehouse_id'];
        if (array_key_exists('customer_id', $data)) {
            app(UpdateSalesOrderAction::class)->execute($request->user(), $order, [
                'customer_id' => $data['customer_id'],
                'sale_date' => $order->sale_date->toDateString(),
                'currency_code' => $order->currency_code,
                'notes' => $order->notes,
            ]);
        } else {
            $order->save();
        }
    }

    private function initializeEmptyDraftWarehouse(SalesOrder $draft, int $warehouseId): SalesOrder
    {
        if ((int) $draft->pos_warehouse_id === $warehouseId || $draft->lines->isNotEmpty()) {
            return $draft;
        }

        return DB::transaction(function () use ($draft, $warehouseId) {
            $locked = SalesOrder::query()
                ->where('organization_id', $draft->organization_id)
                ->where('store_id', $draft->store_id)
                ->where('source', SalesOrderSource::Pos->value)
                ->where('status', SalesOrderStatus::Draft->value)
                ->whereNull('pos_held_at')
                ->whereKey($draft->getKey())
                ->lockForUpdate()
                ->first();

            if (! $locked || $locked->lines()->exists()) {
                return $draft->fresh($this->draftRelations()) ?? $draft;
            }

            $locked->pos_warehouse_id = $warehouseId;
            $locked->save();

            return $locked->load($this->draftRelations());
        });
    }

    /**
     * The active (not held) carts of ONE terminal of this Store. A request
     * without a terminal cookie (first page load, API clients) sees the legacy
     * carts that belong to no terminal.
     */
    private function activeDraftQuery(Organization $organization, Store $store, ?string $terminal)
    {
        return SalesOrder::query()
            ->where('organization_id', $organization->getKey())
            ->where('store_id', $store->getKey())
            ->where('source', SalesOrderSource::Pos->value)
            ->where('status', SalesOrderStatus::Draft->value)
            ->whereNull('pos_converted_at')
            ->whereNull('pos_held_at')
            ->when($terminal, fn ($q, string $id) => $q->where('pos_terminal_id', $id), fn ($q) => $q->whereNull('pos_terminal_id'));
    }

    /**
     * This terminal's active cart. A terminal without one adopts — once, under
     * a row lock — the most recent active cart left over from before terminals
     * existed, so no existing cart is lost; it never takes another terminal's.
     */
    private function activeDraft(Organization $organization, Store $store, ?string $terminal): ?SalesOrder
    {
        $own = $this->activeDraftQuery($organization, $store, $terminal)->with($this->draftRelations())->latest('updated_at')->first();
        if ($own || $terminal === null) {
            return $own;
        }

        return DB::transaction(function () use ($organization, $store, $terminal) {
            $legacy = $this->activeDraftQuery($organization, $store, null)->latest('updated_at')->lockForUpdate()->first();
            if (! $legacy) {
                return null;
            }
            $legacy->pos_terminal_id = $terminal;
            $legacy->save();

            return $legacy->load($this->draftRelations());
        });
    }

    /** The terminal UUID from the encrypted cookie, or null when absent / malformed. */
    private function terminalId(Request $request): ?string
    {
        $value = $request->cookie(self::TERMINAL_COOKIE);

        return is_string($value) && Str::isUuid($value) ? strtolower($value) : null;
    }

    private function heldDraftQuery(Organization $organization, Store $store)
    {
        return SalesOrder::query()
            ->where('organization_id', $organization->getKey())
            ->where('store_id', $store->getKey())
            ->where('source', SalesOrderSource::Pos->value)
            ->where('status', SalesOrderStatus::Draft->value)
            ->whereNull('pos_converted_at')
            ->whereNotNull('pos_held_at');
    }

    /** @return list<string> */
    private function draftRelations(): array
    {
        return [
            'customer:id,type,display_name,company_name,phone,email,tax_identifier,billing_address',
            'posWarehouse:id,name,code',
            'lines.allocations.warehouse:id,name,code',
            'lines.productVariant.product.brand:id,name',
            'lines.productVariant.product:id,name,image_url,brand_id',
            'lines.procurements.supplier:id,name',
        ];
    }

    private function draftStateResponse(Organization $organization, Store $store, ?SalesOrder $active, PosDraftCheckoutCalculator $posSummary): JsonResponse
    {
        $heldSales = $this->heldDraftQuery($organization, $store)
            ->with(['customer:id,display_name', 'posWarehouse:id,name,code', 'lines'])
            ->latest('pos_held_at')
            ->limit(20)
            ->get()
            ->map(fn (SalesOrder $order) => $this->heldSalePayload($order))
            ->values();

        return response()->json([
            'active_sale' => $active ? $this->draftPayload($active, $posSummary) : null,
            'held_sales' => $heldSales,
        ]);
    }

    /** @return array<string, mixed> */
    private function draftPayload(SalesOrder $order, PosDraftCheckoutCalculator $posSummary): array
    {
        $order->loadMissing($this->draftRelations());
        $summary = $posSummary->summary($order);
        // "Articles à sourcer": current-stock shortage and supplier evidence per line.
        $sourcing = app(PosCartSourcing::class)->evaluate($order);
        $warnings = [];
        $variantIds = $order->lines->pluck('product_variant_id')->filter()->unique()->values();
        $balances = InventoryBalance::query()
            ->where('organization_id', $order->organization_id)
            ->when($variantIds->isNotEmpty(), fn ($query) => $query->whereIn('product_variant_id', $variantIds))
            ->whereHas('warehouse', fn ($query) => $query->where('status', WarehouseStatus::Active->value))
            ->get()
            ->keyBy(fn (InventoryBalance $balance) => $balance->product_variant_id.':'.$balance->warehouse_id);
        $organizationAvailability = $balances->groupBy('product_variant_id')->map(
            fn ($rows) => $rows->reduce(fn (string $total, InventoryBalance $balance) => Decimal::add($total, $balance->available), '0.0000'),
        );
        $orderDemand = $order->lines->whereNotNull('product_variant_id')->groupBy('product_variant_id')->map(
            fn ($lines) => $lines->reduce(fn (string $total, SalesOrderLine $line) => Decimal::add($total, $line->quantity), '0.0000'),
        );
        $stockSources = $this->stockSources($order, $balances);

        $lines = $order->lines->map(function (SalesOrderLine $line) use (&$warnings, $balances, $organizationAvailability, $orderDemand, $order, $sourcing, $stockSources) {
            $isCatalog = $line->line_type->value === 'catalog';
            $localBalance = $line->product_variant_id && $order->pos_warehouse_id
                ? $balances->get($line->product_variant_id.':'.$order->pos_warehouse_id)
                : null;
            $localAvailable = $localBalance?->available ?? '0.0000';
            $totalAvailable = $line->product_variant_id
                ? $organizationAvailability->get($line->product_variant_id, '0.0000')
                : '0.0000';
            $remoteRequired = $line->allocations
                ->where('warehouse_id', '!=', $order->pos_warehouse_id)
                ->reduce(fn (string $total, $allocation) => Decimal::add($total, $allocation->quantity), '0.0000');
            $insufficient = $isCatalog
                && Decimal::compare($orderDemand->get($line->product_variant_id, $line->quantity), $totalAvailable) > 0;

            // Supplier special-order sourcing for this line. A ProductVariant is
            // never duplicated — the procured quantity is the SUPPLIER_ORDER
            // portion of THIS line.
            $activeProcs = $isCatalog
                ? $line->procurements->reject(fn ($p) => in_array($p->status->value, ['cancelled', 'unavailable'], true))
                : collect();
            $procConfirmed = $activeProcs
                ->filter(fn ($p) => in_array($p->status->value, ['supplier_confirmed', 'ordered', 'partially_received', 'received', 'completed'], true))
                ->reduce(fn (string $t, $p) => Decimal::add($t, $p->quantity), '0.0000');
            $companyCovered = Decimal::compare($totalAvailable, $line->quantity) >= 0 ? Decimal::normalize($line->quantity) : $totalAvailable;
            $toProcure = Decimal::compare($line->quantity, $totalAvailable) > 0
                ? Decimal::subtract($line->quantity, $totalAvailable)
                : '0.0000';
            $needsProcurement = $isCatalog && Decimal::compare($toProcure, $procConfirmed) > 0;
            $procRow = $activeProcs->sortByDesc('id')->first();

            if ($needsProcurement) {
                $warnings[] = [
                    'line_id' => $line->getKey(),
                    'product_name' => $line->product_name,
                    'requested' => $line->quantity,
                    'available' => $totalAvailable,
                ];
            }

            return [
                'id' => $line->getKey(),
                'line_type' => $line->line_type->value,
                'description' => $line->product_name,
                'variant_name' => $line->variant_name,
                'sku' => $line->sku,
                'reference' => $line->reference,
                'unit_label' => $line->unit_label,
                'quantity' => $line->quantity,
                'unit_price_excl_tax' => $line->unit_price_excl_tax,
                'unit_price_incl_tax' => $line->unit_price_incl_tax,
                'tax_rate' => $line->tax_rate,
                'tax_name' => $line->tax_name,
                'discount_type' => $line->discount_type->value,
                'discount_value' => $line->discount_value,
                'line_subtotal' => $line->subtotal_excl_tax,
                'line_discount' => $line->discount_amount,
                'promotion' => app(PosPromotionPresenter::class)->cartLinePromotion($line),
                // "Offert" line: derived from a paid line, read-only for the seller.
                'is_bonus' => (bool) $line->is_bonus,
                'bonus_source_line_id' => $line->bonus_source_line_id ? (int) $line->bonus_source_line_id : null,
                'line_taxable' => $line->taxable_amount,
                'line_tax_amount' => $line->tax_amount,
                'line_total' => $line->total_incl_tax,
                'product_variant_id' => $line->product_variant_id,
                'image_url' => $line->productVariant?->image_url ?? $line->productVariant?->product?->image_url,
                'brand' => $line->productVariant?->product?->brand?->only(['id', 'name']),
                'warehouse' => $order->posWarehouse?->only(['id', 'name', 'code']),
                'remote_required' => $remoteRequired,
                ...($isCatalog ? [
                    'available' => $localAvailable,
                    'local_available' => $localAvailable,
                    'total_available' => $totalAvailable,
                    'requires_replenishment' => Decimal::compare($remoteRequired, '0.0000') > 0,
                    'insufficient' => $insufficient,
                    'company_covered' => $companyCovered,
                    'to_procure' => $toProcure,
                    'procurement_confirmed_qty' => $procConfirmed,
                    'needs_procurement' => $needsProcurement,
                    'sourcing' => $sourcing['lines'][$line->getKey()] ?? null,
                    // Where this line's units come from NOW: here (the cart's
                    // location), elsewhere in the organisation, or missing.
                    'stock_source' => $stockSources[$line->getKey()] ?? null,
                    'procurement' => $procRow ? [
                        'id' => $procRow->id,
                        'procurement_number' => $procRow->procurement_number,
                        'status' => $procRow->status->value,
                        'status_label' => $procRow->status->label(),
                        'supplier_availability_status' => $procRow->supplier_availability_status->value,
                        'supplier' => $procRow->supplier?->only(['id', 'name']),
                        'quantity' => $procRow->quantity,
                    ] : null,
                ] : []),
            ];
        })->values();
        $remoteRequired = $lines->reduce(fn (string $total, array $line) => Decimal::add($total, $line['remote_required']), '0.0000');

        return [
            'id' => $order->getKey(),
            'order_number' => $order->order_number,
            'customer' => $order->customer?->only(['id', 'type', 'display_name', 'company_name', 'phone', 'email', 'tax_identifier', 'billing_address']),
            'warehouse' => $order->posWarehouse?->only(['id', 'name', 'code']),
            'sale_date' => $order->sale_date->toDateString(),
            'currency_code' => $order->currency_code,
            'held_at' => $order->pos_held_at?->toIso8601String(),
            'lines' => $lines,
            'availability_warnings' => array_values($warnings),
            'requires_replenishment' => Decimal::compare($remoteRequired, '0.0000') > 0,
            'remote_required' => $remoteRequired,
            'procurement_deficit' => $warnings !== [],
            // Buy X get Y campaigns that ask the seller to confirm the bonus before it is added.
            'bonus_offers' => $order->status === SalesOrderStatus::Draft ? app(PromotionBonusService::class)->pendingOffers($order) : [],
            'sourcing_summary' => $sourcing['summary'],
            'awaiting_supplier_procurement' => $order->awaitingSupplierProcurement(),
            'procurements_count' => $order->lines->sum(fn (SalesOrderLine $line) => $line->procurements
                ->reject(fn ($p) => in_array($p->status->value, ['cancelled', 'unavailable'], true))->count()),
            'checkout' => [
                'global_discount_type' => $summary['global_discount_type'],
                'global_discount_value' => $summary['global_discount_value'],
                'global_discount_amount' => $summary['global_discount_amount'],
                'fulfillment_mode' => $order->pos_fulfillment_mode ?? 'pickup',
                'fulfillment_origin' => ($order->pos_fulfillment_origin ?? PosFulfillmentOrigin::defaultFor($order->pos_fulfillment_mode))->value,
                'shipping_fee' => $summary['shipping_fee'],
                'delivery_address' => $order->pos_delivery_address,
                'delivery_phone' => $order->pos_delivery_phone,
                'delivery_notes' => $order->pos_delivery_notes,
            ],
            'summary' => [
                'merchandise_total' => $summary['merchandise_total'],
                'subtotal_excl_tax' => $summary['subtotal_excl_tax'],
                'line_discount_total' => $summary['line_discount_total'],
                'promotion_discount_total' => $summary['promotion_discount_total'],
                'manual_line_discount_total' => $summary['manual_line_discount_total'],
                'total_savings' => $summary['total_savings'],
                'global_discount_amount' => $summary['global_discount_amount'],
                'cart_promotion_amount' => $summary['cart_promotion_amount'],
                'cart_promotion_name' => $summary['cart_promotion_name'],
                // Basket campaign not yet earned: what is still missing (shown as "add X to unlock").
                'cart_promotion_pending' => $order->status === SalesOrderStatus::Draft ? ($order->cart_promotion_snapshot['pending'] ?? null) : null,
                'net_excl_tax' => $summary['net_excl_tax'],
                'tax_total' => $summary['tax_total'],
                'shipping_fee' => $summary['shipping_fee'],
                'total' => $summary['total'],
            ],
        ];
    }

    /**
     * Per catalogue line, from the CURRENT free stock (on hand − reserved) and in
     * line order — so two lines of one article never both claim the same unit:
     * how much the cart's own location covers, how much another active location
     * of the organisation covers, and what is missing (→ À sourcer). A confirmed
     * legacy special-order quantity is neither stock nor missing.
     *
     * @param  Collection<string, InventoryBalance>  $balances  keyed "variant:warehouse"
     * @return array<int, array{location: ?array<string, mixed>, here: string, elsewhere: string, missing: string}>
     */
    private function stockSources(SalesOrder $order, Collection $balances): array
    {
        $here = [];
        $elsewhere = [];
        foreach ($balances as $balance) {
            $available = Decimal::compare($balance->available, '0') > 0 ? Decimal::normalize($balance->available) : '0.0000';
            $variantId = (int) $balance->product_variant_id;
            if ((int) $balance->warehouse_id === (int) $order->pos_warehouse_id) {
                $here[$variantId] = Decimal::add($here[$variantId] ?? '0.0000', $available);
            } else {
                $elsewhere[$variantId] = Decimal::add($elsewhere[$variantId] ?? '0.0000', $available);
            }
        }

        $take = function (array &$pool, int $variantId, string $need): string {
            $free = $pool[$variantId] ?? '0.0000';
            $taken = Decimal::compare($free, $need) >= 0 ? $need : $free;
            $pool[$variantId] = Decimal::subtract($free, $taken);

            return $taken;
        };

        $result = [];
        foreach ($order->lines->sortBy(fn (SalesOrderLine $line) => sprintf('%010d-%010d', $line->position, $line->id)) as $line) {
            if ($line->line_type->value !== 'catalog' || ! $line->product_variant_id) {
                continue;
            }
            $legacy = $line->procurements
                ->filter(fn ($p) => $p->status->coversSalesLine())
                ->reduce(fn (string $sum, $p) => Decimal::add($sum, (string) $p->quantity), '0.0000');
            $need = Decimal::subtract((string) $line->quantity, $legacy);
            $need = Decimal::compare($need, '0') > 0 ? $need : '0.0000';
            $variantId = (int) $line->product_variant_id;
            $fromHere = $take($here, $variantId, $need);
            $fromElsewhere = $take($elsewhere, $variantId, Decimal::subtract($need, $fromHere));

            $result[$line->getKey()] = [
                'location' => $order->posWarehouse?->only(['id', 'name', 'code']),
                'here' => $fromHere,
                'elsewhere' => $fromElsewhere,
                'missing' => Decimal::subtract(Decimal::subtract($need, $fromHere), $fromElsewhere),
            ];
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function heldSalePayload(SalesOrder $order): array
    {
        $productCount = $order->lines->reduce(fn (int $carry, SalesOrderLine $line) => $carry + (int) $line->quantity, 0);

        return [
            'id' => $order->getKey(),
            'order_number' => $order->order_number,
            'held_at' => $order->pos_held_at?->toIso8601String(),
            'customer_name' => $order->customer_name,
            'warehouse' => $order->posWarehouse?->only(['id', 'name', 'code']),
            'product_count' => $productCount,
            'line_count' => $order->lines->count(),
            'subtotal' => $order->total_incl_tax,
            'currency_code' => $order->currency_code,
        ];
    }

    /** @param list<array<string, mixed>> $tenders
     * @return array<string, mixed>
     */
    private function completedOrder(SalesOrder $order, SalesOrderPaymentCalculator $calculator, array $tenders): array
    {
        $summary = $calculator->summary($order);
        $payments = $order->paymentAllocations
            ->filter(fn ($allocation) => $allocation->payment->client_operation_id === $order->client_operation_id)
            ->sortBy(fn ($allocation) => $allocation->payment->operation_sequence)
            ->values()
            ->map(function ($allocation, int $index) use ($tenders) {
                $payment = $allocation->payment;

                return [
                    'id' => $payment->getKey(),
                    'payment_number' => $payment->payment_number,
                    'method' => $payment->method->value,
                    'amount' => $allocation->amount,
                    'reference' => $payment->reference,
                    'account' => $payment->financialAccount->only(['id', 'name', 'code', 'type']),
                    'cash_received' => $tenders[$index]['cash_received'] ?? null,
                    'change' => $tenders[$index]['change'] ?? null,
                ];
            });

        $remoteRequired = $order->lines->flatMap->allocations
            ->where('warehouse_id', '!=', $order->pos_warehouse_id)
            ->reduce(fn (string $total, $allocation) => Decimal::add($total, $allocation->quantity), '0.0000');

        return [
            ...$order->only(['id', 'order_number', 'customer_name', 'ordered_at', 'subtotal_excl_tax', 'discount_total', 'tax_total', 'total_incl_tax', 'currency_code', 'status', 'fulfillment_status', 'payment_status']),
            'paid' => $summary['paid'],
            'remaining' => $summary['remaining'],
            'requires_replenishment' => Decimal::compare($remoteRequired, '0.0000') > 0,
            'remote_required' => $remoteRequired,
            'payments' => $payments,
            'lines' => $order->lines->map(fn (SalesOrderLine $line) => [
                'id' => $line->getKey(),
                'description' => $line->product_name,
                'quantity' => $line->quantity,
                'unit_price_incl_tax' => $line->unit_price_incl_tax,
                'line_total' => $line->total_incl_tax,
            ])->values(),
        ];
    }

    /** @param list<array<string, mixed>> $payments
     * @return list<array{cash_received: ?string, change: ?string}>
     */
    private function tenderSummary(array $payments): array
    {
        return array_map(function (array $payment) {
            if ($payment['method'] !== 'cash') {
                return ['cash_received' => null, 'change' => null];
            }

            $amount = Decimal::normalize($payment['amount']);
            $received = Decimal::normalize($payment['cash_received']);

            return ['cash_received' => $received, 'change' => Decimal::subtract($received, $amount)];
        }, array_values($payments));
    }
}
