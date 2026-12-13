<?php

namespace App\Actions\Settings;

use App\Enums\CustomerInvoicingPolicy;
use App\Enums\InvoiceTiming;
use App\Models\Organization;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Policies\CommercialPolicyResolver;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * CP-01: organization defaults of the invoicing conditions (organizations.settings.commercial_policies.invoicing).
 * A null value resets to the platform default (= historical behaviour). Audited as one revision (old -> new + reason).
 * Applies to documents issued afterwards only: issued invoices and stamped due dates are never recalculated.
 */
class UpdateCommercialPoliciesAction
{
    public const EVENT = 'commercial_policy.updated';

    public const PERMISSION = 'settings.billing.manage';

    public function __construct(private readonly AuditLogger $audit) {}

    /** @param array<string, mixed> $data keys: individual, company, deposit_percent, timing, reason */
    public function execute(User $actor, Organization $organization, array $data): void
    {
        abort_if(app(SandboxContext::class)->isRestricted(), 404);
        abort_unless((int) $actor->active_organization_id === (int) $organization->getKey() && $organization->status === 'active'
            && $actor->hasPermission($organization, self::PERMISSION), 403);

        $policies = array_column(CustomerInvoicingPolicy::cases(), 'value');
        $valid = Validator::make($data, [
            'individual' => ['nullable', Rule::in($policies)],
            'company' => ['nullable', Rule::in($policies)],
            'deposit_percent' => ['nullable', 'numeric', 'gt:0', 'max:100', 'decimal:0,2'],
            'timing' => ['nullable', Rule::in(array_column(InvoiceTiming::cases(), 'value'))],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ], [], [
            'individual' => 'condition des particuliers', 'company' => 'condition des professionnels',
            'deposit_percent' => 'acompte minimum', 'timing' => 'moment de facturation', 'reason' => 'motif',
        ])->validate();

        $new = [
            'payment_requirement' => array_filter(['individual' => $valid['individual'] ?? null, 'company' => $valid['company'] ?? null], fn ($v) => $v !== null),
            'deposit_percent' => CommercialPolicyResolver::percent($valid['deposit_percent'] ?? null),
            'timing' => $valid['timing'] ?? null,
        ];
        $new = array_filter($new, fn ($v) => $v !== null && $v !== []);

        DB::transaction(function () use ($actor, $organization, $new, $valid) {
            $organization = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();
            $settings = $organization->settings ?? [];
            $old = (array) data_get($settings, CommercialPolicyResolver::SETTINGS_KEY.'.invoicing', []);
            if ($old == $new) {
                throw ValidationException::withMessages(['reason' => 'Aucune modification à enregistrer.']);
            }
            $settings[CommercialPolicyResolver::SETTINGS_KEY]['invoicing'] = $new;
            $organization->settings = $settings;
            $organization->save();
            $this->audit->record(self::EVENT, $actor, $organization, auditable: $organization,
                oldValues: ['invoicing' => $old], newValues: ['invoicing' => $new, 'reason' => $valid['reason']]);
        });
    }
}
