<?php

namespace App\Services;

use App\Models\Visit;
use App\Models\VisitImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ImageService
{
    /**
     * Store an uploaded image for a visit. Replaces any existing image
     * of the same type (the visit_id+type pair is unique in DB).
     */
    public function storeForVisit(Visit $visit, string $type, UploadedFile $file): VisitImage
    {
        $hash      = hash_file('sha256', $file->getRealPath());
        $extension = $this->safeExtension($file);
        $filename  = Str::uuid()->toString().'.'.$extension;
        $directory = 'visitors/'.$visit->id;
        $path      = $file->storeAs($directory, $filename, 'local');

        $existing = VisitImage::where('visit_id', $visit->id)
            ->where('type', $type)
            ->first();

        if ($existing) {
            Storage::disk('local')->delete($existing->file_path);
            $existing->update([
                'file_path' => $path,
                'file_hash' => $hash,
            ]);

            return $existing;
        }

        return VisitImage::create([
            'visit_id'  => $visit->id,
            'type'      => $type,
            'file_path' => $path,
            'file_hash' => $hash,
        ]);
    }

    /**
     * Store a sample image of an unreadable document on the private disk and
     * return its path. Same disk and layout as visit images: never public, only
     * readable through an authenticated endpoint. `$side` (front|back) prefixes
     * the filename so both sides can live under the same report folder.
     */
    public function storeOcrSample(string $failedDocumentId, UploadedFile $file, string $side = 'front'): string
    {
        $extension = $this->safeExtension($file);
        $filename  = $side.'-'.Str::uuid()->toString().'.'.$extension;

        return $file->storeAs('ocr-failed/'.$failedDocumentId, $filename, 'local');
    }

    /**
     * Extension derived from the file's actual bytes. The name sent by the
     * client is never used: it could be anything (.html, .pht…) even when the
     * content is a genuine image.
     */
    private function safeExtension(UploadedFile $file): string
    {
        return match ($file->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png'  => 'png',
            'image/webp' => 'webp',
            default      => throw new \InvalidArgumentException('Unsupported image type.'),
        };
    }
}
