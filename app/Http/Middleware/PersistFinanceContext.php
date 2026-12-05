<?php

namespace App\Http\Middleware;

use App\Models\Store;
use App\Services\ActiveTenantContext;
use App\Services\Finance\FinancePeriod;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the Finance reporting context (month + store filter) across Finance pages.
 *
 * Rules:
 *  - An EXPLICIT `month` / `store_id` in the URL always wins and becomes the remembered context (per user session and organization).
 *    `store_id=` (empty) explicitly means "all stores". The current business month is never remembered (it is the default).
 *  - When a page that supports the filter is opened WITHOUT it (sidebar, tab, shortcut, return link), the remembered value is
 *    restored by redirecting to the same URL with the parameter added, so the URL always states the effective scope and every
 *    link / export built from it stays consistent. Only GET page requests are touched.
 *  - This middleware never grants or masks anything. It does nothing (the request goes straight to the controller) when the member lacks
 *    the page's permission, or when an explicit value is invalid (malformed month, store of another organization): 403 / 404 / 422 stay
 *    exactly the controller's answer, never a restoration redirect. A remembered store must still be an active store of the organization.
 *  - The operational `as_of` date is NOT remembered: current-position pages always default to today.
 */
final class PersistFinanceContext
{
    /** Routes whose month is the reporting month (monthly flows). */
    private const MONTH_ROUTES = [
        'finance.index', 'finance.ventes', 'finance.facturation', 'finance.encaissements', 'finance.creances', 'finance.journal', 'finance.ca-encaisse',
        'finance.clients.overview', 'finance.clients.invoicing', 'finance.clients.collections', 'finance.clients.receivables', 'finance.clients.journal', 'finance.clients.reports', 'finance.accounting-package',
    ];

    /**
     * Permission(s) a member needs for the page itself (any of); default finance.view. The accounting package is authorized by
     * finance.export alone (FinanceAccountingPackageController), not finance.view.
     */
    private const REQUIRED = [
        'finance.accounting-package' => ['finance.export'],
        'finance.creances' => ['finance.view', 'finance.receivables.view'],
        'finance.clients.receivables' => ['finance.view', 'finance.receivables.view'],
    ];

    public function __construct(private readonly ActiveTenantContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()?->getName();
        if (! $request->isMethod('GET') || $name === null || ! in_array($name, self::MONTH_ROUTES, true)) {
            return $next($request);
        }
        $organization = $this->context->organization();
        $user = $request->user();
        if ($organization === null || $user === null || ! $request->hasSession()) {
            return $next($request);
        }
        $allowed = false;
        foreach (self::REQUIRED[$name] ?? ['finance.view'] as $permission) {
            $allowed = $allowed || $user->hasPermission($organization, $permission);
        }
        if (! $allowed) {
            return $next($request);
        }

        $key = 'finance_context.'.$organization->getKey();
        $hasMonth = $request->query->has('month');
        $hasStore = $request->query->has('store_id');
        // The global middleware turns an empty string into null: both mean "no value" (for the store: all stores).
        $month = $request->query('month') ?? '';
        $store = $request->query('store_id') ?? '';
        if ($hasMonth && (! is_string($month) || ($month !== '' && ! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)))) {
            return $next($request);
        }
        if ($hasStore && (! is_string($store) || ($store !== '' && (! ctype_digit($store) || ! Store::query()->where('organization_id', $organization->getKey())->whereKey((int) $store)->exists())))) {
            return $next($request);
        }

        $saved = (array) $request->session()->get($key, []);
        if ($hasMonth && $month !== '') {
            $current = FinancePeriod::current($organization)->month;
            $saved['month'] = $month === $current ? null : $month;
            $request->session()->put("{$key}.month", $saved['month']);
        }
        if ($hasStore) {
            $saved['store_id'] = $store === '' ? null : (int) $store;
            $request->session()->put("{$key}.store_id", $saved['store_id']);
        }

        $add = [];
        if (! $hasMonth && ! empty($saved['month'])) {
            $add['month'] = $saved['month'];
        }
        if (! $hasStore && ! empty($saved['store_id'])) {
            if (Store::query()->where('organization_id', $organization->getKey())->where('status', 'active')->whereKey($saved['store_id'])->exists()) {
                $add['store_id'] = (string) $saved['store_id'];
            } else {
                $request->session()->forget("{$key}.store_id");
            }
        }

        return $add === [] ? $next($request) : redirect()->to($request->fullUrlWithQuery($add));
    }
}
