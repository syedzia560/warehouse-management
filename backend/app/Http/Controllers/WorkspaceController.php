<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class WorkspaceController extends Controller
{
    private const CATEGORIES = ['grade', 'condition', 'unit', 'payment_method', 'expense_category', 'country', 'port', 'shipping_term'];

    private const TYPES = ['SUP', 'CUS', 'VEH', 'TRP', 'COL', 'GRN', 'QC', 'RAW', 'PRS', 'BAT', 'PO', 'PIN', 'QT', 'PI', 'SO', 'INV', 'EXP', 'PL', 'DN', 'PV', 'RV', 'JV', 'EX', 'ADJ'];

    private function company(Request $r, string $p = 'company.manage'): int
    {
        abort_unless($r->user()->canDo($p), 403);
        abort_unless($r->user()->company_id, 409);

        return $r->user()->company_id;
    }

    public function settings(Request $r)
    {
        $c = $this->company($r);

        return response()->json(['company' => DB::table('companies')->find($c), 'warehouses' => DB::table('warehouses')->where('company_id', $c)->get(), 'currencies' => DB::table('currencies')->where('company_id', $c)->orderBy('code')->get(), 'rates' => DB::table('exchange_rates as r')->join('currencies as c', 'c.id', '=', 'r.currency_id')->where('r.company_id', $c)->orderByDesc('r.date')->limit(100)->select('r.*', 'c.code')->get(), 'numbering' => collect(self::TYPES)->map(function ($type) use ($c) {
            $f = DB::table('document_number_formats')->where('company_id', $c)->where('document_type', $type)->first();

            return ['document_type' => $type, 'prefix' => $f?->prefix ?? $type, 'padding' => $f?->padding ?? 6];
        }), 'master_categories' => self::CATEGORIES]);
    }

    public function saveSettings(Request $r)
    {
        $c = $this->company($r);
        $d = $r->validate(['name' => 'required|string|max:255', 'trade_licence' => 'nullable|string|max:255', 'address' => 'required|string|max:2000', 'email' => 'nullable|email|max:255', 'phone' => 'nullable|string|max:50', 'legal_entity' => 'nullable|string|max:255', 'vat_registered' => 'required|boolean', 'trn' => 'nullable|required_if:vat_registered,true|regex:/^[0-9]{15}$/', 'financial_year_month' => 'required|integer|between:1,12']);
        DB::transaction(function () use ($c, $d) {
            DB::table('companies')->where('id', $c)->lockForUpdate()->first();
            DB::table('companies')->where('id', $c)->update([...$d, 'updated_at' => now()]);
            Audit::record('settings_updated', 'companies', $c, ['fields' => array_keys($d)]);
        });

        return response()->json(['message' => 'Company settings saved.']);
    }

    public function warehouse(Request $r, int $id)
    {
        $c = $this->company($r);
        $d = $r->validate(['name' => 'required|string|max:255', 'address' => 'required|string|max:2000']);
        DB::transaction(function () use ($c, $id, $d) {
            abort_unless(DB::table('warehouses')->where('company_id', $c)->where('id', $id)->exists(), 404);
            DB::table('warehouses')->where('id', $id)->update([...$d, 'updated_at' => now()]);
            Audit::record('updated', 'warehouses', $id);
        });

        return response()->json(['id' => $id]);
    }

    public function uploadLogo(Request $r)
    {
        $c = $this->company($r);
        $r->validate(['logo' => 'required|file|mimes:png,jpg,jpeg,webp|max:1024|dimensions:max_width=3000,max_height=3000']);
        // Decode and re-encode to strip metadata and exclude SVG/HTML/polyglot content.
        $bytes = file_get_contents($r->file('logo')->getRealPath());
        $image = @imagecreatefromstring($bytes);
        abort_unless($image, 422, 'Invalid image.');
        ob_start();
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        $path = 'company-logos/'.$c.'/'.bin2hex(random_bytes(16)).'.png';
        abort_unless(Storage::disk('local')->put($path, $png), 503, 'Unable to save the company logo.');
        try {
            $old = DB::transaction(function () use ($c, $path) {
                $row = DB::table('companies')->where('id', $c)->lockForUpdate()->first();
                DB::table('companies')->where('id', $c)->update(['logo_path' => $path, 'updated_at' => now()]);
                Audit::record('logo_updated', 'companies', $c);

                return $row->logo_path;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }
        if ($old) {
            Storage::disk('local')->delete($old);
        }

        return response()->json(['message' => 'Company logo saved.']);
    }

    public function logo(Request $r)
    {
        $c = $r->user()->company_id;
        abort_unless($c, 404);
        $path = DB::table('companies')->where('id', $c)->value('logo_path');
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return response(Storage::disk('local')->get($path), 200, ['Content-Type' => 'image/png', 'Cache-Control' => 'private, no-cache', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function numbering(Request $r, string $type)
    {
        $c = $this->company($r);
        abort_unless(in_array($type, self::TYPES), 404);
        $d = $r->validate(['prefix' => ['required', 'regex:/^[A-Z][A-Z0-9_-]{0,19}$/', Rule::unique('document_number_formats')->where(fn ($q) => $q->where('company_id', $c)->where('document_type', '!=', $type))], 'padding' => 'required|integer|between:4,10']);
        // A customized prefix may not take another document type's fallback prefix.
        abort_if($d['prefix'] !== $type && in_array($d['prefix'], self::TYPES), 422, 'Choose a prefix distinct from other document types.');
        DB::transaction(function () use ($c, $type, $d) {
            DB::table('companies')->where('id', $c)->lockForUpdate()->first();
            DB::table('document_number_formats')->updateOrInsert(['company_id' => $c, 'document_type' => $type], [...$d, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('numbering_updated', 'companies', $c, ['document_type' => $type, ...$d]);
        });

        return response()->json(['message' => 'Number format saved. Existing references and counters are preserved.']);
    }

    public function currency(Request $r)
    {
        $c = $this->company($r);
        $d = $r->validate(['code' => ['required', 'regex:/^[A-Z]{3}$/', Rule::unique('currencies')->where('company_id', $c)], 'name' => 'required|string|max:100']);
        abort_if($d['code'] === 'AED', 422, 'AED is already the base currency.');
        $id = DB::transaction(function () use ($c, $d) {
            $id = DB::table('currencies')->insertGetId([...$d, 'company_id' => $c, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('created', 'currencies', $id);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function rate(Request $r)
    {
        $c = $this->company($r);
        $d = $r->validate(['currency_id' => ['required', 'integer', Rule::exists('currencies', 'id')->where('company_id', $c)], 'date' => 'required|date_format:Y-m-d', 'aed_per_unit' => ['required', 'regex:/^(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,8})?$/', 'numeric', 'gt:0']]);
        $id = DB::transaction(function () use ($r, $c, $d) {
            DB::table('companies')->where('id', $c)->lockForUpdate()->first();
            abort_if(DB::table('exchange_rates')->where('currency_id', $d['currency_id'])->where('date', $d['date'])->exists(), 409, 'A historical rate already exists for this date and cannot be overwritten.');
            $id = DB::table('exchange_rates')->insertGetId([...$d, 'company_id' => $c, 'created_by' => $r->user()->id, 'created_at' => now()]);
            Audit::record('created', 'exchange_rates', $id);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function masters(Request $r, string $category)
    {
        $c = $this->company($r, 'masters.view');
        abort_unless(in_array($category, self::CATEGORIES), 404);
        $r->validate(['q' => 'nullable|string|max:200', 'page' => 'nullable|integer|min:1']);

        return response()->json(DB::table('master_data')->where('company_id', $c)->where('category', $category)->when($r->filled('q'), fn ($q) => $q->whereLike('name', '%'.$r->input('q').'%'))->orderBy('name')->paginate(20));
    }

    public function saveMaster(Request $r, string $category, ?int $id = null)
    {
        $c = $this->company($r, $id ? 'masters.edit' : 'masters.create');
        abort_unless(in_array($category, self::CATEGORIES), 404);
        $d = $r->validate(['code' => ['required', 'string', 'max:30', Rule::unique('master_data')->where('company_id', $c)->where('category', $category)->ignore($id)], 'name' => 'required|string|max:255', 'description' => 'nullable|string|max:2000', 'active' => 'required|boolean']);
        $result = DB::transaction(function () use ($c, $category, $id, $d) {
            if ($id) {
                abort_unless(DB::table('master_data')->where('id', $id)->where('company_id', $c)->where('category', $category)->exists(), 404);
                DB::table('master_data')->where('id', $id)->update([...$d, 'updated_at' => now()]);
            } else {
                $id = DB::table('master_data')->insertGetId([...$d, 'category' => $category, 'company_id' => $c, 'created_at' => now(), 'updated_at' => now()]);
            }Audit::record('master_data_saved', 'master_data', $id);

            return $id;
        });

        return response()->json(['id' => $result], $id ? 200 : 201);
    }

    public function search(Request $r)
    {
        $r->validate(['q' => 'required|string|min:2|max:100']);
        $u = $r->user();
        abort_unless($u->company_id, 409);
        $warehouseIds = $u->warehouseIds(true);
        $result = [];
        foreach ([
            'suppliers' => ['masters.view', 'suppliers', 'name'],
            'customers' => ['masters.view', 'customers', 'name'],
            'vehicles' => ['masters.view', 'vehicles', 'name'],
            'locations' => ['masters.view', 'locations', 'name'],
            'species' => ['masters.view', 'species', 'name'],
            'collection_trips' => ['operations.view', 'ops-trips', 'reference'],
            'inventory_batches' => ['operations.view', 'ops-batches', 'reference'],
            'processing_orders' => ['operations.view', 'ops-processing', 'reference'],
            'containers' => ['operations.view', 'ops-containers', 'reference'],
            'employees' => ['hr.view', 'ops-employees', 'name'],
            'accounts' => ['finance.view', 'accounts', 'name'],
            'journal_entries' => ['finance.view', 'journals', 'description'],
        ] as $table => [$permission,$page,$field]) {
            if (! $u->canDo($permission)) {
                continue;
            }
            $rows = DB::table($table)
                ->where('company_id', $u->company_id)
                ->when($table === 'locations', fn ($q) => $q->whereIn('warehouse_id', $u->warehouseIds()))
                ->when(in_array($table, ['collection_trips', 'inventory_batches', 'processing_orders', 'containers', 'employees'], true), fn ($q) => $q->whereIn('warehouse_id', $warehouseIds))
                ->when($table === 'journal_entries' && ! $u->isSuperAdmin(), fn ($q) => $q->whereIn('warehouse_id', $warehouseIds))
                ->where(function ($q) use ($table, $field, $r) {
                    $term = '%'.$r->input('q').'%';
                    $q->whereLike($field, $term);
                    if ($table === 'containers') {
                        $q->orWhereLike('container_number', $term);
                    }
                    if ($table === 'employees') {
                        $q->orWhereLike('reference', $term);
                    }
                })
                ->limit(5)
                ->get();
            foreach ($rows as $row) {
                $result[] = ['id' => $row->id, 'page' => $page, 'title' => $row->$field, 'reference' => $row->reference ?? $row->container_number ?? $row->code ?? null];
            }
        }

        return response()->json(['data' => $result]);
    }

    public function notifications(Request $r)
    {
        $u = $r->user();
        abort_unless($u->company_id, 409);

        return response()->json(['unread' => DB::table('workspace_notifications')->where('company_id', $u->company_id)->where('user_id', $u->id)->whereNull('read_at')->count(), 'items' => DB::table('workspace_notifications')->where('company_id', $u->company_id)->where('user_id', $u->id)->orderByDesc('id')->paginate(20)]);
    }

    public function readNotification(Request $r, int $id)
    {
        $q = DB::table('workspace_notifications')->where('company_id', $r->user()->company_id)->where('user_id', $r->user()->id)->where('id', $id);
        abort_unless($q->exists(), 404);
        $q->whereNull('read_at')->update(['read_at' => now(), 'updated_at' => now()]);

        return response()->json(['id' => $id]);
    }
}
