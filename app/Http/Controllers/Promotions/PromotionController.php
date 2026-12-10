<?php

namespace App\Http\Controllers\Promotions;

use App\Enums\PromotionTargetType;
use App\Enums\PromotionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Promotions\PromotionRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Promotion;
use App\Models\Store;
use App\Services\ActiveTenantContext;
use App\Services\Promotions\PromotionActivationPreview;
use App\Services\Promotions\PromotionManager;
use App\Support\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Promotions & Remises administration. Every action re-checks its permission server-side. */
class PromotionController extends Controller
{
    private function allow(Request $request, ActiveTenantContext $context, string $permission): Organization
    {
        $organization = $context->organizationOrFail();
        abort_unless($request->user()->hasPermission($organization, $permission), 403);

        return $organization;
    }

    public function index(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $this->allow($request, $context, 'promotions.view');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'lifecycle' => ['nullable', 'in:draft,scheduled,active,expired,paused,archived'],
        ]);
        $now = CarbonImmutable::now();

        $promotions = Promotion::query()
            ->where('organization_id', $organization->getKey())
            ->when($filters['q'] ?? null, fn ($q, string $term) => $q->where('name', 'like', '%'.$term.'%'))
            ->with('targets')
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (Promotion $p) => $this->summary($p, $now))
            ->when($filters['lifecycle'] ?? null, fn ($rows, string $state) => $rows->where('lifecycle', $state))
            ->values();

        return Inertia::render('Promotions/Index', [
            'promotions' => $promotions,
            'filters' => ['q' => $filters['q'] ?? '', 'lifecycle' => $filters['lifecycle'] ?? ''],
            'can' => $this->can($request, $organization),
        ]);
    }

    public function create(Request $request, ActiveTenantContext $context): Response
    {
        $organization = $this->allow($request, $context, 'promotions.manage');

        return Inertia::render('Promotions/Form', ['promotion' => null, 'options' => $this->options($organization->getKey()), 'can' => $this->can($request, $organization)]);
    }

    public function edit(Request $request, ActiveTenantContext $context, Promotion $promotion): Response
    {
        $organization = $this->allow($request, $context, 'promotions.manage');
        $promotion->load('targets');

        return Inertia::render('Promotions/Form', [
            'promotion' => $this->detail($promotion),
            'options' => $this->options($organization->getKey()),
            'can' => $this->can($request, $organization),
        ]);
    }

    public function store(PromotionRequest $request, ActiveTenantContext $context, PromotionManager $manager): RedirectResponse
    {
        $organization = $this->allow($request, $context, 'promotions.manage');
        $promotion = $manager->save($request->user(), $organization, null, $request->validated());

        return redirect()->route('promotions.edit', $promotion)->with('success', 'Campagne enregistrée.');
    }

    public function update(PromotionRequest $request, ActiveTenantContext $context, Promotion $promotion, PromotionManager $manager): RedirectResponse
    {
        $organization = $this->allow($request, $context, 'promotions.manage');
        $manager->save($request->user(), $organization, $promotion, $request->validated());

        return back()->with('success', 'Campagne enregistrée.');
    }

    public function duplicate(Request $request, ActiveTenantContext $context, Promotion $promotion, PromotionManager $manager): RedirectResponse
    {
        $this->allow($request, $context, 'promotions.manage');
        $copy = $manager->duplicate($request->user(), $promotion);

        return redirect()->route('promotions.edit', $copy);
    }

    public function activate(Request $request, ActiveTenantContext $context, Promotion $promotion, PromotionManager $manager): RedirectResponse
    {
        $this->allow($request, $context, 'promotions.activate');
        $manager->activate($request->user(), $promotion);

        return back();
    }

    public function pause(Request $request, ActiveTenantContext $context, Promotion $promotion, PromotionManager $manager): RedirectResponse
    {
        $this->allow($request, $context, 'promotions.activate');
        $manager->pause($request->user(), $promotion);

        return back();
    }

    public function archive(Request $request, ActiveTenantContext $context, Promotion $promotion, PromotionManager $manager): RedirectResponse
    {
        $this->allow($request, $context, 'promotions.manage');
        $manager->archive($request->user(), $promotion);

        return back();
    }

    public function preview(Request $request, ActiveTenantContext $context, Promotion $promotion, PromotionActivationPreview $preview): JsonResponse
    {
        $this->allow($request, $context, 'promotions.view');
        $promotion->load('targets');

        return response()->json(['data' => $preview->summary($promotion)]);
    }

    public function previewRows(Request $request, ActiveTenantContext $context, Promotion $promotion, PromotionActivationPreview $preview): JsonResponse
    {
        $this->allow($request, $context, 'promotions.view');
        $params = $request->validate([
            'scope' => ['nullable', 'in:all,eligible,excluded'],
            'q' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $promotion->load('targets');

        return response()->json($preview->rows($promotion, $params['scope'] ?? 'all', $params['q'] ?? null, (int) ($params['page'] ?? 1)));
    }

    /** Typeahead for the product/variant pickers of the form. */
    public function search(Request $request, ActiveTenantContext $context): JsonResponse
    {
        $organization = $this->allow($request, $context, 'promotions.manage');
        $params = $request->validate(['type' => ['required', 'in:product,variant'], 'q' => ['required', 'string', 'min:2', 'max:120']]);
        $like = '%'.$params['q'].'%';

        if ($params['type'] === 'product') {
            $rows = Product::query()->where('organization_id', $organization->getKey())->where('name', 'like', $like)
                ->orderBy('name')->limit(20)->get(['id', 'name'])->map(fn ($p) => ['id' => $p->id, 'label' => $p->name]);
        } else {
            $rows = ProductVariant::query()->where('organization_id', $organization->getKey())
                ->where(fn ($q) => $q->where('sku', 'like', $like)->orWhere('label', 'like', $like))
                ->with('product:id,name')->orderBy('sku')->limit(20)->get(['id', 'product_id', 'sku', 'label'])
                ->map(fn ($v) => ['id' => $v->id, 'label' => trim(($v->product?->name ?? '').' '.($v->label ?? '').' ('.$v->sku.')')]);
        }

        return response()->json(['data' => $rows->values()]);
    }

    /** @return array<string, bool> */
    private function can(Request $request, $organization): array
    {
        $user = $request->user();

        return [
            'manage' => $user->hasPermission($organization, 'promotions.manage'),
            'activate' => $user->hasPermission($organization, 'promotions.activate'),
        ];
    }

    /** @return array<string, mixed> */
    private function summary(Promotion $p, CarbonImmutable $now): array
    {
        return [
            'id' => $p->getKey(),
            'name' => $p->name,
            'type' => $p->type->value,
            'value' => $p->value,
            'amount_basis' => $p->amount_basis,
            'lifecycle' => $p->lifecycle($now),
            'conflict_mode' => $p->conflict_mode->value,
            'applies_to_all' => $p->applies_to_all,
            'target_count' => $p->targets->where('is_exclusion', false)->count(),
            'exclusion_count' => $p->targets->where('is_exclusion', true)->count(),
            'starts_at' => $p->starts_at?->toIso8601String(),
            'ends_at' => $p->ends_at?->toIso8601String(),
            'activated_at' => $p->activated_at?->toIso8601String(),
            'badge_text' => $p->appearance['badge_text'] ?? null,
            'background_color' => $p->appearance['background_color'] ?? null,
            'text_color' => $p->appearance['text_color'] ?? null,
        ];
    }

    /** @return array<string, mixed> */
    private function detail(Promotion $p): array
    {
        $group = fn (bool $exclusion) => collect(PromotionTargetType::cases())->mapWithKeys(fn (PromotionTargetType $type) => [
            $type->value => $p->targets->filter(fn ($t) => $t->target_type === $type && (bool) $t->is_exclusion === $exclusion)->pluck('target_id')->map(fn ($id) => (int) $id)->values()->all(),
        ])->all();
        $labels = [];
        foreach (['product' => Product::class, 'variant' => ProductVariant::class] as $type => $model) {
            $ids = $p->targets->filter(fn ($t) => $t->target_type->value === $type)->pluck('target_id')->all();
            $labels[$type] = $ids === [] ? [] : $model::query()->where('organization_id', $p->organization_id)->whereIn('id', $ids)->get()
                ->mapWithKeys(fn ($m) => [$m->getKey() => $type === 'product' ? $m->name : ($m->sku ?? '#'.$m->getKey())])->all();
        }

        return $this->summary($p, CarbonImmutable::now()) + [
            'status' => $p->status->value,
            'channels' => $p->channels ?? [],
            'tiers' => $p->conditions['tiers'] ?? [],
            'min_purchase' => $p->type->isCart() ? Decimal::normalize((string) ($p->conditions['min_purchase'] ?? '0')) : null,
            'allows_manual_discount' => (bool) $p->allows_manual_discount,
            'bonus' => $p->type === PromotionType::BuyXGetY ? [
                'buy_quantity' => (int) ($p->conditions['buy_quantity'] ?? 1),
                'get_quantity' => (int) ($p->conditions['get_quantity'] ?? 1),
                'bonus_variant_id' => $p->conditions['bonus_variant_id'] ?? null,
                'bonus_mode' => $p->conditions['bonus_mode'] ?? 'auto',
                'bonus_label' => isset($p->conditions['bonus_variant_id'])
                    ? ProductVariant::query()->where('organization_id', $p->organization_id)->whereKey($p->conditions['bonus_variant_id'])->value('sku')
                    : null,
            ] : null,
            'include' => $group(false),
            'exclude' => $group(true),
            'target_labels' => $labels,
            'appearance' => $p->appearance ?? [],
        ];
    }

    /** @return array<string, mixed> */
    private function options(int $organizationId): array
    {
        return [
            'categories' => Category::query()->where('organization_id', $organizationId)->orderBy('name')->get(['id', 'name'])->all(),
            'brands' => Brand::query()->where('organization_id', $organizationId)->orderBy('name')->get(['id', 'name'])->all(),
            'stores' => Store::query()->where('organization_id', $organizationId)->orderBy('name')->get(['id', 'name'])->all(),
        ];
    }
}
