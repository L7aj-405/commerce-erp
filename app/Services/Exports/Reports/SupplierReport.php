<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Sandbox\SandboxContext;
use App\Services\SupplierInvoices\SupplierInvoiceStoreAccess;
use App\Support\BusinessTime;
use Carbon\CarbonImmutable;

/**
 * PUR-08 T03: shared rules of the supplier financial reports — supplier-invoice view permission, Production only, and the
 * member's explicit store memberships (no owner bypass), like the supplier invoice screens.
 */
abstract class SupplierReport extends BaseReport
{
    public function allows(User $user, Organization $organization): bool
    {
        return ! app(SandboxContext::class)->isSandbox() && $user->hasPermission($organization, 'supplier_invoices.view');
    }

    /**
     * The stores whose rows the member may read. Null (no restriction, so rows without a store are included) only for a
     * member of every store of the organization who selected none.
     *
     * @param  array<string, mixed>  $input
     * @return ?list<int>
     */
    protected function storeIds(User $user, Organization $organization, array $input): ?array
    {
        $visible = app(SupplierInvoiceStoreAccess::class)->visibleStoreIds($user, $organization);
        $store = $this->store($organization, $input);
        if ($store !== null) {
            return in_array((int) $store->getKey(), $visible, true) ? [(int) $store->getKey()] : [];
        }
        $all = Store::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->pluck('id');

        return $all->every(fn ($id) => in_array((int) $id, $visible, true)) ? null : $visible;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> only the stores the member belongs to are offered
     */
    protected function visibleStoreFilter(User $user, Organization $organization, array $input): array
    {
        return $this->selectFilter('store_id', 'Magasin', $this->store($organization, $input)?->getKey(),
            Store::query()->where('organization_id', $organization->getKey())
                ->whereIn('id', app(SupplierInvoiceStoreAccess::class)->visibleStoreIds($user, $organization))
                ->orderBy('name')->pluck('name', 'id')->all());
    }

    /** @param  array<string, mixed>  $input */
    protected function supplierId(Organization $organization, array $input): ?int
    {
        $id = $this->text($input, 'supplier_id');
        if ($id !== null && (! ctype_digit($id) || ! Supplier::query()->where('organization_id', $organization->getKey())->whereKey((int) $id)->exists())) {
            $this->invalid('supplier_id', 'Fournisseur inconnu.');
        }

        return $id === null ? null : (int) $id;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function supplierFilter(Organization $organization, array $input): array
    {
        return $this->selectFilter('supplier_id', 'Fournisseur', $this->supplierId($organization, $input),
            Supplier::query()->where('organization_id', $organization->getKey())->orderBy('name')->pluck('name', 'id')->all());
    }

    /**
     * The requested period, by default the organization's current month.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: string, 1: string}
     */
    protected function range(Organization $organization, array $input): array
    {
        $from = $this->date($input, 'from');
        $to = $this->date($input, 'to');
        $from ??= CarbonImmutable::parse($to ?? BusinessTime::today($organization))->startOfMonth()->toDateString();
        $to ??= CarbonImmutable::parse($from)->endOfMonth()->toDateString();
        if ($to < $from) {
            $this->invalid('to', 'La date de fin précède la date de début.');
        }

        return [$from, $to];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>
     */
    protected function rangeFilters(Organization $organization, array $input): array
    {
        [$from, $to] = $this->range($organization, $input);

        return [$this->inputFilter('from', 'Du (AAAA-MM-JJ)', $from), $this->inputFilter('to', 'Au (AAAA-MM-JJ)', $to)];
    }

    /** A stored UTC instant as the organization's calendar date. */
    protected function businessDay(Organization $organization, mixed $instant): ?string
    {
        return $instant === null ? null
            : BusinessTime::toLocal($organization, CarbonImmutable::parse((string) $instant, config('app.timezone')))->toDateString();
    }
}
