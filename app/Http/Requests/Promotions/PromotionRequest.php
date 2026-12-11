<?php

namespace App\Http\Requests\Promotions;

use App\Enums\PromotionConflictMode;
use App\Enums\PromotionType;
use App\Enums\SalesOrderSource;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PromotionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $type = $this->input('type');
        $targetIds = ['nullable', 'array', 'max:500'];
        $color = ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'];

        return [
            'name' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::enum(PromotionType::class)],
            // Buy X get Y: "buy N, get M free", optionally a different bonus article, automatic or confirmed.
            'buy_quantity' => [Rule::requiredIf($type === PromotionType::BuyXGetY->value), 'nullable', 'integer', 'min:1', 'max:1000'],
            'get_quantity' => [Rule::requiredIf($type === PromotionType::BuyXGetY->value), 'nullable', 'integer', 'min:1', 'max:1000'],
            'bonus_variant_id' => ['nullable', 'integer', 'min:1'],
            'bonus_mode' => ['nullable', Rule::in(['auto', 'confirm'])],
            'value' => [Rule::requiredIf(! in_array($type, [PromotionType::QuantityTier->value, PromotionType::BuyXGetY->value], true)), 'nullable', 'decimal:0,4', 'gt:0',
                in_array($type, [PromotionType::Percentage->value, PromotionType::CartPercentage->value], true) ? 'lte:100' : 'lte:99999999'],
            // Basket campaigns: minimum purchase (TTC) and whether a seller may add a manual discount on top.
            'min_purchase' => ['nullable', 'decimal:0,4', 'min:0', 'lte:99999999'],
            'allows_manual_discount' => ['nullable', 'boolean'],
            'amount_basis' => ['nullable', Rule::in(['ttc', 'ht'])],
            // Buy X Get Y has no price to compare, so "best offer" is meaningless for it: only exclude/cumulate.
            'conflict_mode' => ['nullable', $type === PromotionType::BuyXGetY->value
                ? Rule::in([PromotionConflictMode::ExcludeExisting->value, PromotionConflictMode::Cumulative->value])
                : Rule::enum(PromotionConflictMode::class)],
            'applies_to_all' => ['nullable', 'boolean'],
            'channels' => ['nullable', 'array'],
            'channels.*' => [Rule::in(array_map(fn (SalesOrderSource $s) => $s->value, SalesOrderSource::cases()))],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            // Only a quantity-tier campaign needs tiers; the form sends an empty list for the other types.
            'tiers' => $type === PromotionType::QuantityTier->value ? ['required', 'array', 'min:1', 'max:10'] : ['nullable', 'array', 'max:10'],
            'tiers.*.min_quantity' => ['required_with:tiers', 'integer', 'min:1', 'max:1000000'],
            'tiers.*.type' => ['required_with:tiers', Rule::in([PromotionType::Percentage->value, PromotionType::FixedAmount->value, PromotionType::FixedPrice->value])],
            'tiers.*.value' => ['required_with:tiers', 'decimal:0,4', 'gt:0', 'lte:99999999'],
            'include' => ['nullable', 'array'],
            'include.product' => $targetIds, 'include.variant' => $targetIds, 'include.category' => $targetIds,
            'include.brand' => $targetIds, 'include.store' => $targetIds,
            'exclude' => ['nullable', 'array'],
            'exclude.product' => $targetIds, 'exclude.variant' => $targetIds, 'exclude.category' => $targetIds,
            'exclude.brand' => $targetIds, 'exclude.store' => $targetIds,
            'include.*.*' => ['integer', 'min:1'],
            'exclude.*.*' => ['integer', 'min:1'],
            'appearance' => ['nullable', 'array'],
            'appearance.public_title' => ['nullable', 'string', 'max:120'],
            'appearance.announcement_text' => ['nullable', 'string', 'max:160'],
            'appearance.badge_text' => ['nullable', 'string', 'max:24'],
            'appearance.filter_label' => ['nullable', 'string', 'max:60'],
            'appearance.background_color' => $color,
            'appearance.text_color' => $color,
            'appearance.show_announcement_bar' => ['nullable', 'boolean'],
            'appearance.show_badge' => ['nullable', 'boolean'],
            'appearance.show_original_price' => ['nullable', 'boolean'],
            'appearance.show_filter' => ['nullable', 'boolean'],
        ];
    }
}
