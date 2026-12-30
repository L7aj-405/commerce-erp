<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * PUR-04 T08: canonical lock order of the consultation and revision paths, checked on the source like the PUR-03 guards:
 * consultation → its lines → quotations → quotation lines (position 3) → purchase requests (position 3, after the
 * consultation) → purchase orders created afterwards; a revision issue locks the purchase order, then its lines.
 */
class PurchasingLockOrderPur04Test extends TestCase
{
    /** @param list<string> $needles in the order their first occurrence must appear */
    private function assertOrdered(string $file, array $needles): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/'.$file);
        $previous = -1;
        foreach ($needles as $needle) {
            $position = strpos($source, $needle, $previous + 1);
            $this->assertNotFalse($position, "{$file}: '{$needle}' not found after the previous lock.");
            $previous = $position;
        }
    }

    public function test_a_consultation_is_locked_before_its_lines_quotations_and_quotation_lines(): void
    {
        $this->assertOrdered('Actions/Procurement/Concerns/ManagesSupplierConsultations.php', [
            '$consultation = SupplierConsultation::query()', '$lines = SupplierConsultationLine::query()',
            '$quotations = SupplierQuotation::query()', 'SupplierQuotationLine::query()',
        ]);
    }

    public function test_a_conversion_locks_the_consultation_then_purchase_requests_before_creating_orders(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Actions/Procurement/Consultations/AwardSupplierConsultationAction.php');
        $convert = strpos($source, 'public function convert(');
        $this->assertNotFalse($convert);
        $consultation = strpos($source, '$this->lockConsultation(', $convert);
        $requests = strpos($source, 'PurchaseRequest::query()', $convert);
        $create = strpos($source, '$this->createPurchaseOrder->execute(', $convert);
        $this->assertNotFalse($consultation);
        $this->assertNotFalse($requests);
        $this->assertNotFalse($create);
        $this->assertLessThan($requests, $consultation, 'The consultation is locked before the purchase requests.');
        $this->assertLessThan($create, $requests, 'Purchase requests are locked before any purchase order is created.');
    }

    public function test_a_revision_issue_locks_the_order_then_its_lines(): void
    {
        $this->assertOrdered('Actions/Procurement/IssuePurchaseOrderRevisionAction.php', [
            '$order = PurchaseOrder::query()', '$lines = PurchaseOrderLine::query()', 'PurchaseOrderRevision::query()',
        ]);
    }

    public function test_placement_issues_the_revision_inside_the_transition_locks_without_rendering(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Actions/Procurement/Concerns/TransitionsPurchaseOrders.php');
        $this->assertStringContainsString("execute(\$actor, \$purchaseOrder, 'Commande passée au fournisseur', automatic: true)", $source);
        $issue = (string) file_get_contents(dirname(__DIR__, 3).'/app/Actions/Procurement/IssuePurchaseOrderRevisionAction.php');
        $this->assertMatchesRegularExpression('/if \(! \$automatic\) \{\s+\$revision->pdf_sha256 = /', $issue, 'An automatic issue never renders a PDF inside the caller\'s locks.');
    }
}
