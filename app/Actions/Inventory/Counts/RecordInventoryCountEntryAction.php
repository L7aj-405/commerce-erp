<?php

namespace App\Actions\Inventory\Counts;

use App\Actions\Inventory\Counts\Concerns\ManagesInventoryCount;
use App\Enums\InventoryCountLineStatus;
use App\Enums\InventoryCountMode;
use App\Enums\InventoryCountStatus;
use App\Models\InventoryBalance;
use App\Models\InventoryCountEntry;
use App\Models\InventoryCountLine;
use App\Models\InventoryCountSession;
use App\Models\Organization;
use App\Models\ProductVariant;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Inventory\Counts\InventoryCountFreeze;
use App\Services\Inventory\Counts\InventoryCountQuantities;
use App\Services\InventoryBalanceLocker;
use App\Services\Sandbox\SandboxContext;
use App\Support\InventoryQuantity;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * INV-01 step 5 (C1-4, C1-5): append a physical count, void one's own count, or add a variant found on the shelf.
 *
 * Lock order: balance of the line (9) → session (12) → line. The entry captures on_hand and the in-transit quantity under
 * the balance lock: the line's expected quantity is the capture of its last non-voided entry of the round, so cut-off
 * counts never replay movements and never race with them.
 */
class RecordInventoryCountEntryAction
{
    use ManagesInventoryCount;

    public function __construct(
        private readonly InventoryBalanceLocker $balances,
        private readonly InventoryCountQuantities $quantities,
        private readonly InventoryCountFreeze $freeze,
        private readonly AuditLogger $audit,
    ) {}

