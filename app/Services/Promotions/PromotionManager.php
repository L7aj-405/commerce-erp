<?php

namespace App\Services\Promotions;

use App\Enums\PromotionConflictMode;
use App\Enums\PromotionStatus;
use App\Enums\PromotionTargetType;
use App\Enums\PromotionType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\PromotionTarget;
use App\Models\Store;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of promotions. Every change is tenant-checked, normalised and audited; a campaign
 * can never target another organisation's catalogue, and never syncs to WooCommerce from here.
 */
class PromotionManager
{
    private const TARGET_MODELS = [
        'product' => Product::class,
        'variant' => ProductVariant::class,
        'category' => Category::class,
        'brand' => Brand::class,
        'store' => Store::class,
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /** @param array<string, mixed> $data validated input (see PromotionRequest) */
    public function save(User $actor, Organization $organization, ?Promotion $promotion, array $data): Promotion
    {
        $this->assertTargetsBelongTo($organization, $data['include'] ?? [], $data['exclude'] ?? []);

        return DB::transaction(function () use ($actor, $organization, $promotion, $data) {
            $isNew = $promotion === null;
            $promotion ??= new Promotion;
            $before = $isNew ? [] : $this->auditShape($promotion);

            if ($isNew) {
                $promotion->organization_id = $organization->getKey();
                $promotion->status = PromotionStatus::Draft;
                $promotion->created_by = $actor->getKey();
                $promotion->sync_to_woocommerce = false;
            } elseif ($promotion->status === PromotionStatus::Archived) {
                throw ValidationException::withMessages(['status' => 'Une campagne archivée ne peut plus être modifiée.']);
            }

            $type = PromotionType::from($data['type']);
            $promotion->name = trim($data['name']);
            $promotion->type = $type;
            $promotion->value = in_array($type, [PromotionType::QuantityTier, PromotionType::BuyXGetY], true) ? null : $data['value'];
            $promotion->amount_basis = $data['amount_basis'] ?? 'ttc';
            $promotion->conflict_mode = PromotionConflictMode::from($data['conflict_mode'] ?? PromotionConflictMode::ExcludeExisting->value);
            if ($type === PromotionType::BuyXGetY && $promotion->conflict_mode === PromotionConflictMode::BestOffer) {
                throw ValidationException::withMessages(['conflict_mode' => 'Le mode « meilleure offre » ne s’applique pas à une campagne Achetez X, obtenez Y.']);
            }
            $promotion->applies_to_all = (bool) ($data['applies_to_all'] ?? false);
            $promotion->channels = ($data['channels'] ?? []) === [] ? null : array_values($data['channels']);
            $promotion->starts_at = $data['starts_at'] ?? null;
            $promotion->ends_at = $data['ends_at'] ?? null;
            $promotion->allows_manual_discount = (bool) ($data['allows_manual_discount'] ?? true);
            $promotion->conditions = match ($type) {
                PromotionType::CartPercentage, PromotionType::CartFixed => ['min_purchase' => Decimal::normalize((string) ($data['min_purchase'] ?? '0'))],
                PromotionType::QuantityTier => ['tiers' => array_values($data['tiers'] ?? [])],
                PromotionType::BuyXGetY => $this->bonusRule($organization->getKey(), $data),
                default => null,
            };
            $promotion->appearance = $this->appearance($data['appearance'] ?? []);
            $promotion->updated_by = $actor->getKey();
            $promotion->save();

            $this->syncTargets($promotion, $data['include'] ?? [], $data['exclude'] ?? []);

            $this->audit->record($isNew ? 'promotion.created' : 'promotion.updated', $actor, $organization, null, $promotion, $before, $this->auditShape($promotion->fresh('targets')));

            return $promotion->fresh('targets');
        });
    }

    public function duplicate(User $actor, Promotion $source): Promotion
    {
        return DB::transaction(function () use ($actor, $source) {
            $copy = $source->replicate();
            $copy->name = mb_substr($source->name, 0, 140).' (copie)';
            $copy->status = PromotionStatus::Draft;
            $copy->activated_at = null;
            $copy->duplicated_from_id = $source->getKey();
            $copy->sync_to_woocommerce = false;
            $copy->created_by = $actor->getKey();
            $copy->updated_by = $actor->getKey();
            $copy->save();
            foreach ($source->targets as $target) {
                $this->target($copy, $target->target_type, (int) $target->target_id, (bool) $target->is_exclusion);
            }
            $this->audit->record('promotion.duplicated', $actor, $source->organization, null, $copy, [], ['source_id' => $source->getKey()]);

            return $copy->fresh('targets');
        });
    }

    public function activate(User $actor, Promotion $promotion): Promotion
    {
        if ($promotion->status === PromotionStatus::Archived) {
            throw ValidationException::withMessages(['status' => 'Une campagne archivée ne peut pas être activée.']);
        }
        if ($promotion->ends_at && $promotion->ends_at->lte(CarbonImmutable::now())) {
            throw ValidationException::withMessages(['ends_at' => 'La date de fin est dépassée : modifiez la campagne avant de l\'activer.']);
        }
        $this->assertHasSubject($promotion);

        $previous = $promotion->status->value;
        $promotion->status = PromotionStatus::Active;
        // Seniority: a (re)activated campaign ranks after those already live (exclude-existing protects them).
        $promotion->activated_at = CarbonImmutable::now();
        $promotion->updated_by = $actor->getKey();
        $promotion->save();
        $this->audit->record('promotion.activated', $actor, $promotion->organization, null, $promotion, ['status' => $previous], ['status' => 'active', 'conflict_mode' => $promotion->conflict_mode->value]);

        return $promotion;
    }

    public function pause(User $actor, Promotion $promotion): Promotion
    {
        return $this->transition($actor, $promotion, PromotionStatus::Paused, 'promotion.paused', [PromotionStatus::Active]);
    }

    public function archive(User $actor, Promotion $promotion): Promotion
    {
        return $this->transition($actor, $promotion, PromotionStatus::Archived, 'promotion.archived', [PromotionStatus::Draft, PromotionStatus::Active, PromotionStatus::Paused]);
    }

    /** @param list<PromotionStatus> $from */
    private function transition(User $actor, Promotion $promotion, PromotionStatus $to, string $event, array $from): Promotion
    {
        if (! in_array($promotion->status, $from, true)) {
            throw ValidationException::withMessages(['status' => 'Transition de statut non autorisée.']);
        }
        $previous = $promotion->status->value;
        $promotion->status = $to;
        $promotion->updated_by = $actor->getKey();
        $promotion->save();
        $this->audit->record($event, $actor, $promotion->organization, null, $promotion, ['status' => $previous], ['status' => $to->value]);

        return $promotion;
    }

    private function assertHasSubject(Promotion $promotion): void
    {
        if (! $promotion->applies_to_all && ! $promotion->targets()->where('is_exclusion', false)->exists()) {
            throw ValidationException::withMessages(['targets' => 'Choisissez au moins un produit, une catégorie, une marque ou activez « tout le catalogue ».']);
        }
    }

    /**
     * @param  array<string, list<int|string>>  $include
     * @param  array<string, list<int|string>>  $exclude
     */
    private function syncTargets(Promotion $promotion, array $include, array $exclude): void
    {
        PromotionTarget::query()->where('organization_id', $promotion->organization_id)->where('promotion_id', $promotion->getKey())->delete();
        foreach ([[$include, false], [$exclude, true]] as [$groups, $exclusion]) {
            foreach ($groups as $type => $ids) {
                foreach (array_unique(array_map('intval', $ids)) as $id) {
                    $this->target($promotion, PromotionTargetType::from($type), $id, $exclusion);
                }
            }
        }
    }

    /**
     * The Buy X get Y rule. A different bonus article must be an active article of THIS organisation.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function bonusRule(int $organizationId, array $data): array
    {
        $bonusVariantId = ! empty($data['bonus_variant_id']) ? (int) $data['bonus_variant_id'] : null;
        if ($bonusVariantId !== null && ! ProductVariant::query()->where('organization_id', $organizationId)->whereKey($bonusVariantId)->exists()) {
            throw ValidationException::withMessages(['bonus_variant_id' => 'L’article offert est introuvable.']);
        }

        return [
            'buy_quantity' => (int) $data['buy_quantity'],
            'get_quantity' => (int) $data['get_quantity'],
            'bonus_variant_id' => $bonusVariantId,
            'bonus_mode' => ($data['bonus_mode'] ?? 'auto') === 'confirm' ? 'confirm' : 'auto',
        ];
    }

    private function target(Promotion $promotion, PromotionTargetType $type, int $id, bool $exclusion): void
    {
        $target = new PromotionTarget;
        $target->organization_id = $promotion->organization_id;
        $target->promotion_id = $promotion->getKey();
        $target->target_type = $type;
        $target->target_id = $id;
        $target->is_exclusion = $exclusion;
        $target->save();
    }

    /**
     * @param  array<string, list<int|string>>  $include
     * @param  array<string, list<int|string>>  $exclude
     */
    private function assertTargetsBelongTo(Organization $organization, array $include, array $exclude): void
    {
        foreach ([$include, $exclude] as $groups) {
            foreach ($groups as $type => $ids) {
                $model = self::TARGET_MODELS[$type] ?? null;
                $ids = array_unique(array_map('intval', $ids));
                if ($model === null || $ids === []) {
                    continue;
                }
                $found = $model::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->whereIn('id', $ids)->count();
                if ($found !== count($ids)) {
                    throw ValidationException::withMessages(['targets' => 'Une ou plusieurs cibles n\'appartiennent pas à cette organisation.']);
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function appearance(array $input): array
    {
        $text = fn (string $key, int $max) => isset($input[$key]) && trim((string) $input[$key]) !== '' ? mb_substr(trim((string) $input[$key]), 0, $max) : null;
        $color = fn (string $key) => isset($input[$key]) && preg_match('/^#[0-9a-fA-F]{6}$/', (string) $input[$key]) ? strtolower((string) $input[$key]) : null;

        return [
            'public_title' => $text('public_title', 120),
            'announcement_text' => $text('announcement_text', 160),
            'badge_text' => $text('badge_text', 24),
            'filter_label' => $text('filter_label', 60),
            'background_color' => $color('background_color'),
            'text_color' => $color('text_color'),
            'show_announcement_bar' => (bool) ($input['show_announcement_bar'] ?? true),
            'show_badge' => (bool) ($input['show_badge'] ?? true),
            'show_original_price' => (bool) ($input['show_original_price'] ?? true),
            'show_filter' => (bool) ($input['show_filter'] ?? false),
        ];
    }

    /** @return array<string, mixed> */
    private function auditShape(Promotion $promotion): array
    {
        if (! $promotion->exists) {
            return [];
        }

        return [
            'name' => $promotion->name, 'type' => $promotion->type?->value, 'status' => $promotion->status?->value,
            'value' => $promotion->value, 'amount_basis' => $promotion->amount_basis, 'conflict_mode' => $promotion->conflict_mode?->value,
            'applies_to_all' => $promotion->applies_to_all, 'channels' => $promotion->channels,
            'starts_at' => $promotion->starts_at?->toIso8601String(), 'ends_at' => $promotion->ends_at?->toIso8601String(),
            'conditions' => $promotion->conditions,
            'targets' => $promotion->relationLoaded('targets')
                ? $promotion->targets->map(fn (PromotionTarget $t) => ($t->is_exclusion ? '-' : '+').$t->target_type->value.':'.$t->target_id)->values()->all()
                : null,
        ];
    }
}
