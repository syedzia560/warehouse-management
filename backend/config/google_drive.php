<?php

return [
    'driver' => env('FILES_STORAGE_DRIVER', 'local'),
    'client_id' => env('GOOGLE_DRIVE_CLIENT_ID'),
    'client_secret' => env('GOOGLE_DRIVE_CLIENT_SECRET'),
    'refresh_token' => env('GOOGLE_DRIVE_REFRESH_TOKEN'),
    'root_folder_id' => env('GOOGLE_DRIVE_ROOT_FOLDER_ID'),
    'root_folder_name' => env('GOOGLE_DRIVE_ROOT_FOLDER_NAME', 'Warehouse_Management_Documents'),
    'max_file_size_kb' => 10240,
    'max_files_per_upload' => 10,
    'allowed_extensions' => ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'xlsx', 'csv', 'doc', 'docx'],
    'allowed_mimes' => [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.ms-excel',
        'text/csv',
        'text/plain',
        'application/csv',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/octet-stream',
    ],
];
