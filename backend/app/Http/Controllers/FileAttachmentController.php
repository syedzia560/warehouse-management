<?php

namespace App\Http\Controllers;

use App\Orchestrators\FileAttachmentOrchestrator;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class FileAttachmentController extends Controller
{
    public function __construct(
        private FileAttachmentOrchestrator $orchestrator,
    ) {}

    public function index(Request $r)
    {
        $d = $r->validate([
            'related_type' => 'required|string|max:60',
            'related_id' => 'required|integer|min:1',
        ]);

        return response()->json([
            'data' => $this->orchestrator->list($r->user(), $d['related_type'], (int) $d['related_id']),
        ]);
    }

    public function store(Request $r)
    {
        $d = $r->validate([
            'related_type' => 'required|string|max:60',
            'related_id' => 'required|integer|min:1',
            'notes' => 'nullable|string|max:255',
            'files' => 'required|array|min:1|max:'.(int) config('google_drive.max_files_per_upload', 10),
            'files.*' => 'required|file|max:'.(int) config('google_drive.max_file_size_kb', 10240),
        ]);

        $uploaded = $this->orchestrator->uploadMany(
            $r->user(),
            $d['related_type'],
            (int) $d['related_id'],
            $r->file('files', []),
            $d['notes'] ?? null,
        );

        return response()->json(['data' => $uploaded], 201);
    }

    public function download(Request $r, int $id)
    {
        $result = $this->orchestrator->download($r->user(), $id);
        $file = $result['file'];
        $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $file->original_name) ?: 'document';
        $inline = $r->boolean('inline') && (
            str_starts_with($file->mime_type, 'image/') || $file->mime_type === 'application/pdf'
        );
        $disposition = $inline ? 'inline' : 'attachment';

        return response($result['contents'], 200, [
            'Content-Type' => $file->mime_type ?: 'application/octet-stream',
            'Content-Disposition' => $disposition.'; filename="'.Str::ascii($safeName).'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function destroy(Request $r, int $id)
    {
        $this->orchestrator->delete($r->user(), $id);

        return response()->json(['ok' => true]);
    }
}
