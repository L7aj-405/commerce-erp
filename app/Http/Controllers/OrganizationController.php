<?php

namespace App\Http\Controllers;

use App\Models\Fulfillment;
use App\Models\Organization;
use App\Services\AuditLogger;
use App\Services\FollowUps\FollowUpRecurringGenerator;
use App\Services\FollowUps\FollowUpReminderSchedule;
use App\Services\OrganizationCreator;
use App\Support\BusinessTime;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrganizationController extends Controller
{
    public function show(Organization $organization): JsonResponse
    {
        $this->authorize('view', $organization);

        return response()->json([
            'organization' => $organization->only(['id', 'name', 'status', 'settings']),
        ]);
    }

    public function store(Request $request, OrganizationCreator $creator): RedirectResponse
    {
        $this->authorize('create', Organization::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'settings' => ['sometimes', 'array'],
            'settings.timezone' => ['sometimes', ...BusinessTime::rules()],
        ]);

        $creator->create($request->user(), $data['name'], $data['settings'] ?? []);

        return redirect()->route('platform.index');
    }

    public function update(Request $request, Organization $organization, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('update', $organization);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        $oldName = $organization->name;
        $organization->update(['name' => $data['name']]);

        $audit->record(
            'organization.updated',
            $request->user(),
            $organization,
            auditable: $organization,
            oldValues: ['name' => $oldName],
            newValues: ['name' => $organization->name],
        );

        return back();
    }

    /**
     * UX-R12: a PARTIAL update. Keys that are sent change, keys that are not sent are kept; objects merge, lists are
     * replaced, and an explicit null removes (resets) a key.
     */
    public function updateSettings(Request $request, Organization $organization, AuditLogger $audit, FollowUpReminderSchedule $reminders, FollowUpRecurringGenerator $recurring): RedirectResponse
    {
        $this->authorize('updateSettings', $organization);

        $request->validate([
            'settings' => ['required', 'array', function (string $attribute, mixed $value, Closure $fail) {
                if (is_array($value) && array_is_list($value)) {
                    $fail('Les paramètres doivent être nommés.');
                }
            }],
            'settings.timezone' => ['sometimes', ...BusinessTime::rules()],
            'settings.fulfillment_mode' => ['sometimes', 'nullable', Rule::in(Fulfillment::MODES)],
            // Stored in their own columns and changed only from their own screen.
            'settings.finance_experience' => ['prohibited'],
            'settings.finance_experience_profile' => ['prohibited'],
            'settings.finance_experience_config' => ['prohibited'],
        ]);
        $changes = (array) $request->input('settings');

        [$oldSettings, $newSettings] = DB::transaction(function () use ($organization, $changes) {
            $locked = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $old = $locked->settings ?? [];
            $new = $this->mergeSettings($old, $changes);
            $locked->settings = $new;
            $locked->save();

            return [$old, $new];
        });
        if (($oldSettings['timezone'] ?? null) !== ($newSettings['timezone'] ?? null)) {
            $reminders->realignDateOnly($organization->fresh());
            $recurring->rescheduleOrganization($organization->fresh());
        }

        $audit->record(
            'organization.settings_changed',
            $request->user(),
            $organization,
            auditable: $organization,
            oldValues: ['settings' => $oldSettings],
            newValues: ['settings' => $newSettings],
        );

        return back();
    }

    private function mergeSettings(array $current, array $changes): array
    {
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($current[$key]);
            } elseif (is_array($value) && ! array_is_list($value) && is_array($current[$key] ?? null) && ! array_is_list($current[$key])) {
                $current[$key] = $this->mergeSettings($current[$key], $value);
            } else {
                $current[$key] = $value;
            }
        }

        return $current;
    }

    public function destroy(Request $request, Organization $organization, AuditLogger $audit): RedirectResponse
    {
        $this->authorize('delete', $organization);

        $audit->record(
            'organization.deleted',
            $request->user(),
            $organization,
            auditable: $organization,
            oldValues: ['name' => $organization->name],
        );

        // memberships → warehouses is a RESTRICT FK; clear the POS default
        // first so cascade order can never block the organization delete.
        $organization->memberships()->whereNotNull('default_warehouse_id')->update(['default_warehouse_id' => null]);
        $organization->delete();

        return redirect()->route('platform.index');
    }
}
