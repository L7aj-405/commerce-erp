<?php

namespace App\Actions\WooCommerce;

use App\Actions\Catalog\CreateProductAction;
use App\Actions\Catalog\CreateVariantAction;
use App\Actions\Inventory\AdjustInventoryAction;
use App\Enums\InventoryMovementType;
use App\Models\Brand;
use App\Models\InventoryBalance;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductChannelIdentifier;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WooCommerceIntegration;
use App\Models\WooCommerceSyncRun;
use App\Services\AuditLogger;
use App\Services\Catalog\VariantReferenceUniqueness;
use App\Services\Notifications\OperationalNotificationProducer;
use App\Services\WooCommerce\NormalizedWooProduct;
use App\Services\WooCommerce\NormalizedWooVariant;
use App\Services\WooCommerce\WooCategorySynchronizer;
use App\Services\WooCommerce\WooCommerceApiException;
use App\Services\WooCommerce\WooCommerceClient;
use App\Services\WooCommerce\WooCommerceProductNormalizer;
use App\Services\WooCommerce\WooTaxClassResolver;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use App\Support\SensitiveDataRedactor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Orchestrates a WooCommerce -> ERP product synchronization for one integration.
 *
 * WooCommerce is the authoritative direction. The run is idempotent: it upserts
 * Products / Variants keyed by integration-scoped remote mappings, so re-running
 * never duplicates. Each product is processed in its own small transaction — one
 * bad product is recorded and skipped, the rest continue.
 *
 * Observability (F3): the run persists its live `phase` / `progress` (settings,
 * categories, "Produits — page 3 / 12", variations of product #X, a 429 wait
 * with its retry time), the API diagnostics of every throttled / failed request
 * and, when it fails, where (`failed_during`) and why (`failure_reason`).
 * Rate limits are absorbed inside the run by the client's controlled backoff —
 * never by re-dispatching the whole job.
 *
 * Restart, not resume: WooCommerce has no stable "after id" cursor and page
 * numbers shift when the catalogue changes, so a page cursor could skip
 * products. A failed run is simply re-run from the start; the idempotent upserts
 * keep that free of duplicates (products, variants, channel identifiers), and
 * stock moves only by the delta to Woo's current quantity.
 */
class SyncWooCommerceProductsAction
{
    private ?WooCommerceClient $clientOverride = null;

    /** @var list<string> */
    private array $stockReconciliationMessages = [];

    private int $stockReconciliationsOmitted = 0;

    /** Phase / progress the run is working on (restored after a backoff wait). */
    private string $activePhase = WooCommerceSyncRun::PHASE_STARTING;

    /** @var array<string, mixed> */
    private array $activeProgress = [];

    private ?WooCommerceClient $client = null;

    public function __construct(
        private readonly WooCommerceProductNormalizer $normalizer,
        private readonly WooTaxClassResolver $taxResolver,
        private readonly CreateProductAction $createProduct,
        private readonly CreateVariantAction $createVariant,
        private readonly AdjustInventoryAction $adjustInventory,
        private readonly AuditLogger $audit,
        private readonly OperationalNotificationProducer $notifications,
        private readonly VariantReferenceUniqueness $references,
    ) {}

    /** Test seam: inject a fake client. */
    public function usingClient(WooCommerceClient $client): self
    {
        $this->clientOverride = $client;

        return $this;
    }

