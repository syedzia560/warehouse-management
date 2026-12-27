<?php

namespace App\Services\GoogleDrive;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GoogleDriveFolderResolver
{
    public function __construct(
        private GoogleDriveTokenManager $tokens,
    ) {}

    /**
     * Resolve or create a nested folder path in Google Drive.
     *
     * @return array{folder_id: string, logical_path: string}
     */
    public function resolve(string $folderPath): array
    {
        $configuredRootId = trim((string) config('google_drive.root_folder_id'));
        $rootFolderName = $this->sanitizeSegment((string) config('google_drive.root_folder_name', 'Warehouse_Management_Documents'));

        $segments = array_values(array_filter(
            array_map(fn (string $part) => $this->sanitizeSegment($part), explode('/', str_replace('\\', '/', $folderPath))),
            fn (string $part) => $part !== '',
        ));

        if ($configuredRootId !== '') {
            $parentId = $configuredRootId;
            $logicalSegments = $segments;
        } else {
            $parentId = 'root';
            $logicalSegments = [$rootFolderName, ...$segments];
        }

        $token = $this->tokens->accessToken();

        foreach ($logicalSegments as $segment) {
            $parentId = $this->findOrCreateFolder($token, $parentId, $segment);
        }

        return [
            'folder_id' => $parentId,
            'logical_path' => implode('/', $logicalSegments),
        ];
    }

    private function findOrCreateFolder(string $token, string $parentId, string $name): string
    {
        $cacheKey = 'google_drive.folder.'.sha1($parentId.'|'.$name);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $escaped = str_replace(['\\', "'"], ['\\\\', "\\'"], $name);
        $query = "mimeType = 'application/vnd.google-apps.folder' and name = '{$escaped}' and '{$parentId}' in parents and trashed = false";

        $listResponse = Http::withToken($token)
            ->timeout(20)
            ->get('https://www.googleapis.com/drive/v3/files', [
                'q' => $query,
                'fields' => 'files(id,name)',
                'pageSize' => 1,
                'spaces' => 'drive',
                'supportsAllDrives' => 'true',
                'includeItemsFromAllDrives' => 'true',
            ]);

        if (! $listResponse->successful()) {
            throw new RuntimeException('Failed to look up Google Drive folder "'.$name.'" (HTTP '.$listResponse->status().').');
        }

        $existingId = (string) ($listResponse->json('files.0.id') ?? '');
        if ($existingId !== '') {
            Cache::put($cacheKey, $existingId, now()->addHours(12));

            return $existingId;
        }

        $createResponse = Http::withToken($token)
            ->timeout(20)
            ->post('https://www.googleapis.com/drive/v3/files?fields=id,name&supportsAllDrives=true', [
                'name' => $name,
                'mimeType' => 'application/vnd.google-apps.folder',
                'parents' => [$parentId],
            ]);

        if (! $createResponse->successful()) {
            throw new RuntimeException('Failed to create Google Drive folder "'.$name.'" (HTTP '.$createResponse->status().').');
        }

        $createdId = (string) $createResponse->json('id', '');
        if ($createdId === '') {
            throw new RuntimeException('Google Drive did not return an ID for folder "'.$name.'".');
        }

        Cache::put($cacheKey, $createdId, now()->addHours(12));

        return $createdId;
    }

    private function sanitizeSegment(string $segment): string
    {
        $clean = trim(preg_replace('/[\r\n\t\/\\\\]+/', ' ', $segment) ?? '');

        return mb_substr($clean, 0, 100);
    }
}
