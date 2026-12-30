<?php

namespace App\Actions\Inventory\Valuation;

use App\Actions\Inventory\Valuation\Concerns\AuthorizesValuationAction;
use App\Enums\InventoryOpeningValuationStatus;
use App\Models\InventoryOpeningValuation;
use App\Models\InventoryOpeningValuationLine;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\Valuation\OpeningValuationNumberGenerator;
use App\Support\BusinessTime;
use App\Support\Decimal;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * PUR-06 T06 (D-C4): create or update an opening-valuation DRAFT — the declared unit cost (base currency) of unvalued
 * stock at a cut-off date. Nothing is valued until another user approves it. A zero cost needs zero_declared; an unknown
 * cost is left out (never zero). Quantities are checked against the unvalued stock again at approval.
 */
class SaveOpeningValuationDraftAction
{
    use AuthorizesValuationAction;

    public function __construct(
        private readonly OpeningValuationNumberGenerator $numbers,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{cut_off_date: string, reason: string, row_version?: int|string|null,
     *     lines: list<array{product_variant_id: int|string, quantity: mixed, unit_cost: mixed, zero_declared?: mixed, note?: ?string}>}  $data
     */
    public function execute(User $actor, Organization $organization, array $data, ?InventoryOpeningValuation $valuation = null): InventoryOpeningValuation
    {
        $this->authorizeValuation($actor, $organization, 'inventory.valuation.declare');
        abort_if($valuation !== null && (int) $valuation->organization_id !== (int) $organization->getKey(), 404);
        [$cutOff, $reason, $lines] = $this->validated($organization, $data);

        return DB::transaction(function () use ($actor, $organization, $valuation, $cutOff, $reason, $lines, $data) {
            if ($valuation !== null) {
                $valuation = $this->lockedValuation($valuation);
                if ($valuation->status !== InventoryOpeningValuationStatus::Draft) {
                    throw ValidationException::withMessages(['valuation' => 'Seul un brouillon peut être modifié.']);
                }
                if (isset($data['row_version']) && $data['row_version'] !== '' && (int) $data['row_version'] !== (int) $valuation->row_version) {
                    throw ValidationException::withMessages(['valuation' => 'Ce brouillon a été modifié entre-temps : rechargez la page.']);
                }
                $old = ['cut_off_date' => $valuation->cut_off_date->toDateString(), 'reason' => $valuation->reason, 'lines' => $this->snapshot($valuation)];
                InventoryOpeningValuationLine::query()->where('organization_id', $organization->getKey())->where('inventory_opening_valuation_id', $valuation->getKey())->delete();
            } else {
                $valuation = new InventoryOpeningValuation;
                $valuation->organization_id = $organization->getKey();
                $valuation->valuation_number = $this->numbers->next($organization);
                $valuation->status = InventoryOpeningValuationStatus::Draft;
                $valuation->prepared_by_user_id = $actor->getKey();
                $old = null;
            }
            $valuation->cut_off_date = $cutOff;
            $valuation->reason = $reason;
            $valuation->prepared_by_user_id = $actor->getKey(); // the last preparer can never approve
            $valuation->row_version = (int) $valuation->row_version + 1;
            $valuation->save();

            foreach ($lines as $row) {
                $line = new InventoryOpeningValuationLine;
                $line->organization_id = $organization->getKey();
                $line->inventory_opening_valuation_id = $valuation->getKey();
                $line->product_variant_id = $row['product_variant_id'];
                $line->quantity = $row['quantity'];
                $line->unit_cost = $row['unit_cost'];
                $line->zero_declared = $row['zero_declared'];
                $line->note = $row['note'];
                $line->save();
            }

            $this->audit->record($old === null ? 'inventory_cost.opening_declared' : 'inventory_cost.opening_updated', $actor, $organization, auditable: $valuation,
                oldValues: $old ?? [], newValues: ['valuation_number' => $valuation->valuation_number, 'cut_off_date' => $cutOff, 'reason' => $reason, 'lines' => $lines]);

            return $valuation->refresh();
        });
    }

    /** @return array{0: string, 1: string, 2: list<array{product_variant_id: int, quantity: string, unit_cost: string, zero_declared: bool, note: ?string}>} */
    private function validated(Organization $organization, array $data): array
    {
        $cutOff = (string) ($data['cut_off_date'] ?? '');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutOff) || $cutOff > BusinessTime::today($organization)) {
            throw ValidationException::withMessages(['cut_off_date' => 'La date de référence est obligatoire et ne peut pas être dans le futur.']);
        }
        $reason = trim(mb_substr((string) ($data['reason'] ?? ''), 0, 1000));
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez la base de la valorisation (inventaire, factures historiques…).']);
        }
        $rows = array_values((array) ($data['lines'] ?? []));
        if ($rows === []) {
            throw ValidationException::withMessages(['lines' => 'Ajoutez au moins un article.']);
        }
        if (count($rows) > 500) {
            throw ValidationException::withMessages(['lines' => 'Au plus 500 articles par valorisation.']);
        }

        $ids = array_map(fn ($row) => (int) ($row['product_variant_id'] ?? 0), $rows);
        if (count(array_unique($ids)) !== count($ids)) {
            throw ValidationException::withMessages(['lines' => 'Un article ne peut figurer qu’une fois.']);
        }
        $known = ProductVariant::query()->where('organization_id', $organization->getKey())->whereKey($ids)->pluck('id')->map(fn ($id) => (int) $id)->all();

        $lines = [];
        foreach ($rows as $index => $row) {
            $id = (int) ($row['product_variant_id'] ?? 0);
            if (! in_array($id, $known, true)) {
                throw ValidationException::withMessages(["lines.{$index}.product_variant_id" => 'Article inconnu.']);
            }
            $quantity = InventoryQuantity::positive((string) ($row['quantity'] ?? ''), "lines.{$index}.quantity");
            $rawCost = trim((string) ($row['unit_cost'] ?? ''));
            if ($rawCost === '') {
                throw ValidationException::withMessages(["lines.{$index}.unit_cost" => 'Le coût unitaire est obligatoire (un coût inconnu ne se déclare pas).']);
            }
            $unitCost = Decimal::nonNegative($rawCost, "lines.{$index}.unit_cost");
            $zero = filter_var($row['zero_declared'] ?? false, FILTER_VALIDATE_BOOLEAN);
            if (Decimal::compare($unitCost, '0') === 0 && ! $zero) {
                throw ValidationException::withMessages(["lines.{$index}.unit_cost" => 'Un coût nul doit être confirmé par la case « coût nul déclaré ».']);
            }
            if (Decimal::compare($unitCost, '0') !== 0 && $zero) {
                throw ValidationException::withMessages(["lines.{$index}.zero_declared" => '« Coût nul déclaré » ne s’applique qu’à un coût de 0.']);
            }
            $note = trim(mb_substr((string) ($row['note'] ?? ''), 0, 1000));
            $lines[] = ['product_variant_id' => $id, 'quantity' => $quantity, 'unit_cost' => $unitCost, 'zero_declared' => $zero, 'note' => $note === '' ? null : $note];
        }

        return [$cutOff, $reason, $lines];
    }

    private function snapshot(InventoryOpeningValuation $valuation): array
    {
        return $valuation->lines()->get()->map(fn (InventoryOpeningValuationLine $line) => [
            'product_variant_id' => (int) $line->product_variant_id, 'quantity' => (string) $line->quantity,
            'unit_cost' => (string) $line->unit_cost, 'zero_declared' => (bool) $line->zero_declared,
        ])->all();
    }
}
