<?php

namespace App\Actions\Inventory\Counts;

use App\Actions\Inventory\Counts\Concerns\ManagesInventoryCount;
use App\Enums\InventoryCountMode;
use App\Enums\InventoryCountStatus;
use App\Enums\WarehouseStatus;
use App\Models\InventoryCountSession;
use App\Models\Organization;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Services\Inventory\Counts\InventoryCountNumberGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** INV-01 step 1-2: create a count session or edit its warehouse, mode, blind flag, date and product scope (draft only). */
class SaveInventoryCountDraftAction
{
    use ManagesInventoryCount;

    public function __construct(private readonly InventoryCountNumberGenerator $numbers, private readonly AuditLogger $audit) {}

    /**
     * @param  array{warehouse_id?: mixed, mode?: mixed, blind?: mixed, count_date?: mixed, title?: mixed, notes?: mixed, scope?: mixed, row_version?: mixed}  $input
     */
    public function execute(User $actor, Organization $organization, array $input, ?InventoryCountSession $existing = null): InventoryCountSession
    {
        $this->authorizeCount($actor, $organization, 'inventory.counts.manage');
        abort_if($existing !== null && (int) $existing->organization_id !== (int) $organization->getKey(), 404);

        $warehouseId = is_numeric($input['warehouse_id'] ?? null) ? (int) $input['warehouse_id'] : (int) ($existing?->warehouse_id ?? 0);
        $warehouse = Warehouse::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->whereKey($warehouseId)->first();
        if ($warehouse === null || $warehouse->status !== WarehouseStatus::Active) {
            throw ValidationException::withMessages(['warehouse_id' => 'Choisissez un entrepôt actif.']);
        }
        $mode = InventoryCountMode::tryFrom((string) ($input['mode'] ?? $existing?->mode?->value ?? InventoryCountMode::CutOff->value));
        if ($mode === null) {
            throw ValidationException::withMessages(['mode' => 'Mode d’inventaire inconnu.']);
        }
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', (string) ($input['count_date'] ?? $existing?->count_date?->toDateString() ?? now()->toDateString()));
        } catch (\Throwable) {
            $date = false;
        }
        if ($date === false) {
            throw ValidationException::withMessages(['count_date' => 'Date d’inventaire invalide.']);
        }
        $scope = $this->scope($input['scope'] ?? $existing?->scope ?? []);
        $blind = array_key_exists('blind', $input) ? filter_var($input['blind'], FILTER_VALIDATE_BOOL) : ($existing?->blind ?? true);
        $title = mb_substr(trim((string) ($input['title'] ?? $existing?->title ?? '')), 0, 160) ?: null;
        $notes = mb_substr(trim((string) ($input['notes'] ?? $existing?->notes ?? '')), 0, 5000) ?: null;
        $rowVersion = is_numeric($input['row_version'] ?? null) ? (int) $input['row_version'] : null;

        return DB::transaction(function () use ($actor, $organization, $existing, $warehouse, $mode, $date, $scope, $blind, $title, $notes, $rowVersion) {
            if ($existing !== null) {
                $session = $this->lockSession($organization, (int) $existing->getKey());
                $this->assertStatus($session, [InventoryCountStatus::Draft], 'Seul un inventaire en brouillon peut être modifié.');
                $this->assertVersion($session, $rowVersion);
            } else {
                $session = new InventoryCountSession;
                $session->organization_id = $organization->getKey();
                $session->status = InventoryCountStatus::Draft;
                $session->created_by_user_id = $actor->getKey();
            }
            $session->warehouse_id = $warehouse->getKey();
            $session->mode = $mode;
            $session->blind = $blind;
            $session->count_date = $date->toDateString();
            $session->scope = $scope;
            $session->title = $title;
            $session->notes = $notes;
            $session->row_version = (int) $session->row_version + 1;
            if ($existing === null) {
                $session->session_number = $this->numbers->next($organization, (int) $date->year);
            }
            $session->save();
            $this->audit->record($existing === null ? 'inventory_count.created' : 'inventory_count.updated', $actor, $organization, auditable: $session, newValues: [
                'session_number' => $session->session_number, 'warehouse_id' => $warehouse->getKey(), 'mode' => $mode->value,
                'blind' => $blind, 'count_date' => $session->count_date->toDateString(), 'scope' => $scope,
            ]);

            return $session;
        });
    }

    /** @return array{category_ids: list<int>, brand_ids: list<int>, product_ids: list<int>, include_zero_stock: bool} */
    private function scope(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $ids = fn (string $key) => array_values(array_unique(array_filter(array_map('intval', (array) ($raw[$key] ?? [])), fn (int $id) => $id > 0)));

        return [
            'category_ids' => $ids('category_ids'),
            'brand_ids' => $ids('brand_ids'),
            'product_ids' => $ids('product_ids'),
            'include_zero_stock' => filter_var($raw['include_zero_stock'] ?? false, FILTER_VALIDATE_BOOL),
        ];
    }
}
