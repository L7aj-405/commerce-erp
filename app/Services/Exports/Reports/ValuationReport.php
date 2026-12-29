<?php

namespace App\Services\Exports\Reports;

use App\Models\Organization;
use App\Models\User;
use App\Services\Inventory\Valuation\InventoryValuationQuery;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Support\Facades\DB;

/** PUR-06: the valuation exports — same permissions and same queries as the screens, Production only. */
abstract class ValuationReport extends BaseReport
{
    public function __construct(protected readonly InventoryValuationQuery $valuation) {}

    public function allows(User $user, Organization $organization): bool
    {
        return ! app(SandboxContext::class)->isSandbox()
            && $user->hasPermission($organization, 'inventory.valuation.view')
            && $user->hasPermission($organization, 'product_cost.view');
    }

    /** @return array{from: ?string, to: ?string} */
    protected function range(array $input): array
    {
        $from = $this->date($input, 'from');
        $to = $this->date($input, 'to');
        if ($from !== null && $to !== null && $to < $from) {
            $this->invalid('to', 'La date de fin précède la date de début.');
        }

        return ['from' => $from, 'to' => $to];
    }

    protected function ownedId(array $input, string $key, string $table, Organization $organization, string $message): ?int
    {
        $id = $this->text($input, $key);
        if ($id !== null && (! ctype_digit($id) || ! DB::table($table)->where('organization_id', $organization->getKey())->where('id', (int) $id)->exists())) {
            $this->invalid($key, $message);
        }

        return $id === null ? null : (int) $id;
    }
}
