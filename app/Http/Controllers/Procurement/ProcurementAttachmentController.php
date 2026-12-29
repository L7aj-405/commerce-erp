<?php

namespace App\Http\Controllers\Procurement;

use App\Actions\Procurement\AttachProcurementFileAction;
use App\Actions\Procurement\RemoveProcurementAttachmentAction;
use App\Http\Controllers\Controller;
use App\Models\ProcurementAttachment;
use App\Services\ActiveTenantContext;
use App\Services\Sandbox\SandboxContext;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProcurementAttachmentController extends Controller implements HasMiddleware
{
    /** Purchasing attachments are live-only: Test Mode answers 404. */
    public static function middleware(): array
    {
        return [function (Request $request, Closure $next) {
            abort_if(app(SandboxContext::class)->isSandbox(), 404);

            return $next($request);
        }];
    }

    public function __construct(private readonly ActiveTenantContext $context) {}

    public function store(Request $request, string $type, int $id, AttachProcurementFileAction $action): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:'.(int) config('procurement.attachments.max_kb', 10240)]]);
        $action->execute($request->user(), $this->context->organizationOrFail(), $type, $id, $request->file('file'));

        return back()->with('success', 'Pièce jointe ajoutée.');
    }

    public function destroy(Request $request, ProcurementAttachment $attachment, RemoveProcurementAttachmentAction $action): RedirectResponse
    {
        $action->execute($request->user(), $this->context->organizationOrFail(), $attachment);

        return back()->with('success', 'Pièce jointe retirée.');
    }

    /** Authorized stream: no public URL. */
    public function show(Request $request, ProcurementAttachment $attachment): StreamedResponse
    {
        $this->authorize('view', $attachment);
        $disk = Storage::disk($attachment->disk);
        abort_unless($disk->exists($attachment->storage_key), 404);

        return $disk->response($attachment->storage_key, $attachment->original_name, [
            'Content-Type' => $attachment->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ], 'inline');
    }
}
