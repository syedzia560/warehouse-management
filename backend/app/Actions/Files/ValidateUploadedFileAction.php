<?php

namespace App\Actions\Files;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ValidateUploadedFileAction
{
    /**
     * Validate an uploaded file and prepare normalized metadata + binary content.
     *
     * @return array{
     *     original_name: string,
     *     stored_name: string,
     *     mime_type: string,
     *     size_bytes: int,
     *     sha256: string,
     *     contents: string
     * }
     */
    public function execute(UploadedFile $file, string $referencePrefix = 'FILE'): array
    {
        if (! $file->isValid()) {
            throw ValidationException::withMessages([
                'files' => 'One of the selected files failed to upload. Please try again.',
            ]);
        }

        $maxBytes = (int) config('google_drive.max_file_size_kb', 10240) * 1024;
        $size = (int) $file->getSize();
        if ($size <= 0 || $size > $maxBytes) {
            throw ValidationException::withMessages([
                'files' => 'Each file must be between 1 byte and '.intdiv($maxBytes, 1024 * 1024).' MB.',
            ]);
        }

        $ext = strtolower($file->getClientOriginalExtension());
        $allowedExt = config('google_drive.allowed_extensions', []);
        if (! in_array($ext, $allowedExt, true)) {
            throw ValidationException::withMessages([
                'files' => 'Unsupported file type (.'.$ext.'). Allowed: '.implode(', ', $allowedExt).'.',
            ]);
        }

        $mime = strtolower((string) ($file->getMimeType() ?: $file->getClientMimeType()));
        $allowedMimes = config('google_drive.allowed_mimes', []);
        if ($mime !== '' && ! in_array($mime, $allowedMimes, true)) {
            throw ValidationException::withMessages([
                'files' => 'Unsupported file MIME type ('.$mime.').',
            ]);
        }

        $realPath = $file->getRealPath();
        $contents = $realPath ? file_get_contents($realPath) : false;
        if ($contents === false) {
            throw ValidationException::withMessages([
                'files' => 'Could not read the uploaded file contents.',
            ]);
        }

        $originalName = mb_substr(basename($file->getClientOriginalName()), 0, 200);
        $baseName = pathinfo($originalName, PATHINFO_FILENAME);
        $safeBase = Str::slug(mb_substr($baseName, 0, 60), '_');
        if ($safeBase === '') {
            $safeBase = 'document';
        }
        $safePrefix = preg_replace('/[^A-Za-z0-9_-]+/', '_', $referencePrefix) ?: 'FILE';
        $safePrefix = trim($safePrefix, '_');
        $storedName = $safePrefix.'_'.$safeBase.'_'.Str::lower(Str::random(6)).'.'.$ext;

        return [
            'original_name' => $originalName,
            'stored_name' => mb_substr($storedName, 0, 240),
            'mime_type' => $mime ?: 'application/octet-stream',
            'size_bytes' => $size,
            'sha256' => hash('sha256', $contents),
            'contents' => $contents,
        ];
    }
}
