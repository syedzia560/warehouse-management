<?php

namespace App\Services\Storage;

use App\Contracts\FileStorageGateway;
use App\Models\StoredFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class LocalFileStorageGateway implements FileStorageGateway
{
    public function upload(string $folderPath, string $storedName, string $contents, string $mimeType): array
    {
        $cleanFolder = trim(str_replace('\\', '/', $folderPath), '/');
        $relativePath = 'attachments/'.$cleanFolder.'/'.$storedName;
        $stored = Storage::disk('local')->put($relativePath, $contents);
        if (! $stored) {
            throw new RuntimeException('Failed to store attachment on local disk.');
        }

        return [
            'disk' => 'local',
            'file_path' => $relativePath,
            'drive_file_id' => null,
            'drive_folder_id' => null,
            'drive_web_view_link' => null,
        ];
    }

    public function read(StoredFile $file): string
    {
        if (! Storage::disk('local')->exists($file->file_path)) {
            throw new RuntimeException('Attachment file not found on disk.');
        }

        $contents = Storage::disk('local')->get($file->file_path);
        if ($contents === null) {
            throw new RuntimeException('Could not read attachment file from disk.');
        }

        return $contents;
    }

    public function delete(StoredFile $file): void
    {
        if ($file->file_path && Storage::disk('local')->exists($file->file_path)) {
            Storage::disk('local')->delete($file->file_path);
        }
    }
}
