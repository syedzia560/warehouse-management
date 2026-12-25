<?php

namespace App\Actions\Files;

use App\Contracts\FileStorageGateway;

class UploadFileToDriveAction
{
    public function __construct(
        private FileStorageGateway $gateway,
    ) {}

    /**
     * Build the logical folder path and upload file contents to the active storage gateway.
     *
     * @param  array{
     *     company_name: string,
     *     warehouse_name: string,
     *     related_type: string,
     *     period_ym: string
     * }  $target
     * @param  array{
     *     stored_name: string,
     *     mime_type: string,
     *     contents: string
     * }  $prepared
     * @return array{
     *     disk: string,
     *     file_path: string,
     *     drive_file_id: ?string,
     *     drive_folder_id: ?string,
     *     drive_web_view_link: ?string
     * }
     */
    public function execute(array $target, array $prepared): array
    {
        $folderPath = implode('/', [
            $this->segment($target['company_name']),
            $this->segment($target['warehouse_name']),
            $this->segment($target['related_type']),
            $this->segment($target['period_ym']),
        ]);

        return $this->gateway->upload(
            $folderPath,
            $prepared['stored_name'],
            $prepared['contents'],
            $prepared['mime_type'],
        );
    }

    private function segment(string $value): string
    {
        $clean = trim(preg_replace('/[^A-Za-z0-9._ -]+/', '_', $value) ?? '');

        return $clean !== '' ? mb_substr($clean, 0, 80) : 'general';
    }
}
