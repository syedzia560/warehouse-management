<?php

namespace App\Services\GoogleDrive;

use App\Contracts\FileStorageGateway;
use App\Models\StoredFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class GoogleDriveGateway implements FileStorageGateway
{
    public function __construct(
        private GoogleDriveTokenManager $tokens,
        private GoogleDriveFolderResolver $folders,
    ) {}

    public function upload(string $folderPath, string $storedName, string $contents, string $mimeType): array
    {
        $resolved = $this->folders->resolve($folderPath);
        $folderId = $resolved['folder_id'];
        $token = $this->tokens->accessToken();

        $boundary = 'hides-erp-'.Str::random(24);
        $metadata = json_encode([
            'name' => $storedName,
            'parents' => [$folderId],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $body = "--{$boundary}\r\n"
            ."Content-Type: application/json; charset=UTF-8\r\n\r\n"
            .$metadata."\r\n"
            ."--{$boundary}\r\n"
            ."Content-Type: {$mimeType}\r\n\r\n"
            .$contents."\r\n"
            ."--{$boundary}--";

        $response = Http::withToken($token)
            ->timeout(60)
            ->withBody($body, 'multipart/related; boundary='.$boundary)
            ->post('https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart&fields=id,name,parents,webViewLink&supportsAllDrives=true');

        if (! $response->successful()) {
            throw new RuntimeException('Failed to upload file to Google Drive (HTTP '.$response->status().').');
        }

        $fileId = (string) $response->json('id', '');
        if ($fileId === '') {
            throw new RuntimeException('Google Drive upload did not return a file ID.');
        }

        return [
            'disk' => 'google_drive',
            'file_path' => $resolved['logical_path'].'/'.$storedName,
            'drive_file_id' => $fileId,
            'drive_folder_id' => $folderId,
            'drive_web_view_link' => $response->json('webViewLink') ? (string) $response->json('webViewLink') : null,
        ];
    }

    public function read(StoredFile $file): string
    {
        if (! $file->drive_file_id) {
            throw new RuntimeException('Stored file is missing its Google Drive file ID.');
        }

        $token = $this->tokens->accessToken();
        $response = Http::withToken($token)
            ->timeout(60)
            ->get('https://www.googleapis.com/drive/v3/files/'.rawurlencode($file->drive_file_id), [
                'alt' => 'media',
                'supportsAllDrives' => 'true',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Failed to read file from Google Drive (HTTP '.$response->status().').');
        }

        return $response->body();
    }

    public function delete(StoredFile $file): void
    {
        if (! $file->drive_file_id) {
            return;
        }

        $token = $this->tokens->accessToken();
        $response = Http::withToken($token)
            ->timeout(30)
            ->delete('https://www.googleapis.com/drive/v3/files/'.rawurlencode($file->drive_file_id).'?supportsAllDrives=true');

        if (! $response->successful() && $response->status() !== 404) {
            throw new RuntimeException('Failed to permanently delete file from Google Drive (HTTP '.$response->status().').');
        }
    }
}
