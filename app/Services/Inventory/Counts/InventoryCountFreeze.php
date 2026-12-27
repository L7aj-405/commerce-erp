<?php

namespace App\Services\Inventory\Counts;

use App\Models\InventoryBalance;
use App\Models\InventoryCountSession;
use Closure;
use Illuminate\Validation\ValidationException;

/**
 * INV-01 C1-2 / §2.2: frozen-mode guard. InventoryBalanceLocker::lock() calls assertWritable() on every balance it has just
 * locked FOR UPDATE, so the marker is a current read: a writer either committed before the freeze (and is part of the
 * snapshot) or sees the marker and is refused. Only the freezing session's own operations, run inside within(), pass.
 */
class InventoryCountFreeze
{
    private ?int $allowedSessionId = null;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function within(int $sessionId, Closure $callback): mixed
    {
        $previous = $this->allowedSessionId;
        $this->allowedSessionId = $sessionId;
        try {
            return $callback();
        } finally {
            $this->allowedSessionId = $previous;
        }
    }

    public function assertWritable(InventoryBalance $balance): void
    {
        $sessionId = $balance->getAttribute('count_freeze_session_id');
        if ($sessionId === null || (int) $sessionId === $this->allowedSessionId) {
            return;
        }
        $number = InventoryCountSession::query()->withoutGlobalScopes()->where('organization_id', $balance->organization_id)->whereKey((int) $sessionId)->value('session_number');

        throw ValidationException::withMessages(['quantity' => sprintf(
            'Stock gelé par l’inventaire physique %s en cours dans cet entrepôt : aucune opération n’est possible sur cet article avant sa comptabilisation ou son annulation.',
            $number ?? '#'.$sessionId,
        )]);
    }
}
