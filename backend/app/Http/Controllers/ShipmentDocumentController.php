<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use App\Services\Operations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ShipmentDocumentController extends Controller
{
    private function container(Request $r, int $id, string $permission): array
    {
        abort_unless($r->user()->canDo($permission), 403);
        $ops = new Operations($r->user());
        $c = $ops->row('containers', $id);
        $ops->warehouse($c->warehouse_id);

        return [$ops, $c];
    }

    public function index(Request $r, int $id)
    {
        [$ops,$c] = $this->container($r, $id, 'operations.view');

        return response()->json(['requirements' => DB::table('shipment_requirements')->where('container_id', $id)->get(), 'documents' => DB::table('shipment_documents')->where('container_id', $id)->get()->map(function ($d) {
            unset($d->path);

            return $d;
        })]);
    }

    public function requirement(Request $r, int $id)
    {
        [$ops,$c] = $this->container($r, $id, 'shipments.dispatch');
        $d = $r->validate(['kind' => 'required|string|regex:/^[a-z][a-z0-9_]{1,59}$/', 'required' => 'required|boolean']);
        DB::transaction(function () use ($ops, $c, $d) {
            DB::table('companies')->where('id', $c->company_id)->lockForUpdate()->first();
            $current = $ops->row('containers', $c->id);
            $ops->fail($current->status !== 'reserved', 'container', 'Checklist is frozen after dispatch.');
            DB::table('shipment_requirements')->updateOrInsert(['container_id' => $c->id, 'kind' => $d['kind']], ['company_id' => $c->company_id, 'warehouse_id' => $c->warehouse_id, 'required' => $d['required'], 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('shipment_requirement_set', 'containers', $c->id, $d);
        });

        return response()->json(['ok' => true]);
    }

    public function upload(Request $r, int $id)
    {
        [$ops,$c] = $this->container($r, $id, 'shipments.manage');
        $d = $r->validate(['kind' => 'required|string|regex:/^[a-z][a-z0-9_]{1,59}$/', 'expires_on' => 'nullable|date_format:Y-m-d', 'file' => 'required|file|mimes:pdf,jpg,jpeg,png|max:5120']);
        $file = $r->file('file');
        $path = $file->store('shipment-documents', 'local');
        try {
            $doc = DB::transaction(function () use ($ops, $c, $d, $r, $file, $path) {
                DB::table('companies')->where('id', $c->company_id)->lockForUpdate()->first();
                $ops->fail($ops->row('containers', $c->id)->status === 'closed', 'container', 'Finalized shipment documents are frozen.');
                $id = DB::table('shipment_documents')->insertGetId(['company_id' => $c->company_id, 'warehouse_id' => $c->warehouse_id, 'container_id' => $c->id, 'kind' => $d['kind'], 'expires_on' => $d['expires_on'] ?? null, 'path' => $path, 'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 200), 'mime' => $file->getMimeType(), 'sha256' => hash_file('sha256', $file->getRealPath()), 'uploaded_by' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
                Audit::record('shipment_document_uploaded', 'shipment_documents', $id);

                return $id;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        return response()->json(['id' => $doc], 201);
    }

    public function verify(Request $r, int $id)
    {
        abort_unless($r->user()->canDo('shipments.dispatch'), 403);
        $ops = new Operations($r->user());
        $doc = $ops->row('shipment_documents', $id);
        $ops->warehouse($doc->warehouse_id);
        $d = $r->validate(['verification_note' => 'required|string|min:10|max:2000', 'verified' => 'required|boolean']);
        DB::transaction(function () use ($ops, $doc, $d, $r) {
            DB::table('companies')->where('id', $doc->company_id)->lockForUpdate()->first();
            $ops->fail($ops->row('containers', $doc->container_id)->status === 'closed', 'container', 'Finalized shipment documents are frozen.');
            $ops->fail(! Storage::disk('local')->exists($doc->path) || ! hash_equals($doc->sha256, hash('sha256', Storage::disk('local')->get($doc->path))), 'file', 'File integrity check failed.');
            DB::table('shipment_documents')->where('id', $doc->id)->update(['verified_by' => $d['verified'] ? $r->user()->id : null, 'verified_at' => $d['verified'] ? now() : null, 'verification_note' => $d['verification_note'], 'updated_at' => now()]);
            Audit::record($d['verified'] ? 'shipment_document_verified' : 'shipment_document_verification_revoked', 'shipment_documents', $doc->id);
        });

        return response()->json(['ok' => true]);
    }

    public function download(Request $r, int $id)
    {
        abort_unless($r->user()->canDo('operations.view'), 403);
        $ops = new Operations($r->user());
        $doc = $ops->row('shipment_documents', $id);
        $ops->warehouse($doc->warehouse_id);
        abort_unless(Storage::disk('local')->exists($doc->path), 404);

        return Storage::disk('local')->download($doc->path, preg_replace('/[^A-Za-z0-9_.-]/', '_', $doc->original_name), ['X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store']);
    }
}