    public function record(User $actor, InventoryCountLine $line, int|float|string $quantity, ?string $note = null): InventoryCountEntry
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);

        [$organization, $session] = $this->context($actor, $line);
        try {
            $quantity = InventoryQuantity::normalize($quantity);
        } catch (ValidationException) {
            throw ValidationException::withMessages(['quantity' => 'Quantité comptée invalide.']);
        }
        if (InventoryQuantity::compare($quantity, InventoryQuantity::ZERO) < 0) {
            throw ValidationException::withMessages(['quantity' => 'La quantité comptée ne peut pas être négative.']);
        }
        $note = mb_substr(trim((string) $note), 0, 500) ?: null;

        return DB::transaction(function () use ($actor, $organization, $session, $line, $quantity, $note) {
            [$balance, $session, $line] = $this->lockLine($organization, $session, $line);
            $entry = new InventoryCountEntry;
            $entry->organization_id = $organization->getKey();
            $entry->inventory_count_line_id = $line->getKey();
            $entry->round = $line->round;
            $entry->quantity = $quantity;
            $entry->on_hand_at_entry = InventoryQuantity::normalize($balance->on_hand);
            // Plain read on purpose: a locking read of transfer requests here (after the balance lock) could deadlock with
            // shipping, which locks the request first. Residual window: a shipment committed while this entry waited for
            // the balance may be missed; it is visible on the line and a recount resolves it (frozen mode blocks shipping).
            $entry->in_transit_at_entry = $this->quantities->inTransitOut((int) $organization->getKey(), (int) $session->warehouse_id, [(int) $line->product_variant_id])[(int) $line->product_variant_id] ?? InventoryQuantity::ZERO;
            $entry->note = $note;
            $entry->counted_by_user_id = $actor->getKey();
            $entry->save();
            $this->refresh($line);
            $this->audit->record('inventory_count.entry_recorded', $actor, $organization, auditable: $session, newValues: [
                'line_id' => $line->getKey(), 'product_variant_id' => $line->product_variant_id, 'round' => $line->round,
                'quantity' => $quantity, 'entry_id' => $entry->getKey(),
            ]);

            return $entry;
        });
    }

    /** A counter voids one of their own entries of the current round (a void row; the entry itself never changes). */
    public function void(User $actor, InventoryCountEntry $entry, string $reason): InventoryCountEntry
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);

        $entry->loadMissing('line');
        $line = $entry->line;
        [$organization, $session] = $this->context($actor, $line);
        $reason = mb_substr(trim($reason), 0, 500);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['reason' => 'Indiquez pourquoi ce comptage est annulé.']);
        }

        return DB::transaction(function () use ($actor, $organization, $session, $line, $entry, $reason) {
            [, $session, $line] = $this->lockLine($organization, $session, $line);
            $original = InventoryCountEntry::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->whereKey($entry->getKey())->lockForUpdate()->firstOrFail();
            if ((int) $original->counted_by_user_id !== (int) $actor->getKey()) {
                throw ValidationException::withMessages(['entry' => 'Seul l’auteur d’un comptage peut l’annuler.']);
            }
            if ($original->voids_entry_id !== null || (int) $original->round !== (int) $line->round) {
                throw ValidationException::withMessages(['entry' => 'Ce comptage ne peut plus être annulé.']);
            }
            if (InventoryCountEntry::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->where('voids_entry_id', $original->getKey())->exists()) {
                throw ValidationException::withMessages(['entry' => 'Ce comptage est déjà annulé.']);
            }
            $void = new InventoryCountEntry;
            $void->organization_id = $organization->getKey();
            $void->inventory_count_line_id = $line->getKey();
            $void->round = $line->round;
            $void->quantity = InventoryQuantity::ZERO;
            $void->on_hand_at_entry = $original->on_hand_at_entry;
            $void->in_transit_at_entry = $original->in_transit_at_entry;
            $void->voids_entry_id = $original->getKey();
            $void->note = $reason;
            $void->counted_by_user_id = $actor->getKey();
            $void->save();
            $this->refresh($line);
            $this->audit->record('inventory_count.entry_voided', $actor, $organization, auditable: $session, newValues: [
                'line_id' => $line->getKey(), 'entry_id' => $original->getKey(), 'reason' => $reason,
            ]);

            return $void;
        });
    }

    /** A variant found on the shelf that is not in the session: new line with a snapshot taken now (C1-5). */
    public function addFoundVariant(User $actor, InventoryCountSession $session, int $variantId): InventoryCountLine
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);

        $session->loadMissing(['organization', 'warehouse']);
        $organization = $session->organization;
        $this->authorizeCount($actor, $organization, 'inventory.counts.count');
        $variant = ProductVariant::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->whereKey($variantId)->first();
        if ($variant === null) {
            throw ValidationException::withMessages(['product_variant_id' => 'Article introuvable.']);
        }

        return DB::transaction(function () use ($actor, $organization, $session, $variant) {
            $balance = $this->freeze->within((int) $session->getKey(), fn () => $this->balances->lock($organization, $session->warehouse, $variant));
            $session = $this->lockSession($organization, (int) $session->getKey());
            $this->assertStatus($session, [InventoryCountStatus::Counting], 'Le comptage de cet inventaire n’est pas ouvert.');
            $existing = InventoryCountLine::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->where('inventory_count_session_id', $session->getKey())->where('product_variant_id', $variant->getKey())->first();
            if ($existing !== null) {
                return $existing;
            }
            if ($session->mode === InventoryCountMode::Frozen) {
                if ($balance->count_freeze_session_id !== null && (int) $balance->count_freeze_session_id !== (int) $session->getKey()) {
                    throw ValidationException::withMessages(['product_variant_id' => 'Cet article est gelé par un autre inventaire.']);
                }
                DB::table('inventory_balances')->where('organization_id', $organization->getKey())->where('id', $balance->getKey())->update(['count_freeze_session_id' => $session->getKey()]);
            }
            $orgId = (int) $organization->getKey();
            $variantId = (int) $variant->getKey();
            $line = new InventoryCountLine;
            $line->organization_id = $orgId;
            $line->inventory_count_session_id = $session->getKey();
            $line->product_variant_id = $variantId;
            $line->round = 1;
            $line->status = InventoryCountLineStatus::Pending;
            $line->added_during_count = true;
            $line->snapshot_on_hand = InventoryQuantity::normalize($balance->on_hand);
            $line->snapshot_reserved = InventoryQuantity::normalize($balance->reserved);
            $line->snapshot_in_transit = $this->quantities->inTransitOut($orgId, (int) $session->warehouse_id, [$variantId])[$variantId] ?? InventoryQuantity::ZERO;
            $line->snapshot_quarantine = $this->quantities->quarantine($orgId, (int) $session->warehouse_id, [$variantId])[$variantId] ?? InventoryQuantity::ZERO;
            $line->snapshot_average_cost = $this->quantities->averages($orgId, [$variantId])[$variantId] ?? null;
            $line->save();
            $session->line_count = (int) $session->line_count + 1;
            $session->row_version = (int) $session->row_version + 1;
            $session->save();
            $this->audit->record('inventory_count.line_added', $actor, $organization, auditable: $session, newValues: ['product_variant_id' => $variantId, 'line_id' => $line->getKey()]);

            return $line;
        });
    }

    /** @return array{0: Organization, 1: InventoryCountSession} */
    private function context(User $actor, InventoryCountLine $line): array
    {
        $line->loadMissing(['session.organization', 'session.warehouse', 'productVariant']);
        $session = $line->session;
        $this->authorizeCount($actor, $session->organization, 'inventory.counts.count');

        return [$session->organization, $session];
    }

    /** @return array{0: InventoryBalance, 1: InventoryCountSession, 2: InventoryCountLine} */
    private function lockLine(Organization $organization, InventoryCountSession $session, InventoryCountLine $line): array
    {
        $balance = $this->freeze->within((int) $session->getKey(), fn () => $this->balances->lock($organization, $session->warehouse, $line->productVariant));
        $session = $this->lockSession($organization, (int) $session->getKey());
        $this->assertStatus($session, [InventoryCountStatus::Counting], 'Le comptage de cet inventaire n’est pas ouvert.');
        $line = InventoryCountLine::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())
            ->where('inventory_count_session_id', $session->getKey())->whereKey($line->getKey())->lockForUpdate()->firstOrFail();
        if (! in_array($line->status, [InventoryCountLineStatus::Pending, InventoryCountLineStatus::Counted, InventoryCountLineStatus::RecountRequested], true)) {
            throw ValidationException::withMessages(['line' => 'Cette ligne n’est plus ouverte au comptage.']);
        }

        return [$balance, $session, $line];
    }

    /** Counted = Σ non-voided entries of the round; expected = capture of the last of them (C1-4). */
    private function refresh(InventoryCountLine $line): void
    {
        // Locking (current) read: the transaction's snapshot may predate the line lock wait (REPEATABLE READ), and a plain
        // read would then miss another counter's committed entry (lost update).
        $entries = InventoryCountEntry::query()->withoutGlobalScopes()->where('organization_id', $line->organization_id)->where('inventory_count_line_id', $line->getKey())->where('round', $line->round)->orderBy('id')->lockForUpdate()->get();
        $voided = $entries->whereNotNull('voids_entry_id')->pluck('voids_entry_id')->map(fn ($id) => (int) $id)->all();
        $live = $entries->whereNull('voids_entry_id')->reject(fn (InventoryCountEntry $entry) => in_array((int) $entry->getKey(), $voided, true))->values();
        if ($live->isEmpty()) {
            $line->counted_quantity = null;
            $line->expected_quantity = null;
            $line->status = $line->round > 1 ? InventoryCountLineStatus::RecountRequested : InventoryCountLineStatus::Pending;
        } else {
            $last = $live->last();
            $line->counted_quantity = $live->reduce(fn (string $carry, InventoryCountEntry $entry) => InventoryQuantity::add($carry, $entry->quantity), InventoryQuantity::ZERO);
            $line->expected_quantity = InventoryQuantity::subtract($last->on_hand_at_entry, $last->in_transit_at_entry);
            $line->status = InventoryCountLineStatus::Counted;
        }
        $line->variance_quantity = null;
        $line->variance_value = null;
        $line->variance_unit_cost = null;
        $line->row_version = (int) $line->row_version + 1;
        $line->save();
    }
}
