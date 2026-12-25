<?php

namespace App\Actions\Files;

use App\Models\StoredFile;
use Illuminate\Support\Facades\DB;

class ListRecordFilesAction
{
    /**
     * List active attached files for a given record ordered newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function execute(int $companyId, string $relatedType, int $relatedId): array
    {
        return DB::table('files as f')
            ->leftJoin('users as u', 'u.id', '=', 'f.uploaded_by')
            ->where('f.company_id', $companyId)
            ->where('f.related_type', $relatedType)
            ->where('f.related_id', $relatedId)
            ->whereNull('f.deleted_at')
            ->orderByDesc('f.id')
            ->select(
                'f.id',
                'f.related_type',
                'f.related_id',
                'f.related_reference',
                'f.disk',
                'f.original_name',
                'f.file_path',
                'f.drive_file_id',
                'f.drive_web_view_link',
                'f.mime_type',
                'f.size_bytes',
                'f.notes',
                'f.created_at',
                'u.name as uploaded_by_name',
            )
            ->get()
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'related_type' => $row->related_type,
                'related_id' => (int) $row->related_id,
                'related_reference' => $row->related_reference,
                'disk' => $row->disk,
                'original_name' => $row->original_name,
                'file_path' => $row->file_path,
                'mime_type' => $row->mime_type,
                'size_bytes' => (int) $row->size_bytes,
                'notes' => $row->notes,
                'uploaded_by_name' => $row->uploaded_by_name,
                'created_at' => $row->created_at,
                'download_url' => '/api/files/'.$row->id.'/download',
                'preview_url' => '/api/files/'.$row->id.'/download?inline=1',
            ])
            ->all();
    }

    /**
     * Fetch active file counts keyed by related_id in a single grouped query.
     *
     * @param  array<int, int|string>  $ids
     * @return array<int, int>
     */
    public static function countsFor(int $companyId, string $relatedType, array $ids): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($cleanIds === []) {
            return [];
        }

        return StoredFile::query()
            ->where('company_id', $companyId)
            ->where('related_type', $relatedType)
            ->whereIn('related_id', $cleanIds)
            ->selectRaw('related_id, COUNT(*) as total')
            ->groupBy('related_id')
            ->pluck('total', 'related_id')
            ->map(fn ($count) => (int) $count)
            ->all();
    }
}
