<?php

namespace App\Contracts;

use App\Models\StoredFile;

interface FileStorageGateway
{
    /**
     * Store a file and return persisted storage metadata.
     *
     * @return array{
     *     disk: string,
     *     file_path: string,
     *     drive_file_id: ?string,
     *     drive_folder_id: ?string,
     *     drive_web_view_link: ?string
     * }
     */
    public function upload(string $folderPath, string $storedName, string $contents, string $mimeType): array;

    /**
     * Read the raw binary contents of a stored file.
     */
    public function read(StoredFile $file): string;

    /**
     * Permanently delete a stored file from the backing storage.
     */
    public function delete(StoredFile $file): void;
}
