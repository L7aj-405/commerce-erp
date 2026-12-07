<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Settings\UpdateFinanceExperienceAction;
use App\Http\Controllers\Controller;
use App\Services\ActiveTenantContext;
use App\Services\Finance\Experience\FinanceExperienceResolver;
use App\Services\Finance\Experience\FinanceExperienceSignals;
use App\Services\Finance\Experience\FinanceFeatureRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** UX-R12: Paramètres → Règles métier → Niveau de fonctionnalités Finance. Display preference of the organization. */
class FinanceExperienceController extends Controller
{
    public function show(Request $request, ActiveTenantContext $context, FinanceExperienceResolver $resolver, FinanceExperienceSignals $signals): Response
    {
        $organization = $context->organizationOrFail();
        $this->authorize('viewSettings', $organization);

        $custom = $resolver->customConfig($organization);

        return Inertia::render('Settings/FinanceExperience', [
            'organization' => $organization->only(['id', 'name']),
            'profile' => $resolver->profile($organization),
            'custom' => $custom === null ? null : ['base' => $custom['base'], 'features' => $resolver->custom($custom)],
            'features' => FinanceFeatureRegistry::describe(),
            'groups' => FinanceFeatureRegistry::GROUPS,
            'presets' => collect(FinanceFeatureRegistry::PRESETS)->mapWithKeys(fn (string $p) => [$p => FinanceFeatureRegistry::preset($p)])->all(),
            'inUse' => $signals->inUse($organization),
            'revision' => $resolver->revision($organization),
            'canUpdate' => $request->user()->hasPermission($organization, 'settings.update'),
        ]);
    }

    public function update(Request $request, ActiveTenantContext $context, UpdateFinanceExperienceAction $action): RedirectResponse
    {
        $organization = $context->organizationOrFail();
        $this->authorize('updateSettings', $organization);

        $data = $request->validate([
            'profile' => ['required', 'string'],
            'base' => ['nullable', 'string'],
            'features' => ['nullable', 'array', 'max:100'],
            'revision' => ['required', 'string'],
        ]);
        $action->execute($request->user(), $organization, $data['profile'], $data['base'] ?? null, $data['features'] ?? null, $data['revision']);

        return back()->with('success', 'Niveau de fonctionnalités Finance enregistré.');
    }
}
