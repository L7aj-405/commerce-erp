<?php

namespace Tests\Feature\Procurement;

use App\Actions\Procurement\ChangeProcurementSupplierAction;
use App\Actions\Procurement\CreateProcurementAction;
use App\Actions\Procurement\CreatePurchaseOrderFromProcurementRequirementsAction;
use App\Enums\SupplierAvailabilityStatus;
use App\Enums\SupplierProcurementStatus;
use App\Models\AuditLog;
use App\Models\Organization;
use App\Models\PurchaseOrder;
use App\Models\SalesOrderProcurement;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\QuotationTestCase;

/** PUR-02 P-03 (RT-04, RT-05): supplier change keeps the requirement orderable; diagnostic and single-id restore. */
class ProcurementSupplierChangePur02Test extends QuotationTestCase
{
    private User $owner;

    private Organization $organization;

    private Supplier $mifa;

    private Supplier $other;

    private SalesOrderProcurement $requirement;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        $this->organization = $this->createOrganization($this->owner);
        $store = $this->createStore($this->organization, $this->owner);
        $warehouse = $this->createWarehouse($this->organization);
        $tax = $this->createTaxRate($this->organization, 'TVA 20', '20.0000');
        $variant = $this->createProduct($this->organization, 'Cordial XLR', 'COR-XLR', ['default_sale_price' => '100.0000', 'tax_rate_id' => $tax->id])->variants->firstOrFail();
        $this->activate($this->owner, $this->organization, $store);
        $this->mifa = $this->supplier('MIFA');
        $this->other = $this->supplier('Autre fournisseur');

