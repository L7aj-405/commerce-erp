<?php

namespace App\Http\Controllers\Procurement;

use App\Actions\Procurement\IssuePurchaseOrderRevisionAction;
use App\Actions\Procurement\SendPurchaseOrderEmailAction;
use App\Actions\Procurement\SendSupplierConsultationEmailAction;
use App\Actions\Procurement\SharePurchasingDocumentLinkAction;
use App\Enums\SupplierCommunicationChannel;
use App\Exceptions\Mail\OrganizationMailDeliveryException;
use App\Exceptions\Mail\OrganizationMailNotConfiguredException;
use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderRevision;
use App\Models\Supplier;
use App\Models\SupplierCommunication;
use App\Models\SupplierConsultation;
use App\Policies\PurchaseOrderPolicy;
use App\Services\ActiveTenantContext;
use App\Services\DocumentPdfService;
use App\Services\Sandbox\SandboxContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** PUR-04 T04: purchasing documents (purchase-order PDF and revisions, request for quotation). Live-only. */
class PurchaseOrderDocumentController extends Controller
{
    public function pdf(PurchaseOrder $purchaseOrder, DocumentPdfService $documents): Response
    {
        $this->abortInSandbox();
        $this->authorize('view', $purchaseOrder);

        return $this->stream(fn () => $documents->purchaseOrder($purchaseOrder));
    }

    public function revisionPdf(Request $request, PurchaseOrder $purchaseOrder, int $revision, DocumentPdfService $documents): Response
    {
        $this->abortInSandbox();
        $this->authorize('view', $purchaseOrder);
        $issued = PurchaseOrderRevision::query()->where('organization_id', $purchaseOrder->organization_id)
            ->where('purchase_order_id', $purchaseOrder->getKey())->where('revision_number', $revision)->firstOrFail();
        $bytes = null;
        $response = $this->stream(function () use ($documents, $purchaseOrder, $issued, &$bytes) {
            $document = $documents->purchaseOrder($purchaseOrder, $issued);
            $bytes = $document['bytes'];

            return $document;
        });
        // A revision issued automatically at placement gets its PDF hash from its first generation (write-once).
        if ($issued->pdf_sha256 === null && $bytes !== null) {
            PurchaseOrderRevision::query()->where('organization_id', $purchaseOrder->organization_id)->whereKey($issued->getKey())->whereNull('pdf_sha256')->update(['pdf_sha256' => hash('sha256', $bytes)]);
        }

        (new SupplierCommunication)->forceFill([
            'organization_id' => $purchaseOrder->organization_id,
            'supplier_id' => $purchaseOrder->supplier_id,
            'channel' => SupplierCommunicationChannel::Download,
            'document_type' => 'purchase_order',
            'document_id' => $purchaseOrder->getKey(),
            'revision_number' => $issued->revision_number,
            'status' => 'generated',
            'sent_by_user_id' => $request->user()->getKey(),
            'occurred_at' => now(),
        ])->save();

        return $response;
    }

    public function issueRevision(Request $request, PurchaseOrder $purchaseOrder, IssuePurchaseOrderRevisionAction $action): RedirectResponse
    {
        $this->authorize('view', $purchaseOrder);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        $revision = $action->execute($request->user(), $purchaseOrder, $data['reason'] ?? null);

        return back()->with('success', "Révision {$revision->revision_number} de la commande fournisseur émise.");
    }

