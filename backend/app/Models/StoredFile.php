<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class StoredFile extends Model
{
    use SoftDeletes;

    protected $table = 'files';

    protected $fillable = [
        'company_id',
        'warehouse_id',
        'related_type',
        'related_id',
        'related_reference',
        'disk',
        'original_name',
        'stored_name',
        'file_path',
        'drive_file_id',
        'drive_folder_id',
        'drive_web_view_link',
        'mime_type',
        'size_bytes',
        'sha256',
        'notes',
        'uploaded_by',
        'deleted_by',
    ];

    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'warehouse_id' => 'integer',
            'related_id' => 'integer',
            'size_bytes' => 'integer',
            'uploaded_by' => 'integer',
            'deleted_by' => 'integer',
        ];
    }
}
