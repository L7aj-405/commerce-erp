<?php

namespace App\Http\Controllers\Procurement;

use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierConsultationStatus;
use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderRevision;
use App\Models\Supplier;
use App\Models\SupplierConsultation;
use App\Services\DocumentPdfService;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Http\Response;
use Throwable;

/**
 * PUR-04 T05 (Q-04-5): public reads of a purchasing PDF through a temporary signed link. The signature is the
 * authorisation and binds the URL to one issued revision, or one consultation and invited supplier. Parameters are plain
 * ids so that a visitor's own session never changes what the link resolves to.
 */
class SharedPurchasingDocumentController extends Controller
{
    public function purchaseOrder(int $purchaseOrder, int $revision, DocumentPdfService $documents): Response
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $order = PurchaseOrder::query()->whereKey($purchaseOrder)->firstOrFail();
        $issued = PurchaseOrderRevision::query()->where('organization_id', $order->organization_id)
            ->where('purchase_order_id', $order->getKey())->where('revision_number', $revision)->firstOrFail();
        // A cancelled order is no longer a commitment: its links stop serving.
        abort_if($order->status === PurchaseOrderStatus::Cancelled, 404);

        return $this->stream(function () use ($documents, $order, $issued) {
            $document = $documents->purchaseOrder($order, $issued);
            if ($issued->pdf_sha256 === null) {
                PurchaseOrderRevision::query()->where('organization_id', $order->organization_id)->whereKey($issued->getKey())->whereNull('pdf_sha256')->update(['pdf_sha256' => hash('sha256', $document['bytes'])]);
            }

            return $document;
        });
    }

    public function consultation(int $consultation, int $supplier, DocumentPdfService $documents): Response
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
        $record = SupplierConsultation::query()->whereKey($consultation)->firstOrFail();
        abort_if($record->status === SupplierConsultationStatus::Cancelled, 404);
        abort_unless($record->suppliers()->where('supplier_id', $supplier)->exists(), 404);
        $invited = Supplier::query()->where('organization_id', $record->organization_id)->whereKey($supplier)->firstOrFail();

        return $this->stream(fn () => $documents->supplierConsultation($record, $invited));
    }

    /** @param callable(): array{bytes:string, filename:string, mime:string} $generator */
    private function stream(callable $generator): Response
    {
        try {
            $document = $generator();
        } catch (Throwable $exception) {
            report($exception);
            abort(503, 'Document rendering is temporarily unavailable.');
        }

        return response($document['bytes'], 200, [
            'Content-Type' => $document['mime'],
            'Content-Disposition' => 'inline; filename="'.$document['filename'].'"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
