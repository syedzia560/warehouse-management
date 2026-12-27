<?php

namespace App\Orchestrators;

use App\Actions\Files\DeleteFileFromDriveAction;
use App\Actions\Files\ListRecordFilesAction;
use App\Actions\Files\ReadFileFromDriveAction;
use App\Actions\Files\ResolveAttachmentTargetAction;
use App\Actions\Files\UploadFileToDriveAction;
use App\Actions\Files\ValidateUploadedFileAction;
use App\Models\StoredFile;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class FileAttachmentOrchestrator
{
    public function __construct(
        private ResolveAttachmentTargetAction $resolveTarget,
        private ValidateUploadedFileAction $validateFile,
        private UploadFileToDriveAction $uploadFile,
        private ReadFileFromDriveAction $readFile,
        private DeleteFileFromDriveAction $deleteFile,
        private ListRecordFilesAction $listFiles,
    ) {}

    /**
     * Validate, upload to storage/Google Drive, and persist metadata for multiple files.
     * Any storage upload is permanently deleted if persisting the batch fails.
     *
     * @param  array<int, UploadedFile>  $uploadedFiles
     * @return array<int, array<string, mixed>>
     */
    public function uploadMany(
        User $actor,
        string $relatedType,
        int $relatedId,
        array $uploadedFiles,
        ?string $notes = null,
    ): array {
        $target = $this->resolveTarget->execute($actor, $relatedType, $relatedId, 'write');

        $maxFiles = (int) config('google_drive.max_files_per_upload', 10);
        if (count($uploadedFiles) === 0) {
            throw ValidationException::withMessages(['files' => 'Select at least one file to upload.']);
        }
        if (count($uploadedFiles) > $maxFiles) {
            throw ValidationException::withMessages(['files' => 'You can upload up to '.$maxFiles.' files at a time.']);
        }

        // Validate every file upfront before writing anything to Google Drive.
        $preparedBatch = [];
        foreach ($uploadedFiles as $file) {
            if (! $file instanceof UploadedFile) {
                throw ValidationException::withMessages(['files' => 'Invalid file upload payload.']);
            }
            $preparedBatch[] = $this->validateFile->execute($file, $target['related_reference']);
        }

        $cleanNotes = $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 255) : null;
        $uploadedRecords = [];
        $createdIds = [];

        try {
            foreach ($preparedBatch as $prepared) {
                $storage = $this->uploadFile->execute($target, $prepared);
                $uploadedRecords[] = [
                    'prepared' => $prepared,
                    'storage' => $storage,
                ];
            }

            DB::transaction(function () use ($actor, $target, $cleanNotes, $uploadedRecords, &$createdIds) {
                foreach ($uploadedRecords as $entry) {
                    $prepared = $entry['prepared'];
                    $storage = $entry['storage'];
                    $file = StoredFile::create([
                        'company_id' => $target['company_id'],
                        'warehouse_id' => $target['warehouse_id'],
                        'related_type' => $target['related_type'],
                        'related_id' => $target['related_id'],
                        'related_reference' => $target['related_reference'],
                        'disk' => $storage['disk'],
                        'original_name' => $prepared['original_name'],
                        'stored_name' => $prepared['stored_name'],
                        'file_path' => $storage['file_path'],
                        'drive_file_id' => $storage['drive_file_id'],
                        'drive_folder_id' => $storage['drive_folder_id'],
                        'drive_web_view_link' => $storage['drive_web_view_link'],
                        'mime_type' => $prepared['mime_type'],
                        'size_bytes' => $prepared['size_bytes'],
                        'sha256' => $prepared['sha256'],
                        'notes' => $cleanNotes,
                        'uploaded_by' => $actor->id,
                    ]);
                    $createdIds[] = $file->id;
                    Audit::record('file_uploaded', 'files', $file->id, [
                        'related_type' => $target['related_type'],
                        'related_id' => $target['related_id'],
                        'disk' => $storage['disk'],
                        'original_name' => $prepared['original_name'],
                    ]);
                }
            });
        } catch (Throwable $e) {
            // Roll back any orphaned remote files created before the failure.
            foreach ($uploadedRecords as $entry) {
                $temp = new StoredFile([
                    'disk' => $entry['storage']['disk'],
                    'file_path' => $entry['storage']['file_path'],
                    'drive_file_id' => $entry['storage']['drive_file_id'],
                ]);
                try {
                    $this->deleteFile->execute($temp);
                } catch (Throwable) {
                    // Preserve original error if cleanup fails.
                }
            }
            throw $e;
        }

        $all = $this->listFiles->execute($target['company_id'], $target['related_type'], $target['related_id']);

        return array_values(array_filter($all, fn (array $item) => in_array($item['id'], $createdIds, true)));
    }

    /**
     * List attached files for an authorized record.
     *
     * @return array<int, array<string, mixed>>
     */
    public function list(User $actor, string $relatedType, int $relatedId): array
    {
        $target = $this->resolveTarget->execute($actor, $relatedType, $relatedId, 'read');

        return $this->listFiles->execute($target['company_id'], $target['related_type'], $target['related_id']);
    }

    /**
     * Read and return file metadata + binary content for secure proxied download/preview.
     *
     * @return array{file: StoredFile, contents: string}
     */
    public function download(User $actor, int $fileId): array
    {
        abort_unless($actor->company_id, 409, 'Complete onboarding first.');
        $file = StoredFile::query()
            ->where('company_id', $actor->company_id)
            ->findOrFail($fileId);

        $this->resolveTarget->execute($actor, $file->related_type, $file->related_id, 'read');

        return [
            'file' => $file,
            'contents' => $this->readFile->execute($file),
        ];
    }

    /**
     * Permanently delete the file from Google Drive / storage and soft-delete its DB audit record.
     */
    public function delete(User $actor, int $fileId): void
    {
        abort_unless($actor->company_id, 409, 'Complete onboarding first.');
        $file = StoredFile::query()
            ->where('company_id', $actor->company_id)
            ->findOrFail($fileId);

        $this->resolveTarget->execute($actor, $file->related_type, $file->related_id, 'write');

        $this->deleteFile->execute($file);

        DB::transaction(function () use ($actor, $file) {
            $file->deleted_by = $actor->id;
            $file->save();
            $file->delete();
            Audit::record('file_deleted', 'files', $file->id, [
                'related_type' => $file->related_type,
                'related_id' => $file->related_id,
                'disk' => $file->disk,
                'original_name' => $file->original_name,
                'permanently_deleted' => true,
            ]);
        });
    }
}
