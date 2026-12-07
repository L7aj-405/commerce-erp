<?php

namespace App\Services\Finance\Experience;

use App\Models\Organization;

/**
 * UX-R12: organization row -> visible feature ids. No query, no side effect.
 *
 * NULL or an unrecognised profile shows everything: nothing here protects data, so failing open is the safe side.
 * A custom choice is stored as a base preset plus overrides, so a feature added later follows its base.
 */
final class FinanceExperienceResolver
{
    /** The stored profile, or null when not configured. */
    public function profile(Organization $organization): ?string
    {
        $stored = $organization->getAttribute('finance_experience_profile');

        return in_array($stored, FinanceFeatureRegistry::PROFILES, true) ? $stored : null;
    }

    /** @return list<string> */
    public function enabled(Organization $organization): array
    {
        $profile = $this->profile($organization);

        return match (true) {
            $profile === null => FinanceFeatureRegistry::ids(),
            $profile === FinanceFeatureRegistry::CUSTOM => $this->custom($this->customConfig($organization)),
            default => FinanceFeatureRegistry::preset($profile),
        };
    }

    /** The three-workspace layout: the daily-management level, or a personalised choice started from it. */
    public function simplified(Organization $organization): bool
    {
        return match ($this->profile($organization)) {
            FinanceFeatureRegistry::ESSENTIAL => true,
            FinanceFeatureRegistry::CUSTOM => ($this->customConfig($organization)['base'] ?? null) === FinanceFeatureRegistry::ESSENTIAL,
            default => false,
        };
    }

    /**
     * The saved personalised choice; kept while a predefined profile is active so it can be restored.
     *
     * @return array{base: string, overrides: array<string, bool>}|null
     */
    public function customConfig(Organization $organization): ?array
    {
        $config = $organization->getAttribute('finance_experience_config');
        if (! is_array($config) || ! in_array($config['base'] ?? null, FinanceFeatureRegistry::PRESETS, true)) {
            return null;
        }
        $overrides = [];
        foreach (is_array($config['overrides'] ?? null) ? $config['overrides'] : [] as $id => $on) {
            if (FinanceFeatureRegistry::has((string) $id) && ! FinanceFeatureRegistry::isLocked((string) $id)) {
                $overrides[(string) $id] = (bool) $on;
            }
        }
        ksort($overrides);

        return ['base' => $config['base'], 'overrides' => $overrides];
    }

    /**
     * @param  array{base: string, overrides: array<string, bool>}|null  $config
     * @return list<string>
     */
    public function custom(?array $config): array
    {
        if ($config === null) {
            return FinanceFeatureRegistry::ids();
        }
        $set = array_fill_keys(FinanceFeatureRegistry::preset($config['base']), true);
        foreach ($config['overrides'] as $id => $on) {
            if ($on) {
                $set[$id] = true;
            } else {
                unset($set[$id]);
            }
        }

        return $this->withRequirements(array_keys($set));
    }

    /**
     * The ids plus the locked core and every requirement, in registry order.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function withRequirements(array $ids): array
    {
        $set = [];
        $pending = [...$ids, ...array_filter(FinanceFeatureRegistry::ids(), FinanceFeatureRegistry::isLocked(...))];
        while ($pending !== []) {
            $id = array_pop($pending);
            if (isset($set[$id]) || ! FinanceFeatureRegistry::has($id)) {
                continue;
            }
            $set[$id] = true;
            array_push($pending, ...FinanceFeatureRegistry::requirements($id));
        }

        return array_values(array_filter(FinanceFeatureRegistry::ids(), fn (string $id) => isset($set[$id])));
    }

    /** Changes when the stored configuration changes; used to refuse a save made from a stale screen. */
    public function revision(Organization $organization): string
    {
        return substr(sha1((string) json_encode([$this->profile($organization), $this->customConfig($organization)])), 0, 16);
    }
}
