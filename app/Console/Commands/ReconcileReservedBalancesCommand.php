<?php

namespace App\Console\Commands;

use App\Actions\Inventory\ReconcileReservedBalanceAction;
use App\Enums\InventoryReservationStatus;
use App\Models\InventoryBalance;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Compare reserved balances with their active reservations. Preview by default;
 * `--apply` corrects the stranded difference through the audited action (see it
 * for what is refused). Never run automatically or scheduled.
 */
class ReconcileReservedBalancesCommand extends Command
{
    protected $signature = 'inventory:reconcile-reserved-balances
        {--organization= : Organization id (required)}
        {--warehouse= : Only this warehouse id}
        {--balance=* : Only these inventory balance ids (repeatable)}
        {--actor= : E-mail of the member performing the correction (required with --apply, recorded in the audit log)}
        {--reason= : Why, including the physical count reference (required with --apply)}
        {--apply : Commit the correction (default: preview only)}';

    protected $description = 'Preview / correct reserved stock balances that exceed their active reservations (audited, never changes on hand)';

    public function handle(ReconcileReservedBalanceAction $action): int
    {
        $organization = Organization::query()->find($this->id($this->option('organization')));
        if (! $organization) {
            $this->error('--organization (an existing organization id) is required.');

            return self::INVALID;
        }
        $warehouseId = null;
        if ($this->option('warehouse') !== null) {
            $warehouseId = $this->id($this->option('warehouse'));
            if (! $organization->warehouses()->whereKey($warehouseId)->exists()) {
                $this->error('Warehouse not found in this organization.');

                return self::INVALID;
            }
        }
        $balanceIds = array_values(array_unique(array_map(fn ($value) => $this->id($value), (array) $this->option('balance'))));

        $actor = null;
        $reason = trim((string) $this->option('reason'));
        if ($this->option('apply')) {
            $actor = User::query()->where('email', (string) $this->option('actor'))->first();
            if (! $actor || $reason === '') {
                $this->error('--apply requires --actor (an existing user e-mail) and a non-empty --reason.');

                return self::INVALID;
            }
            try {
                $action->authorize($actor, $organization);
            } catch (HttpException) {
                $this->error('Refused: this actor needs inventory.integrity.apply, with this organization active.');

                return self::FAILURE;
            }
        }

        $balances = InventoryBalance::query()->where('organization_id', $organization->getKey())
            ->when($warehouseId !== null, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->when($balanceIds !== [], fn ($query) => $query->whereIn('id', $balanceIds))
            ->with(['warehouse:id,name', 'productVariant:id,sku'])
            ->orderBy('id')->get();
        $missing = array_diff($balanceIds, $balances->modelKeys());
        if ($missing !== []) {
            $this->error('Balance(s) not found in this organization'.($warehouseId !== null ? ' and warehouse' : '').': '.implode(', ', $missing).'. Nothing was changed.');

            return self::INVALID;
        }

        $found = $balances->map(fn (InventoryBalance $balance) => [$balance, $action->assess($balance)])
            ->filter(fn (array $pair) => $pair[1]['discrepancy'])->values();
        $withoutBalance = $balanceIds === [] ? $this->holdsWithoutBalance($organization, $warehouseId) : collect();

        $this->line("Organization {$organization->getKey()}: {$balances->count()} balance(s) checked, {$found->count()} discrepancy(ies).");
        if ($found->isNotEmpty()) {
            $this->table(
                ['Balance', 'Warehouse', 'Variant', 'SKU', 'On hand', 'Reserved', 'Active holds', 'Expected', 'Verdict'],
                $found->map(fn (array $pair) => [
                    $pair[0]->getKey(), "{$pair[0]->warehouse_id} {$pair[0]->warehouse?->name}", $pair[0]->product_variant_id,
                    $pair[0]->productVariant?->sku, $pair[0]->on_hand, $pair[0]->reserved, $pair[1]['active_count'], $pair[1]['expected'],
                    $pair[1]['blockers'] === [] ? 'correctable' : 'REFUSED',
                ])->all(),
            );
            foreach ($found as [$balance, $assessment]) {
                if ($assessment['blockers'] !== []) {
                    $this->warn("Balance {$balance->getKey()} refused: ".$action->describe($assessment['blockers']));
                }
            }
        }
        foreach ($withoutBalance as $hold) {
            $this->warn("REFUSED: active reservation(s) of warehouse {$hold->warehouse_id}, variant {$hold->product_variant_id} have no balance row. Investigate.");
        }

        if (! $this->option('apply')) {
            $this->comment('PREVIEW (nothing saved). Count the physical stock, then re-run with --actor, --reason="..." and --apply.');

            return self::SUCCESS;
        }

        return $this->apply($action, $actor, $organization, $found, $reason, $withoutBalance->isNotEmpty());
    }

    private function apply(ReconcileReservedBalanceAction $action, User $actor, Organization $organization, Collection $found, string $reason, bool $unresolved): int
    {
        $corrected = 0;
        $refused = $unresolved ? 1 : 0;
        foreach ($found as [$balance]) {
            try {
                $result = $action->execute($actor, $organization, $balance->getKey(), $reason);
            } catch (ValidationException $exception) {
                $refused++;
                $this->error("Balance {$balance->getKey()} NOT changed. ".collect($exception->errors())->flatten()->implode(' '));

                continue;
            }
            if ($result === null) {
                $this->line("Balance {$balance->getKey()}: already consistent, nothing changed.");

                continue;
            }
            $corrected++;
            $after = $balance->fresh();
            $this->info("APPLIED balance {$after->getKey()}: reserved {$result['before']} -> {$result['after']}; on hand {$after->on_hand}, available {$after->available}.");
        }
        $this->line("Corrected: {$corrected}. Refused: {$refused}.");

        return $refused === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function holdsWithoutBalance(Organization $organization, ?int $warehouseId): Collection
    {
        $reservations = InventoryReservation::environmentTable();
        $balances = InventoryBalance::environmentTable();

        return InventoryReservation::query()->from("{$reservations} as r")
            ->leftJoin("{$balances} as b", fn ($join) => $join->on('b.organization_id', '=', 'r.organization_id')
                ->on('b.warehouse_id', '=', 'r.warehouse_id')->on('b.product_variant_id', '=', 'r.product_variant_id'))
            ->where('r.organization_id', $organization->getKey())
            ->when($warehouseId !== null, fn ($query) => $query->where('r.warehouse_id', $warehouseId))
            ->where('r.status', InventoryReservationStatus::Active->value)
            ->whereNull('b.id')
            ->select('r.warehouse_id', 'r.product_variant_id')->distinct()->toBase()->get();
    }

    /** A strictly positive integer id, or 0 (matches nothing). */
    private function id(mixed $value): int
    {
        return ctype_digit((string) $value) ? (int) $value : 0;
    }
}
