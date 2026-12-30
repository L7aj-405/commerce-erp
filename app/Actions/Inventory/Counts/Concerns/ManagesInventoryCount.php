<?php

namespace App\Actions\Inventory\Counts\Concerns;

use App\Enums\InventoryCountStatus;
use App\Models\InventoryCountSession;
use App\Models\Organization;
use App\Models\User;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Validation\ValidationException;

/** INV-01: shared authorisation and session locking (level 12) of the count actions. Live only (C1-11). */
trait ManagesInventoryCount
{
    private function authorizeCount(User $actor, Organization $organization, string $permission): void
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        abort_unless(
            (int) $actor->active_organization_id === (int) $organization->getKey()
            && $organization->status === 'active'
            && $actor->hasPermission($organization, $permission),
            403
        );
    }

    /** Lock the session row (level 12) and re-read it; call after any balance (9) and cost-state (11) lock. */
    private function lockSession(Organization $organization, int $sessionId): InventoryCountSession
    {
        return InventoryCountSession::query()->withoutGlobalScopes()
            ->where('organization_id', $organization->getKey())->whereKey($sessionId)->lockForUpdate()->firstOrFail();
    }

    /** @param  list<InventoryCountStatus>  $allowed */
    private function assertStatus(InventoryCountSession $session, array $allowed, string $message): void
    {
        if (! in_array($session->status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => $message]);
        }
    }

    private function assertVersion(InventoryCountSession $session, ?int $rowVersion): void
    {
        if ($rowVersion !== null && (int) $session->row_version !== $rowVersion) {
            throw ValidationException::withMessages(['row_version' => 'L’inventaire a été modifié par un autre utilisateur. Rechargez la page.']);
        }
    }
}
