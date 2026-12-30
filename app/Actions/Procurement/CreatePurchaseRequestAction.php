<?php

namespace App\Actions\Procurement;

use App\Actions\Procurement\Concerns\AuthorizesReplenishment;
use App\Enums\PurchaseRequestSource;
use App\Enums\PurchaseRequestStatus;
use App\Models\InventoryReplenishmentRule;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Services\Procurement\PurchaseRequestNumberGenerator;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-03 T05: a purchase request (DA-000001) — manual, or accepted replenishment proposals (source reorder).
 *
 * Store = the actor's active store (D-A2). A line built from a rule is refused while another request line of that rule
 * is still open (not converted): accepting the same proposal twice creates one demand. The rules are locked first
 * (they sit with purchase requests, position 3 of the canonical order), which serialises two concurrent acceptances.
 */
class CreatePurchaseRequestAction
{
    use AuthorizesReplenishment;

    private const MAX_LINES = 200;

    public function __construct(
        private readonly PurchaseRequestNumberGenerator $numbers,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array{store_id: int, source?: string, notes?: ?string, lines: list<array{product_variant_id: int, warehouse_id: int, quantity: mixed, suggested_supplier_id?: ?int, replenishment_rule_id?: ?int}>} $data */
    public function execute(User $actor, Organization $organization, array $data): PurchaseRequest
    {
        $this->authorizeReplenishment($actor, $organization, ['procurement.replenishment.manage', 'procurement.orders.create']);
        $store = Store::query()->where('organization_id', $organization->getKey())->whereKey($data['store_id'] ?? 0)->first();
        abort_unless($store !== null && (int) $actor->active_store_id === (int) $store->getKey()
            && $actor->storeMemberships()->where('store_id', $store->getKey())->exists(), 403);
        $source = PurchaseRequestSource::tryFrom((string) ($data['source'] ?? PurchaseRequestSource::Manual->value));
        if ($source === null) {
            throw ValidationException::withMessages(['source' => 'Origine de la demande inconnue.']);
        }
        $lines = array_values($data['lines'] ?? []);
        if ($lines === [] || count($lines) > self::MAX_LINES) {
            throw ValidationException::withMessages(['lines' => 'Une demande d’achat contient entre 1 et '.self::MAX_LINES.' lignes.']);
        }

        return DB::transaction(function () use ($actor, $organization, $store, $source, $lines, $data) {
            $ruleIds = collect($lines)->pluck('replenishment_rule_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $rules = $ruleIds === [] ? collect() : InventoryReplenishmentRule::query()->where('organization_id', $organization->getKey())
                ->whereKey($ruleIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $variants = ProductVariant::query()->where('organization_id', $organization->getKey())->whereKey(collect($lines)->pluck('product_variant_id')->all())->get()->keyBy('id');
            $warehouses = Warehouse::query()->where('organization_id', $organization->getKey())->whereKey(collect($lines)->pluck('warehouse_id')->all())->get()->keyBy('id');
            $suppliers = Supplier::query()->where('organization_id', $organization->getKey())->where('active', true)->whereKey(collect($lines)->pluck('suggested_supplier_id')->filter()->all())->get()->keyBy('id');

            $prepared = [];
            foreach ($lines as $index => $line) {
                $variant = $variants->get((int) ($line['product_variant_id'] ?? 0));
                $warehouse = $warehouses->get((int) ($line['warehouse_id'] ?? 0));
                if ($variant === null) {
                    throw ValidationException::withMessages(["lines.{$index}.product_variant_id" => 'Article introuvable.']);
                }
                if ($warehouse === null) {
                    throw ValidationException::withMessages(["lines.{$index}.warehouse_id" => 'Entrepôt introuvable.']);
                }
                $quantity = InventoryQuantity::normalize((string) ($line['quantity'] ?? '0'), "lines.{$index}.quantity");
                if (Decimal::compare($quantity, '0') <= 0) {
                    throw ValidationException::withMessages(["lines.{$index}.quantity" => 'La quantité demandée doit être positive.']);
                }
                $supplierId = ($line['suggested_supplier_id'] ?? null) ?: null;
                if ($supplierId !== null && ! $suppliers->has((int) $supplierId)) {
                    throw ValidationException::withMessages(["lines.{$index}.suggested_supplier_id" => 'Fournisseur introuvable ou inactif.']);
                }
                $ruleId = ($line['replenishment_rule_id'] ?? null) ?: null;
                if ($ruleId !== null) {
                    $rule = $rules->get((int) $ruleId);
                    if ($rule === null || (int) $rule->warehouse_id !== (int) $warehouse->getKey() || (int) $rule->product_variant_id !== (int) $variant->getKey()) {
                        throw ValidationException::withMessages(["lines.{$index}.replenishment_rule_id" => 'Règle de réapprovisionnement incohérente.']);
                    }
                    $pending = PurchaseRequestLine::query()->where('organization_id', $organization->getKey())->where('replenishment_rule_id', $rule->getKey())
                        ->whereNull('purchase_order_line_id')
                        ->whereHas('purchaseRequest', fn ($query) => $query->where('status', PurchaseRequestStatus::Open->value))->exists();
                    if ($pending) {
                        throw ValidationException::withMessages(["lines.{$index}.replenishment_rule_id" => 'Une demande d’achat est déjà ouverte pour cette proposition.']);
                    }
                }
                $prepared[] = compact('variant', 'warehouse', 'quantity', 'supplierId', 'ruleId');
            }

            $request = new PurchaseRequest;
            $request->organization_id = $organization->getKey();
            $request->store_id = $store->getKey();
            $request->request_number = $this->numbers->next($organization);
            $request->source = $source;
            $request->status = PurchaseRequestStatus::Open;
            $request->notes = trim((string) ($data['notes'] ?? '')) ?: null;
            $request->requested_by_user_id = $actor->getKey();
            $request->save();
            foreach ($prepared as $row) {
                $line = new PurchaseRequestLine;
                $line->organization_id = $organization->getKey();
                $line->purchase_request_id = $request->getKey();
                $line->product_variant_id = $row['variant']->getKey();
                $line->warehouse_id = $row['warehouse']->getKey();
                $line->quantity = $row['quantity'];
                $line->suggested_supplier_id = $row['supplierId'];
                $line->replenishment_rule_id = $row['ruleId'];
                $line->save();
            }
            $this->audit->record('purchase_request.created', $actor, $organization, $store, $request, newValues: [
                'request_number' => $request->request_number, 'source' => $source->value,
                'lines' => array_map(fn (array $row) => ['product_variant_id' => $row['variant']->getKey(), 'warehouse_id' => $row['warehouse']->getKey(),
                    'quantity' => $row['quantity'], 'suggested_supplier_id' => $row['supplierId'], 'replenishment_rule_id' => $row['ruleId']], $prepared),
            ]);

            return $request->load('lines');
        });
    }
}
