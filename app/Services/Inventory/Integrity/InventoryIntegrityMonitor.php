<?php

namespace App\Services\Inventory\Integrity;

use App\Enums\NotificationCategory;
use App\Enums\NotificationSeverity;
use App\Models\Organization;
use App\Models\SystemHealthHeartbeat;
use App\Services\Notifications\NotificationPublisher;

/**
 * Records the outcome of a diagnostic scan, per organization, and notifies the
 * authorized members of a scheduled scan that found anomalies. It never repairs.
 */
class InventoryIntegrityMonitor
{
    public const FREQUENCIES = ['daily', 'weekly'];

    public const URL = '/settings/maintenance/inventory-integrity';

    public function __construct(
        private readonly InventoryIntegrityScanner $scanner,
        private readonly NotificationPublisher $notifications,
    ) {}

    /** @return array{enabled: bool, frequency: string} */
    public function schedule(Organization $organization): array
    {
        $settings = (array) data_get($organization->settings, 'inventory_integrity', []);
        $frequency = (string) ($settings['frequency'] ?? 'daily');

        return [
            'enabled' => (bool) ($settings['enabled'] ?? true),
            'frequency' => in_array($frequency, self::FREQUENCIES, true) ? $frequency : 'daily',
        ];
    }

    /** @return array<string, mixed>|null the last recorded scan */
    public function lastScan(Organization $organization): ?array
    {
        return SystemHealthHeartbeat::query()->find($this->key($organization))?->metadata;
    }

    public function isDue(Organization $organization): bool
    {
        $schedule = $this->schedule($organization);
        if (! $schedule['enabled']) {
            return false;
        }
        $previous = $this->lastScan($organization)['scheduled_at'] ?? null;
        // An hour of slack, so a run starting slightly early is not skipped.
        $interval = ($schedule['frequency'] === 'weekly' ? 7 * 24 : 24) - 1;

        return $previous === null || now()->subHours($interval)->greaterThanOrEqualTo($previous);
    }

    /** @return array<string, mixed> the recorded summary */
    public function run(Organization $organization, bool $scheduled): array
    {
        $anomalies = $this->scanner->scan((int) $organization->getKey());
        $previous = $this->lastScan($organization) ?? [];
        $fingerprint = hash('sha256', $anomalies->pluck('key')->sort()->implode('|'));
        $sequence = (int) ($previous['sequence'] ?? 0) + (($previous['fingerprint'] ?? null) === $fingerprint ? 0 : 1);

        $summary = [
            'scanned_at' => now()->toIso8601String(),
            'scheduled_at' => $scheduled ? now()->toIso8601String() : ($previous['scheduled_at'] ?? null),
            'trigger' => $scheduled ? 'scheduled' : 'manual',
            'total' => $anomalies->count(),
            'repairable' => $anomalies->whereNotNull('repair')->count(),
            'by_type' => $anomalies->countBy('type')->all(),
            'fingerprint' => $fingerprint,
            'sequence' => $sequence,
        ];
        SystemHealthHeartbeat::beat($this->key($organization), $summary);

        if ($scheduled && $anomalies->isNotEmpty()) {
            // The same set of anomalies keeps the same sequence, so each person is told once.
            $this->notifications->publish(
                $organization,
                $this->notifications->recipientsWithPermission($organization, 'inventory.integrity.view'),
                NotificationCategory::Inventory,
                NotificationSeverity::Warning,
                __('inventory_integrity.notification_title'),
                __('inventory_integrity.notification_message', ['total' => $summary['total'], 'repairable' => $summary['repairable']]),
                self::URL,
                'inventory_integrity',
                $organization->getKey(),
                'anomalies.'.$sequence,
                ['total' => $summary['total'], 'repairable' => $summary['repairable']],
            );
        }

        return $summary;
    }

    private function key(Organization $organization): string
    {
        return 'inventory-integrity:org:'.$organization->getKey();
    }
}
