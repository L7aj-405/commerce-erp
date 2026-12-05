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
 *  - This middleware never grants anything: the remembered store must still belong to the organization (otherwise it is dropped)
 *    and every controller re-authorizes through FinanceAccessGuard exactly as before.
 *  - The operational `as_of` date is NOT remembered: current-position pages always default to today.
 */
final class PersistFinanceContext
{
    /** Routes whose month is the reporting month (monthly flows). */
    private const MONTH_ROUTES = [
        'finance.index', 'finance.ventes', 'finance.facturation', 'finance.encaissements', 'finance.creances', 'finance.journal', 'finance.ca-encaisse',
        'finance.clients.overview', 'finance.clients.invoicing', 'finance.clients.collections', 'finance.clients.receivables', 'finance.clients.journal', 'finance.clients.reports', 'finance.accounting-package',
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
        // Nothing is remembered or restored for a member who cannot open Finance (permission revoked): the controllers answer 403 as before.
        if ($organization === null || $user === null || ! $request->hasSession() || ! ($user->hasPermission($organization, 'finance.view') || $user->hasPermission($organization, 'finance.receivables.view'))) {
            return $next($request);
        }
        $key = 'finance_context.'.$organization->getKey();
        $saved = (array) $request->session()->get($key, []);

        $month = $request->query('month');
        if (is_string($month) && $month !== '') {
            if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
                $current = FinancePeriod::current($organization)->month;
                $month === $current ? $request->session()->forget("{$key}.month") : $request->session()->put("{$key}.month", $month);
                $saved['month'] = $month === $current ? null : $month;
            }
        }
        if ($request->query->has('store_id')) {
            $store = $request->query('store_id');
            is_string($store) && ctype_digit($store) ? $request->session()->put("{$key}.store_id", (int) $store) : $request->session()->forget("{$key}.store_id");
            $saved['store_id'] = is_string($store) && ctype_digit($store) ? (int) $store : null;
        }

        $add = [];
        if (! $request->query->has('month') && ! empty($saved['month'])) {
            $add['month'] = $saved['month'];
        }
        if (! $request->query->has('store_id') && ! empty($saved['store_id'])) {
            if (Store::query()->where('organization_id', $organization->getKey())->where('status', 'active')->whereKey($saved['store_id'])->exists()) {
                $add['store_id'] = (string) $saved['store_id'];
            } else {
                $request->session()->forget("{$key}.store_id");
            }
        }

        return $add === [] ? $next($request) : redirect()->to($request->fullUrlWithQuery($add));
    }
}
