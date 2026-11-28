<?php

namespace App\Console\Commands;

use App\Actions\Inventory\ReleaseOrphanReservationAction;
use App\Models\InventoryBalance;
use App\Models\InventoryReservation;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

/**
 * Explicit recovery of ONE orphan reservation found by the read-only
 * diagnostics. Preview by default; `--apply` releases it through the audited
 * ledger. See ReleaseOrphanReservationAction for what is refused. Never run
 * automatically.
 */
class ReleaseOrphanReservationCommand extends Command
{
    protected $signature = 'inventory:release-orphan-reservation
        {reservation : Reservation id}
        {--organization= : Organization id (required)}
        {--actor= : E-mail of the member performing the recovery (required, recorded in the audit log)}
        {--reason= : Why, including the physical count reference (required with --apply)}
        {--apply : Commit the release (default: preview only)}';

    protected $description = 'Preview / release one proven orphan stock reservation (explicit, audited, never changes on hand)';

    public function handle(ReleaseOrphanReservationAction $action): int
    {
        $organization = Organization::query()->find((int) $this->option('organization'));
        $actor = User::query()->where('email', (string) $this->option('actor'))->first();
        if (! $organization || ! $actor) {
            $this->error('--organization and --actor (an existing user e-mail) are required.');

            return self::INVALID;
        }
        $reservation = InventoryReservation::query()->where('organization_id', $organization->getKey())
            ->whereKey((int) $this->argument('reservation'))->first();
        if (! $reservation) {
            $this->error('Reservation not found in this organization.');

            return self::FAILURE;
        }

        $this->table(['Reservation', 'Status', 'Warehouse', 'Variant', 'Quantity', 'Reference', 'Reference id'], [[
            $reservation->getKey(), $reservation->status->value, $reservation->warehouse_id, $reservation->product_variant_id,
            $reservation->quantity, class_basename((string) $reservation->reference_type), $reservation->reference_id,
        ]]);
        $this->balanceLine('Balance now', $reservation);

        $blockers = $action->blockers($reservation);
        if ($blockers !== []) {
            $this->error('Refused, not a proven orphan: '.implode('; ', $blockers).'.');

            return self::FAILURE;
        }
        if (! $this->option('apply')) {
            $this->comment('PREVIEW (nothing saved): proven orphan. Count the physical stock, then re-run with --reason="..." --apply.');

            return self::SUCCESS;
        }

        try {
            $released = $action->execute($actor, $organization, $reservation, (string) $this->option('reason'));
        } catch (ValidationException $exception) {
            $this->error('Refused: '.collect($exception->errors())->flatten()->implode(' '));

            return self::FAILURE;
        }
        $this->info("APPLIED: reservation {$released->getKey()} released.");
        $this->balanceLine('Balance after', $released);

        return self::SUCCESS;
    }

    private function balanceLine(string $label, InventoryReservation $reservation): void
    {
        $balance = InventoryBalance::query()->where('organization_id', $reservation->organization_id)
            ->where('warehouse_id', $reservation->warehouse_id)->where('product_variant_id', $reservation->product_variant_id)->first();
        $this->line("{$label}: on hand ".($balance?->on_hand ?? '-').', reserved '.($balance?->reserved ?? '-').', available '.($balance?->available ?? '-'));
    }
}