        $order = $this->createDraftOrder($this->owner, $this->organization, $store, null);
        $line = $this->addCatalogLine($this->owner, $order, $variant, $warehouse, ['quantity' => '2']);
        $this->requirement = app(CreateProcurementAction::class)->execute($this->owner, $order->fresh(), $line->fresh(), $this->mifa, ['quantity' => '2']);
    }

    public function test_after_a_supplier_change_the_requirement_is_orderable_from_the_new_supplier(): void
    {
        $changed = app(ChangeProcurementSupplierAction::class)->execute($this->owner, $this->requirement->fresh(), $this->other);

        $this->assertSame(SupplierProcurementStatus::SupplierConfirmed, $changed->status);
        $this->assertSame(SupplierAvailabilityStatus::ConfirmedAvailable, $changed->supplier_availability_status);
        $this->assertSame($this->owner->id, $changed->confirmed_by_user_id);
        $this->assertNull($changed->supplier_reference);

        $purchaseOrder = app(CreatePurchaseOrderFromProcurementRequirementsAction::class)
            ->execute($this->owner, $this->organization, $this->other, [$this->requirement->id]);

        $this->assertSame($this->other->id, $purchaseOrder->supplier_id);
        $this->assertSame(SupplierProcurementStatus::Ordered, $this->requirement->fresh()->status);
    }

    public function test_the_diagnostic_lists_stranded_requirements_and_writes_nothing(): void
    {
        $this->strand();
        $before = $this->requirement->fresh()->getAttributes();
        $audits = AuditLog::query()->count();

        $this->assertSame(0, Artisan::call('procurement:diagnose-stranded-requirements', ['--organization' => $this->organization->id]));
        $this->assertStringContainsString($this->requirement->procurement_number, Artisan::output());

        $this->assertSame(0, Artisan::call('procurement:diagnose-stranded-requirements', ['--organization' => $this->organization->id + 1]));
        $this->assertStringNotContainsString($this->requirement->procurement_number, Artisan::output());

        $this->assertSame($before, $this->requirement->fresh()->getAttributes());
        $this->assertSame($audits, AuditLog::query()->count());
    }

    public function test_the_restore_is_a_dry_run_by_default(): void
    {
        $this->strand();
        $audits = AuditLog::query()->count();

        $this->artisan('procurement:restore-requirement', ['id' => $this->requirement->id, '--organization' => $this->organization->id])->assertExitCode(0);

        $this->assertSame(SupplierProcurementStatus::PendingSupplier, $this->requirement->fresh()->status);
        $this->assertSame($audits, AuditLog::query()->count());
    }

    public function test_apply_without_a_reason_is_refused(): void
    {
        $this->strand();

        $this->artisan('procurement:restore-requirement', ['id' => $this->requirement->id, '--organization' => $this->organization->id, '--apply' => true])->assertExitCode(2);

        $this->assertSame(SupplierProcurementStatus::PendingSupplier, $this->requirement->fresh()->status);
        $this->assertSame(0, $this->restoreAudits());
    }

    public function test_apply_restores_the_single_requirement_once_and_audits_it(): void
    {
        $this->strand();
        $arguments = ['id' => $this->requirement->id, '--organization' => $this->organization->id, '--apply' => true, '--reason' => 'Validé par le propriétaire', '--actor' => $this->owner->email];

        $this->artisan('procurement:restore-requirement', $arguments)->assertExitCode(0);
        $this->artisan('procurement:restore-requirement', $arguments)->assertExitCode(0);

        $restored = $this->requirement->fresh();
        $this->assertSame(SupplierProcurementStatus::SupplierConfirmed, $restored->status);
        $this->assertSame(SupplierAvailabilityStatus::ConfirmedAvailable, $restored->supplier_availability_status);
        $this->assertSame(1, $this->restoreAudits());
        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    public function test_the_restore_requires_an_explicit_organization(): void
    {
        $this->strand();

        $this->artisan('procurement:restore-requirement', ['id' => $this->requirement->id, '--apply' => true, '--reason' => 'test', '--actor' => $this->owner->email])->assertExitCode(2);

        $this->assertSame(SupplierProcurementStatus::PendingSupplier, $this->requirement->fresh()->status);
        $this->assertSame(0, $this->restoreAudits());
    }

    public function test_the_restore_cannot_reach_a_requirement_of_another_organization(): void
    {
        $this->strand();
        $intruder = User::factory()->create();
        $other = $this->createOrganization($intruder, 'Other organization');

        // Preview and apply through the other organization: the requirement is not found there, nothing changes.
        $this->artisan('procurement:restore-requirement', ['id' => $this->requirement->id, '--organization' => $other->id])->assertExitCode(1);
        $this->artisan('procurement:restore-requirement', ['id' => $this->requirement->id, '--organization' => $other->id, '--apply' => true, '--reason' => 'test', '--actor' => $intruder->email])->assertExitCode(1);

        $this->assertSame(SupplierProcurementStatus::PendingSupplier, $this->requirement->fresh()->status);
        $this->assertSame(0, $this->restoreAudits());
    }

    public function test_apply_is_refused_when_the_supplier_is_inactive(): void
    {
        $this->strand();
        $this->mifa->active = false;
        $this->mifa->save();

        $this->artisan('procurement:restore-requirement', ['id' => $this->requirement->id, '--organization' => $this->organization->id, '--apply' => true, '--reason' => 'test', '--actor' => $this->owner->email])->assertExitCode(1);

        $this->assertSame(SupplierProcurementStatus::PendingSupplier, $this->requirement->fresh()->status);
        $this->assertSame(0, $this->restoreAudits());
    }

    /** The state the former supplier change left behind. */
    private function strand(): void
    {
        $requirement = $this->requirement->fresh();
        $requirement->status = SupplierProcurementStatus::PendingSupplier;
        $requirement->supplier_availability_status = SupplierAvailabilityStatus::PendingConfirmation;
        $requirement->save();
    }

    private function restoreAudits(): int
    {
        return AuditLog::query()->where('event', 'procurement.requirement_restored')->where('auditable_id', $this->requirement->id)->count();
    }

    private function supplier(string $name): Supplier
    {
        $supplier = new Supplier;
        $supplier->organization_id = $this->organization->id;
        $supplier->name = $name;
        $supplier->active = true;
        $supplier->save();

        return $supplier;
    }
}