    public function execute(WooCommerceIntegration $integration, User $actor, string $mode = 'full'): WooCommerceSyncRun
    {
        $this->stockReconciliationMessages = [];
        $this->stockReconciliationsOmitted = 0;

        $lock = Cache::lock('woocommerce-sync:'.$integration->getKey(), 3900);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['sync' => 'Une synchronisation est déjà en cours pour cette intégration.']);
        }

        $organization = $integration->organization;
        $store = $integration->defaultStore
            ?? $organization->stores()->where('status', 'active')->orderBy('id')->first();
        $client = $this->clientOverride ?? WooCommerceClient::for($integration);

        $run = new WooCommerceSyncRun;
        $run->organization_id = $organization->getKey();
        $run->woocommerce_integration_id = $integration->getKey();
        $run->type = 'products';
        $run->mode = $mode;
        $run->status = WooCommerceSyncRun::STATUS_RUNNING;
        $run->phase = WooCommerceSyncRun::PHASE_STARTING;
        $run->progress = [];
        $run->started_at = now();
        $run->triggered_by_user_id = $actor->getKey();
        $run->errors = [];
        $run->save();

        $integration->forceFill(['last_product_sync_started_at' => now()])->save();
        $this->audit->record('woocommerce.product_sync_started', $actor, $organization, auditable: $integration, newValues: [
            'run_id' => $run->getKey(), 'mode' => $mode, 'sync_stock' => $integration->sync_stock,
        ]);

        $this->client = $client;
        $this->activePhase = WooCommerceSyncRun::PHASE_STARTING;
        $this->activeProgress = [];
        $client->onEvent(fn (array $event) => $this->onApiEvent($run, $event));

        try {
            $priceMeaning = $this->resolvePriceMeaning($integration, $client, $run);

            $categories = new WooCategorySynchronizer($integration);
            $categories->prime($this->loadCategories($client, $run));

            $query = [
                'per_page' => WooCommerceClient::perPage(),
                'orderby' => 'id',
                'order' => 'asc',
            ];
            if ($mode === 'incremental' && $integration->last_product_modified_cursor) {
                $query['modified_after'] = $integration->last_product_modified_cursor;
            }

            $page = 1;
            $maxPages = (int) config('woocommerce.max_pages', 2000);
            $newestModified = $integration->last_product_modified_cursor;

            $totalPages = null;
            do {
                $this->setPhase($run, WooCommerceSyncRun::PHASE_LOADING_PRODUCTS, ['page' => $page, 'total_pages' => $totalPages]);
                $result = $client->getProducts($query + ['page' => $page]);
                $totalPages = max(1, $result['total_pages']);
                $this->setPhase($run, WooCommerceSyncRun::PHASE_IMPORTING_PRODUCTS, [
                    'page' => $page, 'total_pages' => $totalPages, 'total_products' => $result['total'],
                ]);

                foreach ($result['items'] as $raw) {
                    $run->increment('products_read');
                    $remoteId = $raw['id'] ?? null;

                    try {
                        $variations = [];
                        if (($raw['type'] ?? 'simple') === 'variable') {
                            $this->setPhase($run, WooCommerceSyncRun::PHASE_LOADING_VARIATIONS, [
                                'page' => $page, 'total_pages' => $totalPages, 'total_products' => $result['total'], 'product_id' => (int) $remoteId,
                            ]);
                            $variations = $this->fetchVariations($client, (int) $remoteId);
                            $this->setPhase($run, WooCommerceSyncRun::PHASE_IMPORTING_PRODUCTS, [
                                'page' => $page, 'total_pages' => $totalPages, 'total_products' => $result['total'], 'product_id' => (int) $remoteId,
                            ]);
                        }
                        $normalized = $this->normalizer->normalize($raw, $variations, $integration);

                        DB::transaction(fn () => $this->syncProduct(
                            $normalized, $integration, $organization, $store, $actor, $run, $categories, $priceMeaning,
                        ), 1);

                        if ($normalized->dateModified && (! $newestModified || $normalized->dateModified > $newestModified)) {
                            $newestModified = $normalized->dateModified;
                        }
                    } catch (WooCommerceApiException $exception) {
                        throw $exception; // an API failure aborts the whole run
                    } catch (Throwable $exception) {
                        $run->increment('products_failed');
                        $this->recordIssue($run, $remoteId, $this->safeMessage($exception));
                    }
                }

                $page++;
            } while ($page <= $totalPages && $page <= $maxPages);

            $run->categories_synced = count($categories->resolvedMap());
            $run->status = $run->products_failed > 0
                ? WooCommerceSyncRun::STATUS_COMPLETED_WITH_ERRORS
                : WooCommerceSyncRun::STATUS_COMPLETED;
            $run->message = "Prix WooCommerce interprétés comme {$priceMeaning['label']}"
                .($priceMeaning['detected'] ? ' (détecté depuis les réglages de la boutique).' : ' (réglage non détecté — valeur par défaut).');
            if ($this->stockReconciliationMessages !== []) {
                $run->message .= "\nStock :\n".implode("\n", $this->stockReconciliationMessages);
                if ($this->stockReconciliationsOmitted > 0) {
                    $run->message .= "\n+ {$this->stockReconciliationsOmitted} autre(s) rapprochement(s) de stock.";
                }
            }
            $run->completed_at = now();
            $run->phase = WooCommerceSyncRun::PHASE_COMPLETED;
            $run->progress = ['total_pages' => $totalPages, 'pages_read' => $page - 1];
            $run->api_requests = $client->requestCount();
            $run->save();

            $integration->forceFill([
                'last_product_sync_completed_at' => now(),
                'last_product_modified_cursor' => $newestModified,
                'synced_product_count' => $this->mappedProductCount($integration),
            ])->save();
        } catch (WooCommerceApiException $exception) {
            $during = $this->describeLocation($exception->context);
            $this->failRun($run, $exception->userMessage()." Échec pendant : {$during}."
                .' Les produits déjà importés sont conservés ; relancer la synchronisation reprend depuis le début sans créer de doublons.',
                $exception->category, $during);
        } catch (Throwable $exception) {
            report($exception);
            $this->failRun($run, 'Une erreur inattendue a interrompu la synchronisation.', 'unexpected', $this->describeLocation([]));
        } finally {
            $this->client = null;
            $lock->release();
        }

        $this->audit->record(
            $run->status === WooCommerceSyncRun::STATUS_FAILED ? 'woocommerce.product_sync_failed' : 'woocommerce.product_sync_completed',
            $actor, $organization, auditable: $integration,
            newValues: $run->only([
                'id', 'status', 'products_read', 'products_created', 'products_updated',
                'products_skipped', 'products_failed', 'variants_synced', 'categories_synced', 'stock_adjustments',
            ]),
        );

        $this->notifications->wooCommerce($organization, $run);

        return $run->fresh();
    }

    /* -------------------------------------------------------------------------
     |  Per-product sync (runs inside its own transaction)
     * ---------------------------------------------------------------------- */

    private function syncProduct(
        NormalizedWooProduct $woo,
        WooCommerceIntegration $integration,
        Organization $organization,
        ?Store $store,
        User $actor,
        WooCommerceSyncRun $run,
        WooCategorySynchronizer $categories,
        array $priceMeaning,
    ): void {
        $product = $this->resolveProduct($woo, $integration, $organization);
        $creating = $product === null;

        $categoryId = null;
        foreach ($woo->categories as $wooCategory) {
            $categoryId = $categories->map($wooCategory)->getKey();
            break; // the first Woo category becomes the ERP default category
        }

        $brandId = $woo->brandName ? $this->resolveBrand($organization, $woo->brandName) : null;

        if ($creating) {
            $firstVariant = $woo->variants[0];
            $tax = $this->taxResolver->resolve($woo->taxStatus, $firstVariant->taxClass ?? $woo->taxClass, $organization, $store);
            if ($tax['warning']) {
                $this->recordIssue($run, $woo->remoteId, $tax['warning']);
            }

            $product = $this->createProduct->execute($actor, $organization, [
                'name' => $woo->name,
                'description' => $woo->description,
                'image_url' => $woo->imageUrl,
                'brand_id' => $brandId,
                'category_id' => $categoryId,
                'unit_id' => null,
                'status' => $woo->erpStatus(),
                'variant' => $this->variantPayload($firstVariant, $woo, $tax['tax_rate_id'], $priceMeaning, $organization, $run),
            ]);
            $run->increment('products_created');

            $variants = collect($product->variants->all());
            $this->linkChannel($integration, $product, $variants->first(), $woo, $woo->isVariable() ? $firstVariant : null);
            $run->increment('variants_synced');

            foreach (array_slice($woo->variants, 1) as $wooVariant) {
                $variantTax = $this->taxResolver->resolve($woo->taxStatus, $wooVariant->taxClass ?? $woo->taxClass, $organization, $store);
                if ($variantTax['warning']) {
                    $this->recordIssue($run, $woo->remoteId, $variantTax['warning']);
                }
                $erpVariant = $this->createVariant->execute($actor, $product, $this->variantPayload($wooVariant, $woo, $variantTax['tax_rate_id'], $priceMeaning, $organization, $run));
                $this->linkChannel($integration, $product, $erpVariant, $woo, $wooVariant);
                $run->increment('variants_synced');
            }
        } else {
            $product->forceFill([
                'name' => $woo->name,
                'description' => $woo->description,
                'image_url' => $woo->imageUrl,
                'brand_id' => $brandId ?? $product->brand_id,
                'default_category_id' => $categoryId ?? $product->default_category_id,
                'status' => $woo->erpStatus(),
            ])->save();
            $run->increment('products_updated');

            $seenVariantIds = [];
            foreach ($woo->variants as $wooVariant) {
                $tax = $this->taxResolver->resolve($woo->taxStatus, $wooVariant->taxClass ?? $woo->taxClass, $organization, $store);
                if ($tax['warning']) {
                    $this->recordIssue($run, $woo->remoteId, $tax['warning']);
                }

                $erpVariant = $this->resolveVariant($integration, $product, $woo, $wooVariant);
                if ($erpVariant) {
                    $this->applyVariantValues($erpVariant, $wooVariant, $woo, $tax['tax_rate_id'], $priceMeaning);
                    $erpVariant->save();
                } else {
                    $erpVariant = $this->createVariant->execute($actor, $product, $this->variantPayload($wooVariant, $woo, $tax['tax_rate_id'], $priceMeaning, $organization, $run));
                }
                $this->linkChannel($integration, $product, $erpVariant, $woo, $woo->isVariable() ? $wooVariant : null);
                $seenVariantIds[] = $erpVariant->getKey();
                $run->increment('variants_synced');
            }

            // Woo variations that vanished: deactivate (never hard-delete — historical usage).
            $product->variants()
                ->whereNotIn('id', $seenVariantIds)
                ->whereHas('channelIdentifiers', fn ($q) => $q
                    ->where('woocommerce_integration_id', $integration->getKey())
                    ->whereNotNull('remote_variation_id'))
                ->where('status', 'active')
                ->update(['status' => 'inactive']);
        }

        if ($this->stockSyncEnabled($integration, $actor)) {
            // Reload once after all variant mutations. The previous loop did
            // two fresh() queries per Woo variant before every stock update.
            $stockProduct = $product->fresh('variants.channelIdentifiers');
            foreach ($woo->variants as $index => $wooVariant) {
                $erpVariant = $this->resolveVariant($integration, $stockProduct, $woo, $wooVariant)
                    ?? $stockProduct->variants[$index] ?? null;
                if ($erpVariant) {
                    $this->reconcileStock($integration, $organization, $actor, $erpVariant, $wooVariant, $run);
                }
            }
        }
    }

    /* -------------------------------------------------------------------------
     |  Identity resolution
     * ---------------------------------------------------------------------- */

    private function resolveProduct(NormalizedWooProduct $woo, WooCommerceIntegration $integration, Organization $organization): ?Product
    {
        $mapping = ProductChannelIdentifier::query()
            ->where('organization_id', $organization->getKey())
            ->where('source', WooCommerceIntegration::CHANNEL)
            ->where('external_product_id', (string) $woo->remoteId)
            ->whereNull('remote_variation_id')
            // Adopt a legacy (CSV-import) mapping with no integration on the first API sync.
            ->where(fn ($q) => $q->where('woocommerce_integration_id', $integration->getKey())->orWhereNull('woocommerce_integration_id'))
            ->first();

        if ($mapping?->product) {
            return $mapping->product;
        }

        // Fall back to a valid, non-empty SKU match. NULL SKU is never an identity.
        if ($woo->sku !== null) {
            $variant = ProductVariant::query()
                ->where('organization_id', $organization->getKey())
                ->where('sku', $woo->sku)
                ->with('product')
                ->first();

            return $variant?->product;
        }

        return null;
    }

    private function resolveVariant(WooCommerceIntegration $integration, Product $product, NormalizedWooProduct $woo, NormalizedWooVariant $wooVariant): ?ProductVariant
    {
        $remoteEntityId = $wooVariant->remoteVariationId ?? $woo->remoteId;

        if ($product->relationLoaded('variants')) {
            $variants = $product->variants;
            $mapped = $variants->first(function (ProductVariant $variant) use ($integration, $remoteEntityId) {
                if (! $variant->relationLoaded('channelIdentifiers')) {
                    return false;
                }

                return $variant->channelIdentifiers->contains(fn (ProductChannelIdentifier $identifier) => $identifier->source === WooCommerceIntegration::CHANNEL
                    && (string) $identifier->external_product_id === (string) $remoteEntityId
                    && ($identifier->woocommerce_integration_id === null
                        || (int) $identifier->woocommerce_integration_id === (int) $integration->getKey()));
            });
            if ($mapped) {
                return $mapped;
            }
            if ($wooVariant->sku !== null && ($bySku = $variants->firstWhere('sku', $wooVariant->sku))) {
                return $bySku;
            }
            if (! $woo->isVariable() && $variants->count() === 1) {
                return $variants->first();
            }

            return null;
        }

        $mapping = ProductChannelIdentifier::query()
            ->where('organization_id', $product->organization_id)
            ->where('source', WooCommerceIntegration::CHANNEL)
            ->where('external_product_id', (string) $remoteEntityId)
            ->whereNotNull('product_variant_id')
            ->where(fn ($q) => $q->where('woocommerce_integration_id', $integration->getKey())->orWhereNull('woocommerce_integration_id'))
            ->first();

        if ($mapping?->productVariant && (int) $mapping->productVariant->product_id === (int) $product->getKey()) {
            return $mapping->productVariant;
        }

        if ($wooVariant->sku !== null) {
            return $product->variants()->where('sku', $wooVariant->sku)->first();
        }

        // Simple product with no mapping yet: the single existing variant.
        if (! $woo->isVariable() && $product->variants()->count() === 1) {
            return $product->variants()->first();
        }

        return null;
    }

    /* -------------------------------------------------------------------------
     |  Payload / value builders
     * ---------------------------------------------------------------------- */

    /** @return array<string, mixed> */
    private function variantPayload(NormalizedWooVariant $v, NormalizedWooProduct $woo, ?int $taxRateId, array $priceMeaning, Organization $organization, WooCommerceSyncRun $run): array
    {
        $effective = $v->effectivePrice ?? $v->regularPrice ?? '0.0000';
        $regular = $v->regularPrice ?? $effective;
        $promo = $v->salePrice && Decimal::compare($v->salePrice, $regular) < 0 ? $v->salePrice : null;

        $payload = [
            'label' => $woo->isVariable() ? ($v->label() ?? ($v->sku ?? null)) : null,
            'sku' => $v->sku,
            'reference' => $this->incomingReference($v, $woo, $organization, $run),
            'barcode' => null,
            // Variation's own Woo image, already falling back to the parent's main
            // image inside the normalizer when the variation has none (see
            // WooCommerceProductNormalizer::normalizeVariation) — never the parent
            // image unconditionally.
            'image_url' => $v->imageUrl,
            'purchase_price' => null,
            'regular_sale_price' => $regular,
            'promotional_sale_price' => $promo,
            'tax_rate_id' => $taxRateId,
            'status' => $v->status === 'publish' ? 'active' : ($woo->erpStatus()),
        ];

        if ($priceMeaning['includes_tax']) {
            $payload['public_price_ttc'] = $effective;
        } else {
            $payload['unit_price_ht'] = $effective;
            $payload['default_sale_price'] = $effective;
        }

        return $payload;
    }

    /**
     * A Woo reference already held by another variant of the organization is
     * dropped (variant created with a NULL reference) and reported as a sync
     * warning — never overwritten, never duplicated, never a product failure.
     */
    private function incomingReference(NormalizedWooVariant $v, NormalizedWooProduct $woo, Organization $organization, WooCommerceSyncRun $run): ?string
    {
        $reference = $this->references->normalize($v->reference);
        if ($reference === null || ! $this->references->conflicts((int) $organization->getKey(), $reference)) {
            return $reference;
        }

        $remoteEntityId = $v->remoteVariationId ?? $woo->remoteId;
        $this->recordIssue($run, $woo->remoteId, SensitiveDataRedactor::text(
            'duplicate_reference_skipped : la référence « '.Str::limit($reference, 80)." » (Woo #{$remoteEntityId}) appartient déjà à une autre variante ; variante synchronisée sans référence.",
            400,
        ));

        return null;
    }

    private function applyVariantValues(ProductVariant $variant, NormalizedWooVariant $v, NormalizedWooProduct $woo, ?int $taxRateId, array $priceMeaning): void
    {
        $effective = $v->effectivePrice ?? $v->regularPrice ?? $variant->default_sale_price ?? '0.0000';
        $regular = $v->regularPrice ?? $effective;
        $promo = $v->salePrice && Decimal::compare($v->salePrice, $regular) < 0 ? $v->salePrice : null;

        $variant->regular_sale_price = $regular;
        $variant->promotional_sale_price = $promo;
        $variant->tax_rate_id = $taxRateId;
        // Re-applied on every sync so a changed or removed Woo variation image is
        // reflected here too — never left stale (see class doc on
        // WooCommerceProductNormalizer::normalizeVariation for the fallback rule).
        $variant->image_url = $v->imageUrl;
        if ($woo->isVariable()) {
            $variant->label = $v->label() ?? $variant->label;
        }
        $variant->status = $v->status === 'publish' ? 'active' : $woo->erpStatus();

        if ($priceMeaning['includes_tax']) {
            $variant->public_price_ttc = $effective;
            $variant->unit_price_ht = null;
            $variant->default_sale_price = $promo ?? $regular;
        } else {
            $variant->unit_price_ht = $effective;
            $variant->public_price_ttc = null;
            $variant->default_sale_price = $effective;
        }

        // Keep an explicit Woo SKU in sync; never fabricate one.
        if ($v->sku !== null && $variant->sku !== $v->sku
            && ! ProductVariant::query()->where('organization_id', $variant->organization_id)->where('sku', $v->sku)->whereKeyNot($variant->getKey())->exists()) {
            $variant->sku = $v->sku;
        }
    }

    private function linkChannel(WooCommerceIntegration $integration, Product $product, ProductVariant $variant, NormalizedWooProduct $woo, ?NormalizedWooVariant $wooVariant): void
    {
        // Product-level anchor (variable products keep product_variant_id null).
        // Keyed on the pre-existing (organization, source, remote id) unique so a
        // legacy CSV-import mapping is adopted rather than colliding.
        $this->upsertIdentifier([
            'organization_id' => $product->organization_id,
            'source' => WooCommerceIntegration::CHANNEL,
            'external_product_id' => (string) $woo->remoteId,
        ], [
            'woocommerce_integration_id' => $integration->getKey(),
            'product_id' => $product->getKey(),
            'product_variant_id' => $woo->isVariable() ? null : $variant->getKey(),
            'remote_parent_id' => null,
            'remote_variation_id' => null,
            'external_stock_status' => $woo->stockStatus,
            'remote_modified_at' => $woo->dateModified,
            'last_synced_at' => now(),
        ]);

        if ($wooVariant && $wooVariant->remoteVariationId) {
            $this->upsertIdentifier([
                'organization_id' => $product->organization_id,
                'source' => WooCommerceIntegration::CHANNEL,
                'external_product_id' => (string) $wooVariant->remoteVariationId,
            ], [
                'woocommerce_integration_id' => $integration->getKey(),
                'product_id' => $product->getKey(),
                'product_variant_id' => $variant->getKey(),
                'remote_parent_id' => (string) $woo->remoteId,
                'remote_variation_id' => (string) $wooVariant->remoteVariationId,
                'external_stock_status' => $wooVariant->stockStatus,
                'remote_modified_at' => $woo->dateModified,
                'last_synced_at' => now(),
            ]);
        }
    }

    /**
     * updateOrCreate-style upsert without mass assignment — ProductChannelIdentifier
     * is fully guarded ($guarded = ['*']), so every attribute is set explicitly.
     *
     * @param  array<string, mixed>  $key
     * @param  array<string, mixed>  $values
     */
    private function upsertIdentifier(array $key, array $values): void
    {
        $identifier = ProductChannelIdentifier::query()->where($key)->first() ?? new ProductChannelIdentifier;

        foreach ($key + $values as $attribute => $value) {
            $identifier->{$attribute} = $value;
        }

        $identifier->save();
    }

    /* -------------------------------------------------------------------------
     |  Stock reconciliation (through the inventory ledger, never a direct write)
     * ---------------------------------------------------------------------- */

    private function reconcileStock(WooCommerceIntegration $integration, Organization $organization, User $actor, ProductVariant $variant, NormalizedWooVariant $wooVariant, WooCommerceSyncRun $run): void
    {
        if (! $wooVariant->manageStock || $wooVariant->stockQuantity === null) {
            return;
        }

        $warehouse = Warehouse::query()
            ->where('organization_id', $organization->getKey())
            ->whereKey($integration->default_warehouse_id)
            ->where('status', 'active')
            ->first();
        if (! $warehouse) {
            $this->recordIssue($run, null, 'Stock non synchronisé : entrepôt cible introuvable ou inactif.');

            return;
        }

        $target = InventoryQuantity::normalize((string) max(0, $wooVariant->stockQuantity));

        /*
         * WooCommerce's stock quantity represents the sellable quantity for the
         * whole ERP organization, not the quantity physically present in the
         * integration warehouse. We therefore reconcile Woo's total against the
         * aggregate ERP physical stock and apply only the delta to the configured
         * sync warehouse through the normal inventory ledger.
         */
        // Direct balance lock (allow-listed in InventoryBalanceLockOrderTest): one variant, ascending warehouse_id,
        // which matches the canonical order; unlike InventoryBalanceLocker it does not create missing rows.
        $balances = InventoryBalance::query()
            ->where('organization_id', $organization->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->whereHas('warehouse', fn ($query) => $query
                ->where('organization_id', $organization->getKey())
                ->where('status', 'active'))
            ->orderBy('warehouse_id')
            ->lockForUpdate()
            ->get(['warehouse_id', 'on_hand', 'reserved']);

        $current = $balances->reduce(
            fn (string $carry, InventoryBalance $balance) => InventoryQuantity::add($carry, $balance->available),
            '0.0000',
        );

        $delta = InventoryQuantity::subtract($target, $current);
        if (InventoryQuantity::compare($delta, '0.0000') === 0) {
            $this->recordStockReconciliation($variant, $target, $current, $delta, [], $target);

            return;
        }

        $reference = "WOO-SYNC-{$run->getKey()}-V{$variant->getKey()}";
        $reason = 'Synchronisation WooCommerce';

        try {
            /** @var list<array{warehouse:string,quantity:string}> $adjustments */
            $adjustments = DB::transaction(function () use ($actor, $organization, $warehouse, $variant, $run, $balances, $delta, $reason, $reference): array {
                if (InventoryQuantity::compare($delta, '0.0000') > 0) {
                    $this->adjustInventory->execute(
                        $actor, $organization, $warehouse, $variant,
                        InventoryMovementType::AdjustmentIn, $delta, $reason, $reference,
                    );
                    $run->increment('stock_adjustments');

                    return [['warehouse' => $warehouse->name, 'quantity' => '+'.$delta]];
                }

                $remaining = ltrim($delta, '-');
                $warehouseIds = $balances->pluck('warehouse_id')->map(fn ($id) => (int) $id)->all();
                $warehouses = Warehouse::query()
                    ->where('organization_id', $organization->getKey())
                    ->whereIn('id', $warehouseIds)
                    ->where('status', 'active')
                    ->get()
                    ->keyBy('id');
                $orderedBalances = $balances->sortBy(fn (InventoryBalance $balance) => (int) $balance->warehouse_id === (int) $warehouse->getKey()
                    ? -1
                    : (int) $balance->warehouse_id);
                $applied = [];

                foreach ($orderedBalances as $balance) {
                    if (InventoryQuantity::compare($remaining, '0.0000') === 0) {
                        break;
                    }
                    $available = $balance->available;
                    if (InventoryQuantity::compare($available, '0.0000') <= 0) {
                        continue;
                    }
                    $quantity = InventoryQuantity::compare($available, $remaining) >= 0 ? $remaining : $available;
                    $targetWarehouse = $warehouses->get((int) $balance->warehouse_id);
                    if (! $targetWarehouse) {
                        continue;
                    }
                    $this->adjustInventory->execute(
                        $actor, $organization, $targetWarehouse, $variant,
                        InventoryMovementType::AdjustmentOut, $quantity, $reason, $reference,
                    );
                    $run->increment('stock_adjustments');
                    $applied[] = ['warehouse' => $targetWarehouse->name, 'quantity' => '-'.$quantity];
                    $remaining = InventoryQuantity::subtract($remaining, $quantity);
                }

                if (InventoryQuantity::compare($remaining, '0.0000') !== 0) {
                    throw ValidationException::withMessages(['quantity' => 'Le stock disponible total ne permet pas le rapprochement WooCommerce.']);
                }

                return $applied;
            });
            $this->recordStockReconciliation($variant, $target, $current, $delta, $adjustments, $target);
        } catch (ValidationException $exception) {
            $this->recordIssue($run, null, 'Stock non réconcilié pour '.($variant->sku ?? "variante #{$variant->getKey()}").' : '.$this->firstMessage($exception));
        }
    }

    /** @param list<array{warehouse:string,quantity:string}> $adjustments */
    private function recordStockReconciliation(ProductVariant $variant, string $woo, string $before, string $delta, array $adjustments, string $after): void
    {
        if (count($this->stockReconciliationMessages) >= 50) {
            $this->stockReconciliationsOmitted++;

            return;
        }

        $adjustmentText = $adjustments === []
            ? 'aucun ajustement'
            : implode(', ', array_map(fn (array $adjustment) => $adjustment['warehouse'].' '.$adjustment['quantity'], $adjustments));
        $signedDelta = InventoryQuantity::compare($delta, '0.0000') > 0 ? '+'.$delta : $delta;
        $this->stockReconciliationMessages[] = ($variant->sku ?? "variante #{$variant->getKey()}")
            ." — Woo {$woo}; ERP avant {$before}; écart {$signedDelta}; {$adjustmentText}; ERP après {$after}.";
    }

    private function stockSyncEnabled(WooCommerceIntegration $integration, User $actor): bool
    {
        return $integration->sync_stock
            && $integration->default_warehouse_id
            && $actor->hasPermission($integration->organization_id, 'inventory.adjust');
    }

    /* -------------------------------------------------------------------------
     |  Small helpers
     * ---------------------------------------------------------------------- */

    private function resolveBrand(Organization $organization, string $name): int
    {
        $existing = Brand::query()
            ->where('organization_id', $organization->getKey())
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->first();
        if ($existing) {
            return $existing->getKey();
        }

        $base = Str::slug($name) ?: 'marque';
        $slug = $base;
        $suffix = 2;
        while (Brand::query()->where('organization_id', $organization->getKey())->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$suffix++;
        }

        $brand = new Brand;
        $brand->organization_id = $organization->getKey();
        $brand->name = trim($name);
        $brand->slug = $slug;
        $brand->status = 'active';
        $brand->save();

        return $brand->getKey();
    }

    /** @return array{includes_tax: bool, label: string, detected: bool} */
    private function resolvePriceMeaning(WooCommerceIntegration $integration, WooCommerceClient $client, WooCommerceSyncRun $run): array
    {
        if ($integration->prices_include_tax !== null) {
            return ['includes_tax' => $integration->prices_include_tax, 'label' => $integration->prices_include_tax ? 'TTC' : 'HT', 'detected' => false];
        }

        // Read once, then stored on the integration: later runs skip this request.
        $this->setPhase($run, WooCommerceSyncRun::PHASE_LOADING_SETTINGS, []);
        try {
            $detected = $client->getPricesIncludeTax();
        } catch (WooCommerceApiException $exception) {
            // Only a missing / unreadable setting falls back to the default — and
            // says so. A rate limit, auth or network failure stops the run.
            if (! in_array($exception->category, [WooCommerceApiException::API_UNAVAILABLE, WooCommerceApiException::INVALID_RESPONSE], true)) {
                throw $exception;
            }
            $this->recordIssue($run, null, 'Avertissement : réglage WooCommerce « prix saisis TTC/HT » non lisible ('.$exception->userMessage().') — prix interprétés TTC par défaut.');
            $detected = null;
        }
        if ($detected !== null) {
            $integration->forceFill(['prices_include_tax' => $detected])->save();

            return ['includes_tax' => $detected, 'label' => $detected ? 'TTC' : 'HT', 'detected' => true];
        }

        // Undetected: default to TTC (the common retail case) but say so in the run message.
        return ['includes_tax' => true, 'label' => 'TTC', 'detected' => false];
    }

    /** @param list<array<string, mixed>> $out */
    private function fetchVariations(WooCommerceClient $client, int $productId): array
    {
        $all = [];
        $page = 1;
        $maxPages = (int) config('woocommerce.max_pages', 2000);

        do {
            $result = $client->getProductVariations($productId, [
                'per_page' => WooCommerceClient::perPage(),
                'page' => $page,
            ]);
            $all = array_merge($all, $result['items']);
            $totalPages = max(1, $result['total_pages']);
            $page++;
        } while ($page <= $totalPages && $page <= $maxPages);

        return $all;
    }

    private function mappedProductCount(WooCommerceIntegration $integration): int
    {
        return ProductChannelIdentifier::query()
            ->where('organization_id', $integration->organization_id)
            ->where('woocommerce_integration_id', $integration->getKey())
            ->where('source', WooCommerceIntegration::CHANNEL)
            ->whereNull('remote_variation_id')
            ->distinct('product_id')
            ->count('product_id');
    }

    private function failRun(WooCommerceSyncRun $run, string $message, string $reason, string $during): void
    {
        $run->status = WooCommerceSyncRun::STATUS_FAILED;
        $run->phase = WooCommerceSyncRun::PHASE_FAILED;
        $run->progress = $this->activeProgress;
        $run->failure_reason = $reason;
        $run->failed_during = Str::limit($during, 250, '');
        $run->message = $message;
        $run->completed_at = now();
        $run->api_requests = $this->client?->requestCount() ?? $run->api_requests;
        $run->save();
    }

    /* -------------------------------------------------------------------------
     |  Metadata, phases, progress and API diagnostics
     * ---------------------------------------------------------------------- */

    /**
     * The category tree, loaded once per run. A failure that only concerns this
     * optional metadata is recorded as a visible warning and the run continues
     * with categories taken from the products themselves; a rate limit, an
     * authentication, network or SSRF failure stops the run (products would
     * fail the same way).
     *
     * @return array<int, array<string, mixed>>
     */
    private function loadCategories(WooCommerceClient $client, WooCommerceSyncRun $run): array
    {
        $this->setPhase($run, WooCommerceSyncRun::PHASE_LOADING_CATEGORIES, []);

        try {
            return $client->getAllProductCategories();
        } catch (WooCommerceApiException $exception) {
            if (! in_array($exception->category, [WooCommerceApiException::API_UNAVAILABLE, WooCommerceApiException::INVALID_RESPONSE, WooCommerceApiException::TRANSIENT], true)) {
                throw $exception;
            }
            $this->recordIssue($run, null, 'Avertissement : catégories WooCommerce non chargées ('.$exception->userMessage().') — hiérarchie non mise à jour, catégories reprises depuis les produits.');

            return [];
        }
    }

    /** @param array<string, mixed> $progress */
    private function setPhase(WooCommerceSyncRun $run, string $phase, array $progress): void
    {
        $this->activePhase = $phase;
        $this->activeProgress = $progress;
        $run->phase = $phase;
        $run->progress = $progress;
        $run->api_requests = $this->client?->requestCount() ?? $run->api_requests;
        $run->saveQuietly();
    }

    /**
     * Client events: a backoff wait is shown as a live `rate_limited` /
     * `retrying` phase (never as a failure) and the work phase is restored once
     * the request succeeds; every throttled / failed request is kept in the
     * run's API diagnostics.
     *
     * @param  array<string, mixed>  $event
     */
    private function onApiEvent(WooCommerceSyncRun $run, array $event): void
    {
        if ($event['type'] === 'recovered') {
            $run->phase = $this->activePhase;
            $run->progress = $this->activeProgress;
            $run->api_requests = $this->client?->requestCount() ?? $run->api_requests;
            $run->saveQuietly();

            return;
        }

        $diagnostics = $run->api_diagnostics ?? [];
        $diagnostics[] = [
            'at' => now()->toIso8601String(),
            'phase' => $this->activePhase,
            'location' => $this->describeLocation($event),
            ...array_intersect_key($event, array_flip([
                'type', 'endpoint', 'page', 'per_page', 'product_id', 'status', 'error', 'attempt', 'max_attempts',
                'retry_after_seconds', 'retry_in_seconds', 'rate_limit_headers', 'duration_ms', 'reason',
            ])),
        ];
        $run->api_diagnostics = array_slice($diagnostics, -WooCommerceSyncRun::MAX_DIAGNOSTICS);
        if (($event['status'] ?? null) === 429) {
            $run->rate_limit_hits = (int) $run->rate_limit_hits + 1;
        }

        if ($event['type'] === 'retrying') {
            $run->phase = ($event['status'] ?? null) === 429 ? WooCommerceSyncRun::PHASE_RATE_LIMITED : WooCommerceSyncRun::PHASE_RETRYING;
            $run->progress = [
                ...$this->activeProgress,
                'resume_phase' => $this->activePhase,
                'retry_status' => $event['status'] ?? null,
                'retry_in_seconds' => $event['retry_in_seconds'] ?? null,
                'retry_at' => $event['retry_at'] ?? null,
                'retry_after_seconds' => $event['retry_after_seconds'] ?? null,
                'attempt' => $event['next_attempt'] ?? null,
                'max_attempts' => $event['max_attempts'] ?? null,
            ];
        }
        $run->api_requests = $this->client?->requestCount() ?? $run->api_requests;
        $run->saveQuietly();
    }

    /**
     * Human location of the work in progress (or of a failed request), e.g.
     * "Produits — page 3 / 12" or "Variantes du produit Woo #123 — page 2".
     *
     * @param  array<string, mixed>  $request  safe request diagnostics, when known
     */
    private function describeLocation(array $request): string
    {
        $progress = $this->activeProgress;
        $pageOf = fn (?int $page) => $page === null ? '' : ' — page '.$page.(isset($progress['total_pages']) ? ' / '.$progress['total_pages'] : '');

        return match ($this->activePhase) {
            WooCommerceSyncRun::PHASE_LOADING_SETTINGS => 'réglages WooCommerce (prix TTC/HT)',
            WooCommerceSyncRun::PHASE_LOADING_CATEGORIES => 'catégories WooCommerce'.(isset($request['page']) ? ' — page '.$request['page'] : ''),
            WooCommerceSyncRun::PHASE_LOADING_PRODUCTS => 'produits WooCommerce'.$pageOf($request['page'] ?? $progress['page'] ?? null),
            WooCommerceSyncRun::PHASE_LOADING_VARIATIONS => 'variantes du produit Woo #'.($request['product_id'] ?? $progress['product_id'] ?? '?')
                .(isset($request['page']) ? ' — page '.$request['page'] : '')
                .(isset($progress['page']) ? ' (produits page '.$progress['page'].(isset($progress['total_pages']) ? ' / '.$progress['total_pages'] : '').')' : ''),
            WooCommerceSyncRun::PHASE_IMPORTING_PRODUCTS => 'import des produits'.$pageOf($progress['page'] ?? null),
            default => 'préparation / connexion',
        };
    }

    private function recordIssue(WooCommerceSyncRun $run, mixed $remoteId, string $message): void
    {
        $errors = $run->errors ?? [];
        $errors[] = ['remote_id' => $remoteId !== null ? (string) $remoteId : null, 'message' => Str::limit($message, 500, '')];
        $run->errors = array_slice($errors, -200);
        $run->saveQuietly();
    }

    private function safeMessage(Throwable $exception): string
    {
        $message = preg_replace('/\s+/', ' ', $exception->getMessage()) ?: 'Erreur de synchronisation.';

        return SensitiveDataRedactor::text($message, 400);
    }

    private function firstMessage(ValidationException $exception): string
    {
        $all = $exception->errors();
        $first = reset($all);

        return is_array($first) ? (string) ($first[0] ?? 'Refusé.') : (string) $first;
    }
}
