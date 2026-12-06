<?php

namespace App\Services\Finance;

use App\Models\Organization;
use App\Models\User;
use App\Services\ActiveTenantContext;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * The page of the unbilled sales register: one page of the shared selection, its counts and indicators, and what the
 * viewer may open from each row.
 *
 * Finance reads every store; opening or invoicing an order stays a Sales action. A row only offers what the existing
 * document routes would accept: the document's view permission and membership of its active store. A document of another
 * store is flagged `switch`, so the page asks before the existing opener changes the active store.
 */
class UnbilledOrderPage
{
    private const PER_PAGE = 30;

    public function __construct(private readonly FinanceUnbilledOrderRegister $register) {}

    /** @return array<string, mixed> */
    public function build(User $user, ActiveTenantContext $context, Organization $organization, UnbilledOrderFilters $filters): array
    {
        $selection = $this->register->selection($organization, $filters);
        // UX-21: the FULL register (every period, every category, no other filter; same store scope) so filtered figures are never mistaken for it.
        $isFull = $filters->period === null && $filters->category === 'all' && $filters->search === null && $filters->payment === null && $filters->delivery === null
            && $filters->dateFrom === null && $filters->dateTo === null && $filters->age === null;
        $full = $isFull ? $selection : $this->register->selection($organization, new UnbilledOrderFilters(null, $filters->store, 'all'));
        $page = LengthAwarePaginator::resolveCurrentPage();
        $paginator = (new LengthAwarePaginator($selection['rows']->forPage($page, self::PER_PAGE)->values(), $selection['rows']->count(), self::PER_PAGE, $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()]))->withQueryString();

        $stores = DB::table('stores')->join('store_memberships', 'store_memberships.store_id', '=', 'stores.id')
            ->where('stores.organization_id', $organization->getKey())->where('stores.status', 'active')
            ->where('store_memberships.user_id', $user->getKey())->pluck('stores.id')->map(fn ($id) => (int) $id)->flip();
        $active = (int) $context->store()?->getKey();
        $viewOrders = $user->hasPermission($organization, 'sales_orders.view');
        $viewInvoices = $user->hasPermission($organization, 'invoices.view');
        $createInvoices = $user->hasPermission($organization, 'invoices.create');

        return [
            'orders' => $paginator->through(function (array $row) use ($stores, $active, $viewOrders, $viewInvoices, $createInvoices) {
                $access = $stores->has($row['store_id']) ? ($row['store_id'] === $active ? 'here' : 'switch') : null;

                return $row + ['actions' => [
                    'order' => $viewOrders ? $access : null,
                    'draft_invoice' => $row['draft_invoice_id'] !== null && $viewInvoices ? $access : null,
                    // Invoicing stays the order page's own workflow, with its own rules.
                    'can_invoice' => $row['draft_invoice_id'] === null && $viewOrders && $createInvoices && $access !== null,
                ]];
            }),
            'counts' => $selection['counts'],
            'register' => ['counts' => $full['counts'], 'indicators' => $full['indicators']],
            'indicators' => $selection['indicators'],
            'asOf' => $selection['as_of'],
        ];
    }
}
