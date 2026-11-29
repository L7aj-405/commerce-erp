<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use App\Services\ActiveTenantContext;
use App\Services\Mcp\McpAdministration;
use App\Services\Notifications\NotificationFeed;
use App\Services\SupplierInvoices\SupplierInvoiceSettings;
use App\Support\BusinessTime;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        /** @var ActiveTenantContext $context */
        $context = app(ActiveTenantContext::class);
        $organization = $context->organization();
        $store = $context->store();
        $user = $request->user();
        $organizations = $user ? Organization::query()
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $user->getKey())->where('status', 'active'))
            ->where('status', 'active')->orderBy('name')->get(['id', 'name', 'status']) : collect();
        $stores = $user && $organization ? $organization->stores()->where('status', 'active')
            ->whereHas('memberships', fn ($query) => $query->where('user_id', $user->getKey()))
            ->orderBy('name')->get(['id', 'organization_id', 'name', 'code', 'status']) : collect();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user()?->only(['id', 'name', 'email']),
            ],
            // PILOT-1.1: lets guest pages hide "create account" when public registration is off.
            'features' => [
                'public_registration' => (bool) config('auth.public_registration'),
                // Kill switch for Supplier Invoices (off by default): lets the UI hide the menu entry while the routes are 404.
                'supplier_invoices' => app(SupplierInvoiceSettings::class)->enabled(),
            ],
            'tenant' => [
                'organization' => $organization?->only(['id', 'name', 'status']),
                'store' => $store?->only(['id', 'organization_id', 'name', 'code', 'status']),
                // The organization's calendar date (its business timezone), the
                // default for every business-date field (payment, refund, due date…).
                'business_today' => $organization ? BusinessTime::today($organization) : null,
                'organizations' => $organizations,
                'stores' => $stores,
                'permissions' => $request->user() && $organization
                    ? $request->user()->permissionKeysFor($organization)
                    : [],
                // Server rule behind the organization-level AI/MCP menu entry (not a permission, so shared as a fact).
                'administers_mcp' => $user && $organization && McpAdministration::isAdministrator($user, $organization),
            ],
            'notifications' => fn () => $user
                ? app(NotificationFeed::class)->summary($user, $organization)
                : ['unread_count' => 0, 'recent' => [], 'poll_seconds' => 20, 'preferences' => ['sound_enabled' => false, 'sound_volume' => 0.5, 'disabled_categories' => []]],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'warehouseCreatedId' => fn () => $request->session()->get('warehouse_created_id'),
                'invitationUrl' => fn () => $request->session()->get('invitationUrl'),
                'fulfillmentFollowUpProposal' => fn () => $request->session()->get('fulfillment_follow_up_proposal'),
            ],
        ];
    }
}
