<?php

namespace App\Services\Finance\Export;

use App\Models\Organization;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The logo of the organization's current Document Profile, for internal reports (XLSX, PDF).
 *
 * The path comes from that organization's own settings and is read through the disk the profile upload writes to: never
 * from a request, a URL or the filesystem directly. A logo that is missing, unreadable, corrupted, unsupported or
 * unreasonably large yields null (the report prints the company name instead) and a log entry that names no path.
 *
 * Official documents are not concerned: they render the logo frozen in their own seller snapshot.
 */
class ReportLogoResolver
{
    private const DISK = 'public';

    private const MAX_BYTES = 5 * 1024 * 1024;

    /** Decoding costs about 4 bytes per pixel: refuse images that could exhaust the request's memory. */
    private const MAX_PIXELS = 16_000_000;

    /** Enough for a sharp print at the report's logo size. */
    private const OUTPUT_WIDTH = 1200;

    private const OUTPUT_HEIGHT = 480;

    private const TYPES = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP];

    public function resolve(Organization $organization): ?ReportLogo
    {
        $path = data_get($organization->settings, 'document_profile.logo_path');
        $path = is_string($path) ? trim($path) : '';
        if ($path === '') {
            return null;
        }
        // Only a relative object name inside the disk.
        if (str_contains($path, '://') || str_contains($path, '..') || str_contains($path, '\\') || str_starts_with($path, '/')) {
            return $this->unavailable($organization, 'invalid_path');
        }

        try {
            $disk = Storage::disk(self::DISK);
            if (! $disk->exists($path)) {
                return $this->unavailable($organization, 'missing');
            }
            if ($disk->size($path) > self::MAX_BYTES) {
                return $this->unavailable($organization, 'too_large');
            }
            $bytes = $disk->get($path);
            if (! is_string($bytes) || $bytes === '') {
                return $this->unavailable($organization, 'unreadable');
            }

            return $this->decode($organization, $bytes);
        } catch (Throwable $exception) {
            // The message of a storage or decoder error may contain the private path: only its class is logged.
            return $this->unavailable($organization, 'error:'.$exception::class);
        }
    }

    private function decode(Organization $organization, string $bytes): ?ReportLogo
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info[2], self::TYPES, true) || $info[0] < 1 || $info[1] < 1) {
            return $this->unavailable($organization, 'unsupported');
        }
        if ($info[0] * $info[1] > self::MAX_PIXELS) {
            return $this->unavailable($organization, 'too_large');
        }
        // False for a corrupted file, or a format this PHP build cannot decode (WebP without GD WebP support).
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return $this->unavailable($organization, 'undecodable');
        }

        [$width, $height] = [imagesx($source), imagesy($source)];
        // Pixel geometry, not money.
        $scale = min(1, self::OUTPUT_WIDTH / $width, self::OUTPUT_HEIGHT / $height);
        $targetWidth = max(1, (int) floor($width * $scale));
        $targetHeight = max(1, (int) floor($height * $scale));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 255, 255, 255, 127));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        $written = imagepng($target);
        $png = (string) ob_get_clean();

        return $written && $png !== '' ? new ReportLogo($png, $targetWidth, $targetHeight) : $this->unavailable($organization, 'unencodable');
    }

    private function unavailable(Organization $organization, string $reason): null
    {
        Log::warning('Report logo unavailable, the company name is printed instead.', [
            'organization_id' => $organization->getKey(), 'reason' => $reason,
        ]);

        return null;
    }
}
