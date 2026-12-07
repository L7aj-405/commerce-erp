<?php

namespace App\Actions\Settings;

use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Finance\Experience\FinanceExperienceResolver;
use App\Services\Finance\Experience\FinanceFeatureRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * UX-R12: saves the Finance feature level. Writes only the two experience columns, under a row lock, audited.
 *
 * Switching behavior: a predefined profile leaves the saved personalised choice untouched, so « Personnalisé » restores
 * it later; saving « Personnalisé » replaces it with the submitted base and differences.
 */
class UpdateFinanceExperienceAction
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly FinanceExperienceResolver $resolver,
    ) {}

    /** @param list<string>|null $features the complete visible set, for a personalised choice */
    public function execute(User $actor, Organization $organization, string $profile, ?string $base, ?array $features, ?string $revision): Organization
    {
        if (! in_array($profile, FinanceFeatureRegistry::PROFILES, true)) {
            $this->fail('profile', 'Niveau de fonctionnalités inconnu.');
        }
        $config = $profile === FinanceFeatureRegistry::CUSTOM ? $this->customConfig($base, $features) : null;

        return DB::transaction(function () use ($actor, $organization, $profile, $config, $revision) {
            $locked = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            if ($revision !== null && $revision !== $this->resolver->revision($locked)) {
                $this->fail('revision', 'La configuration a été modifiée entre-temps. Rechargez la page avant d’enregistrer.');
            }

            $old = $this->snapshot($locked);
            $locked->finance_experience_profile = $profile;
            if ($config !== null) {
                $locked->finance_experience_config = $config;
            }
            if (! $locked->isDirty(['finance_experience_profile', 'finance_experience_config'])) {
                return $locked;
            }
            $locked->save();
            $this->audit->record('organization.settings_changed', $actor, $locked, auditable: $locked, oldValues: ['finance_experience' => $old], newValues: ['finance_experience' => $this->snapshot($locked)]);

            return $locked;
        });
    }

    /** @return array{base: string, overrides: array<string, bool>} */
    private function customConfig(?string $base, ?array $features): array
    {
        if (! in_array($base, FinanceFeatureRegistry::PRESETS, true)) {
            $this->fail('base', 'Choisissez le niveau de départ de la personnalisation.');
        }
        if ($features === null) {
            $this->fail('features', 'La sélection des fonctionnalités est manquante.');
        }
        foreach ($features as $id) {
            if (! is_string($id) || ! FinanceFeatureRegistry::has($id)) {
                $this->fail('features', 'Fonctionnalité inconnue.');
            }
        }
        $selected = array_values(array_unique([...$features, ...array_filter(FinanceFeatureRegistry::ids(), FinanceFeatureRegistry::isLocked(...))]));
        foreach ($selected as $id) {
            $missing = array_diff(FinanceFeatureRegistry::requirements($id), $selected);
            if ($missing !== []) {
                $this->fail('features', "La fonctionnalité {$id} nécessite : ".implode(', ', $missing).'.');
            }
        }

        $preset = FinanceFeatureRegistry::preset($base);
        $overrides = [];
        foreach (array_diff($selected, $preset) as $id) {
            $overrides[$id] = true;
        }
        foreach (array_diff($preset, $selected) as $id) {
            $overrides[$id] = false;
        }
        ksort($overrides);

        return ['base' => $base, 'overrides' => $overrides];
    }

    private function snapshot(Organization $organization): array
    {
        return ['profile' => $this->resolver->profile($organization), 'config' => $this->resolver->customConfig($organization)];
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