    /** ?supplier_id= addresses the document to one of the invited suppliers. */
    public function consultationPdf(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation, DocumentPdfService $documents): Response
    {
        $this->abortInSandbox();
        $organization = $context->organizationOrFail();
        abort_unless((int) $consultation->organization_id === (int) $organization->getKey(), 404);
        abort_unless($request->user()->hasPermission($organization, 'procurement.view'), 403);
        $storeIds = PurchaseOrderPolicy::visibleStoreIds($request->user(), $organization);
        abort_unless($storeIds === null || in_array((int) $consultation->store_id, $storeIds, true), 404);

        $data = $request->validate(['supplier_id' => ['nullable', 'integer']]);
        $supplier = null;
        if (isset($data['supplier_id'])) {
            abort_unless($consultation->suppliers()->where('supplier_id', $data['supplier_id'])->exists(), 404);
            $supplier = Supplier::query()->where('organization_id', $organization->getKey())->findOrFail($data['supplier_id']);
        }

        return $this->stream(fn () => $documents->supplierConsultation($consultation, $supplier));
    }

    public function email(Request $request, PurchaseOrder $purchaseOrder, SendPurchaseOrderEmailAction $action): RedirectResponse
    {
        $this->authorize('view', $purchaseOrder);
        $data = $request->validate($this->emailRules());

        return $this->sendEmail(fn () => $action->execute($request->user(), $purchaseOrder, $data, $data['subject'] ?? null, $data['message'] ?? null));
    }

    public function whatsapp(Request $request, PurchaseOrder $purchaseOrder, SharePurchasingDocumentLinkAction $action): JsonResponse
    {
        $this->abortInSandbox();
        $this->authorize('view', $purchaseOrder);

        return response()->json($action->purchaseOrder($request->user(), $purchaseOrder));
    }

    public function consultationEmail(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation, SendSupplierConsultationEmailAction $action): RedirectResponse
    {
        $this->assertConsultationVisible($request, $context, $consultation);
        $data = $request->validate(['supplier_id' => ['required', 'integer'], ...$this->emailRules()]);

        return $this->sendEmail(fn () => $action->execute($request->user(), $consultation, (int) $data['supplier_id'], $data, $data['subject'] ?? null, $data['message'] ?? null));
    }

    public function consultationWhatsapp(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation, SharePurchasingDocumentLinkAction $action): JsonResponse
    {
        $this->assertConsultationVisible($request, $context, $consultation);
        $data = $request->validate(['supplier_id' => ['required', 'integer']]);

        return response()->json($action->consultation($request->user(), $consultation, (int) $data['supplier_id']));
    }

    private function assertConsultationVisible(Request $request, ActiveTenantContext $context, SupplierConsultation $consultation): void
    {
        $this->abortInSandbox();
        $organization = $context->organizationOrFail();
        abort_unless((int) $consultation->organization_id === (int) $organization->getKey(), 404);
        abort_unless($request->user()->hasPermission($organization, 'procurement.view'), 403);
        $storeIds = PurchaseOrderPolicy::visibleStoreIds($request->user(), $organization);
        abort_unless($storeIds === null || in_array((int) $consultation->store_id, $storeIds, true), 404);
    }

    /** @return array<string, list<string>> */
    private function emailRules(): array
    {
        return [
            'email' => ['nullable', 'email:rfc', 'max:254'],
            'to' => ['nullable', 'array'],
            'cc' => ['nullable', 'array'],
            'bcc' => ['nullable', 'array'],
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** @param callable(): SupplierCommunication $send */
    private function sendEmail(callable $send): RedirectResponse
    {
        try {
            $communication = $send();
        } catch (OrganizationMailNotConfiguredException $exception) {
            return back()->withErrors(['email' => $exception->getMessage()])->with('mailNotConfigured', true);
        } catch (OrganizationMailDeliveryException $exception) {
            return back()->withErrors(['email' => $exception->getMessage()]);
        } catch (ValidationException|HttpExceptionInterface $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return back()->withErrors(['email' => 'Le document n\'a pas pu être envoyé. Réessayez.']);
        }

        return back()->with('success', $communication->status === 'simulated'
            ? 'EMAIL TEST — NON ENVOYÉ : envoi simulé, aucun e-mail réel n’a été expédié.'
            : 'Document envoyé par e-mail.');
    }

    private function abortInSandbox(): void
    {
        abort_if(app(SandboxContext::class)->isSandbox(), 404);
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
