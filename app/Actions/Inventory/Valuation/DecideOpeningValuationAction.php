<?php

namespace App\Actions\Inventory\Valuation;

use App\Actions\Inventory\Valuation\Concerns\AuthorizesValuationAction;
use App\Enums\InventoryOpeningValuationStatus;
use App\Models\InventoryOpeningValuation;
use App\Models\InventoryValuationEntry;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\Valuation\InventoryCostEngine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-06 T06 (D-C4, P6-3): approve (post), cancel (draft only) or reverse (posted, only while nothing moved since) an
 * opening valuation. Approval is four-eyes: never the preparer. Lock order: the valuation header, then the cost states
 * (level 11, ascending, inside the engine), then the period check.
 */
class DecideOpeningValuationAction
{
    use AuthorizesValuationAction;

    public function __construct(
        private readonly InventoryCostEngine $costs,
        private readonly AuditLogger $audit,
    ) {}

    public function approve(User $actor, InventoryOpeningValuation $valuation): InventoryOpeningValuation
    {
        $organization = $valuation->organization;
        $this->authorizeValuation($actor, $organization, 'inventory.valuation.approve');

        return DB::transaction(function () use ($actor, $organization, $valuation) {
            $valuation = $this->lockedValuation($valuation);
            if ($valuation->status === InventoryOpeningValuationStatus::Approved) {
                return $valuation; // retried submit
            }
            if ($valuation->status !== InventoryOpeningValuationStatus::Draft) {
                throw ValidationException::withMessages(['valuation' => 'Seul un brouillon peut être approuvé.']);
            }
            if ((int) $valuation->prepared_by_user_id === (int) $actor->getKey()) {
                throw ValidationException::withMessages(['valuation' => 'L’approbation doit être faite par une autre personne que celle qui a préparé la valorisation.']);
            }
            $entries = $this->costs->postOpeningValuation($valuation, $actor);

            $valuation->status = InventoryOpeningValuationStatus::Approved;
            $valuation->effective_date = now()->toDateString();
            $valuation->approved_at = now();
            $valuation->approved_by_user_id = $actor->getKey();
            $valuation->row_version = (int) $valuation->row_version + 1;
            $valuation->save();

            $this->audit->record('inventory_cost.opening_approved', $actor, $organization, auditable: $valuation,
                oldValues: ['status' => InventoryOpeningValuationStatus::Draft->value],
                newValues: ['status' => InventoryOpeningValuationStatus::Approved->value, 'valuation_number' => $valuation->valuation_number,
                    'cut_off_date' => $valuation->cut_off_date->toDateString(), 'effective_date' => $valuation->effective_date->toDateString(),
                    'entries' => $this->summary($entries)]);

            return $valuation->refresh();
        });
    }

    public function cancel(User $actor, InventoryOpeningValuation $valuation): InventoryOpeningValuation
    {
        $organization = $valuation->organization;
        $this->authorizeValuation($actor, $organization, 'inventory.valuation.declare');

        return DB::transaction(function () use ($actor, $organization, $valuation) {
            $valuation = $this->lockedValuation($valuation);
            if ($valuation->status === InventoryOpeningValuationStatus::Cancelled) {
                return $valuation;
            }
            if ($valuation->status !== InventoryOpeningValuationStatus::Draft) {
                throw ValidationException::withMessages(['valuation' => 'Seul un brouillon peut être abandonné ; une valorisation approuvée s’annule par une contre-passation.']);
            }
            $valuation->status = InventoryOpeningValuationStatus::Cancelled;
            $valuation->cancelled_at = now();
            $valuation->cancelled_by_user_id = $actor->getKey();
            $valuation->row_version = (int) $valuation->row_version + 1;
            $valuation->save();
            $this->audit->record('inventory_cost.opening_cancelled', $actor, $organization, auditable: $valuation,
                oldValues: ['status' => InventoryOpeningValuationStatus::Draft->value], newValues: ['status' => InventoryOpeningValuationStatus::Cancelled->value, 'valuation_number' => $valuation->valuation_number]);

            return $valuation->refresh();
        });
    }

    public function reverse(User $actor, InventoryOpeningValuation $valuation, string $reason): InventoryOpeningValuation
    {
        $organization = $valuation->organization;
        $this->authorizeValuation($actor, $organization, 'inventory.valuation.declare');
        $reason = trim(mb_substr($reason, 0, 1000));
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez le motif de la contre-passation.']);
        }

        return DB::transaction(function () use ($actor, $organization, $valuation, $reason) {
            $valuation = $this->lockedValuation($valuation);
            if ($valuation->status === InventoryOpeningValuationStatus::Reversed) {
                return $valuation;
            }
            if ($valuation->status !== InventoryOpeningValuationStatus::Approved) {
                throw ValidationException::withMessages(['valuation' => 'Seule une valorisation approuvée peut être contre-passée.']);
            }
            $entries = $this->costs->reverseOpeningValuation($valuation, $actor);

            $valuation->status = InventoryOpeningValuationStatus::Reversed;
            $valuation->reversed_at = now();
            $valuation->reversed_by_user_id = $actor->getKey();
            $valuation->reversal_reason = $reason;
            $valuation->row_version = (int) $valuation->row_version + 1;
            $valuation->save();

            $this->audit->record('inventory_cost.opening_reversed', $actor, $organization, auditable: $valuation,
                oldValues: ['status' => InventoryOpeningValuationStatus::Approved->value],
                newValues: ['status' => InventoryOpeningValuationStatus::Reversed->value, 'valuation_number' => $valuation->valuation_number,
                    'reason' => $reason, 'entries' => $this->summary($entries)]);

            return $valuation->refresh();
        });
    }

    /** @param list<InventoryValuationEntry> $entries */
    private function summary(array $entries): array
    {
        return array_map(fn (InventoryValuationEntry $entry) => $entry->only(['id', 'product_variant_id', 'valued_quantity_delta', 'unvalued_quantity_delta', 'unit_cost', 'value_delta']), $entries);
    }
}
