<?php

namespace App\Actions\Procurement;

use App\Actions\Procurement\Concerns\ManagesProcurementAttachments;
use App\Models\Organization;
use App\Models\ProcurementAttachment;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Procurement\ProcurementAttachmentTargets;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * PUR-04 T06 (R-09): stores a file of a purchasing document on the private disk under a random key, with the safety
 * rules of the supplier-invoice attachments: type decided from the file CONTENT, size and count limits, the same file
 * once per document, and no stored file without its row.
 */
class AttachProcurementFileAction
{
    use ManagesProcurementAttachments;

    public function __construct(private readonly AuditLogger $audit, private readonly ProcurementAttachmentTargets $targets) {}

    public function execute(User $actor, Organization $organization, string $type, int $id, UploadedFile $file): ProcurementAttachment
    {
        $this->authorizeAttachments($actor, $organization);
        $target = $this->targets->resolve($organization, $type, $id);
        $store = $this->assertAttachmentStore($actor, $organization, $this->targets->storeId($target));

        $mime = $this->validatedMime($file);
        $extension = (string) config("procurement.attachments.mime_types.{$mime}");
        $hash = (string) hash_file('sha256', $file->getRealPath());
        $disk = (string) config('procurement.attachments.disk', 'local');
        $stored = null;

        try {
            return DB::transaction(function () use ($actor, $organization, $type, $id, $file, $store, $mime, $extension, $hash, $disk, &$stored) {
                // The document is locked so that concurrent uploads cannot pass the count and duplicate checks together.
                $locked = $this->targets->resolve($organization, $type, $id, lock: true);
                $existing = ProcurementAttachment::query()->where('organization_id', $organization->getKey())
                    ->where('attachable_type', $type)->where('attachable_id', $id);
                if ((clone $existing)->count() >= (int) config('procurement.attachments.max_files', 20)) {
                    throw ValidationException::withMessages(['file' => 'Nombre maximal de pièces jointes atteint pour ce document.']);
                }
                if ((clone $existing)->where('sha256', $hash)->exists()) {
                    throw ValidationException::withMessages(['file' => 'Ce fichier est déjà joint à ce document.']);
                }

                $path = $file->storeAs(
                    "procurement/{$organization->getKey()}/{$type}/{$id}",
                    Str::lower((string) Str::ulid()).'.'.$extension,
                    $disk,
                );
                if ($path === false) {
                    throw new \RuntimeException('Procurement attachment could not be stored.');
                }
                $stored = $path;

                $attachment = new ProcurementAttachment;
                $attachment->organization_id = $organization->getKey();
                $attachment->attachable_type = $type;
                $attachment->attachable_id = $id;
                $attachment->disk = $disk;
                $attachment->storage_key = $path;
                $attachment->original_name = $this->displayName($file, $extension);
                $attachment->mime = $mime;
                $attachment->size_bytes = (int) $file->getSize();
                $attachment->sha256 = $hash;
                $attachment->uploaded_by_user_id = $actor->getKey();
                $attachment->save();

                $this->audit->record('procurement_attachment.added', $actor, $organization, $store, $locked, newValues: [
                    'attachment_id' => $attachment->getKey(), 'file_name' => $attachment->original_name, 'mime' => $mime,
                    'size_bytes' => $attachment->size_bytes, 'sha256' => $hash,
                ]);

                return $attachment;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $this->discard($disk, $stored);
            throw ValidationException::withMessages(['file' => 'Ce fichier est déjà joint à ce document.']);
        } catch (Throwable $exception) {
            $this->discard($disk, $stored);
            throw $exception;
        }
    }

    /** Content-sniffed MIME (never the client one), size and allowlist checks. */
    private function validatedMime(UploadedFile $file): string
    {
        if (! $file->isValid() || $file->getRealPath() === false) {
            throw ValidationException::withMessages(['file' => 'Le fichier n’a pas pu être téléversé.']);
        }
        if ($file->getSize() > (int) config('procurement.attachments.max_kb', 10240) * 1024) {
            throw ValidationException::withMessages(['file' => 'Le fichier dépasse la taille maximale autorisée.']);
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? (string) finfo_file($finfo, $file->getRealPath()) : '';
        if (! array_key_exists($mime, (array) config('procurement.attachments.mime_types'))) {
            throw ValidationException::withMessages(['file' => 'Type de fichier non autorisé (PDF, JPEG, PNG ou WebP uniquement).']);
        }

        return $mime;
    }

    /** Display-only: path components and control characters removed, 255 characters at most. */
    private function displayName(UploadedFile $file, string $extension): string
    {
        $name = basename(str_replace('\\', '/', mb_scrub($file->getClientOriginalName())));
        $name = mb_substr(trim((string) preg_replace('/\p{C}+/u', '', $name)), 0, 255);

        // A name with no ASCII transliteration cannot be sent in Content-Disposition.
        return trim(str_replace('%', '', Str::ascii($name)), ' .') !== '' ? $name : 'document.'.$extension;
    }

    private function discard(string $disk, ?string $path): void
    {
        if ($path !== null) {
            Storage::disk($disk)->delete($path);
        }
    }
}
