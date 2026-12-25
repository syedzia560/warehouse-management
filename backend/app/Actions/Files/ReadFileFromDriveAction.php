<?php

namespace App\Actions\Files;

use App\Contracts\FileStorageGateway;
use App\Models\StoredFile;

class ReadFileFromDriveAction
{
    public function __construct(
        private FileStorageGateway $gateway,
    ) {}

    public function execute(StoredFile $file): string
    {
        return $this->gateway->read($file);
    }
}
