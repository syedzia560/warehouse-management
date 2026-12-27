<?php

namespace App\Actions\Files;

use App\Contracts\FileStorageGateway;
use App\Models\StoredFile;

class DeleteFileFromDriveAction
{
    public function __construct(
        private FileStorageGateway $gateway,
    ) {}

    public function execute(StoredFile $file): void
    {
        $this->gateway->delete($file);
    }
}
