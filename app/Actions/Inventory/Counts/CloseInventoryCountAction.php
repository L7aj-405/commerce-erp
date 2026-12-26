<?php

namespace App\Actions\Inventory\Counts;

use App\Actions\Inventory\Counts\Concerns\ManagesInventoryCount;
use App\Enums\InventoryCountStatus;
use App\Models\InventoryCountSession;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\DocumentPdfService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * INV-01 step 9 (C1-10): posted → closed. Renders the final count report, stores it on the private documents disk with its
 * SHA-256 and makes the session read-only. Lock order: session (12) only.
 */
class CloseInventoryCountAction
{
    use ManagesInventoryCount;

    public function __construct(private readonly DocumentPdfService $documents, private readonly AuditLogger $audit) {}

    public static function disk(): string
    {
        return (string) config('documents.archive_disk', 'local');
    }

    public function execute(User $actor, InventoryCountSession $session, ?int $rowVersion = null): InventoryCountSession
    {
        $session->loadMissing('organization');
        $organization = $session->organization;
        $this->authorizeCount($actor, $organization, 'inventory.counts.manage');
        $stored = null;

        try {
            return DB::transaction(function () use ($actor, $organization, $session, $rowVersion, &$stored) {
                $session = $this->lockSession($organization, (int) $session->getKey());
                $this->assertStatus($session, [InventoryCountStatus::Posted], 'Seul un inventaire comptabilisé peut être clôturé.');
                $this->assertVersion($session, $rowVersion);
                $session->status = InventoryCountStatus::Closed;
                $session->closed_at = now();
                $session->closed_by_user_id = $actor->getKey();
                $session->row_version = (int) $session->row_version + 1;
                // Rendered from the in-memory closed state so the report names who closed it.
                $pdf = $this->documents->inventoryCountFinalReport($session);
                $path = sprintf('inventory-counts/%d/%s.pdf', $organization->getKey(), $session->session_number);
                if (! Storage::disk(self::disk())->put($path, $pdf['bytes'])) {
                    throw new RuntimeException('Unable to store the inventory count report.');
                }
                $stored = $path;
                $session->archive_path = $path;
                $session->archive_sha256 = hash('sha256', $pdf['bytes']);
                $session->save();
                $this->audit->record('inventory_count.closed', $actor, $organization, auditable: $session, newValues: [
                    'session_number' => $session->session_number, 'archive_sha256' => $session->archive_sha256,
                ]);

                return $session;
            });
        } catch (Throwable $e) {
            if ($stored !== null) {
                Storage::disk(self::disk())->delete($stored);
            }

            throw $e;
        }
    }
}
