<?php

namespace App\Http\Controllers;

use App\Services\Accounting;
use App\Services\Audit;
use App\Services\Decimal;
use App\Services\DocumentExport;
use App\Services\ImportFile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class ImportController extends Controller
{
    private const HEADERS = [
        'suppliers' => ['name', 'contact_person', 'email', 'phone', 'country', 'address'],
        'vehicles' => ['name', 'plate_number', 'capacity_kg'],
        'employees' => ['name', 'job_title', 'starts_on', 'payment_basis', 'rate', 'phone'],
        'opening-balances' => ['account_code', 'debit', 'credit'],
    ];

    private const CONTROLLED = ['raw_inventory', 'finished_inventory', 'materials', 'wip', 'transit', 'collection_clearing', 'receivable', 'payable', 'salaries_payable', 'employee_advances', 'customer_advances', 'payroll_deductions', 'warehouse_clearing'];

    private function authorizeImport(Request $r): int
    {
        abort_unless($r->user()->isSuperAdmin() && $r->user()->company_id, 403);

        return $r->user()->company_id;
    }

    public function template(Request $r, string $resource, string $format)
    {
        $this->authorizeImport($r);
        abort_unless(isset(self::HEADERS[$resource]) && in_array($format, ['csv', 'xlsx']), 404);
        if ($format === 'xlsx') {
            $body = DocumentExport::xlsx([self::HEADERS[$resource]]);
        } else {
            $handle = fopen('php://temp', 'w+');
            fputcsv($handle, self::HEADERS[$resource], ',', '"', '');
            rewind($handle);
            $body = stream_get_contents($handle);
            fclose($handle);
        }

        return response($body)->header('Content-Type', $format === 'csv' ? 'text/csv; charset=utf-8' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')->header('Content-Disposition', 'attachment; filename="'.$resource.'-template.'.$format.'"');
    }

    private function validateRows(string $resource, array $rows, int $company, ?int $warehouse = null): array
    {
        $errors = [];
        $seen = [];
        $debit = '0.00';
        $credit = '0.00';
        foreach ($rows as $index => $row) {
            $rules = match ($resource) {
                'suppliers' => ['name' => 'required|string|max:255', 'contact_person' => 'nullable|string|max:255', 'email' => 'nullable|email|max:255', 'phone' => 'nullable|string|max:50', 'country' => 'nullable|string|max:100', 'address' => 'nullable|string|max:2000'],
                'vehicles' => ['name' => 'required|string|max:255', 'plate_number' => 'required|string|max:50', 'capacity_kg' => 'required|numeric|min:0|max:99999999|decimal:0,3'],
                'employees' => ['name' => 'required|string|max:255', 'job_title' => 'required|string|max:100', 'starts_on' => 'required|date_format:Y-m-d', 'payment_basis' => 'required|in:monthly,day,hour,piece,kg,job', 'rate' => ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/'], 'phone' => 'nullable|string|max:50'],
                'opening-balances' => ['account_code' => 'required|string|max:30', 'debit' => ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/'], 'credit' => ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/']]
            };
            $v = Validator::make($row, $rules);
            $messages = $v->errors()->all();
            $key = $resource === 'vehicles' ? 'plate_number' : ($resource === 'opening-balances' ? 'account_code' : 'name');
            $value = mb_strtolower((string) ($row[$key] ?? ''));
            if (isset($seen[$value])) {
                $messages[] = 'Duplicate '.$key.' in file.';
            }$seen[$value] = true;
            if ($resource !== 'opening-balances' && DB::table($resource)->where('company_id', $company)->when($resource === 'employees' && $warehouse !== null, fn ($q) => $q->where('warehouse_id', $warehouse))->whereRaw('LOWER('.$key.') = ?', [$value])->exists()) {
                $messages[] = 'A record with this '.$key.' already exists; imports only create records.';
            }
            if ($resource === 'opening-balances' && ! $messages) {
                $a = DB::table('accounts')->where('company_id', $company)->where('code', $row['account_code'])->where('active', true)->first();
                if (! $a || in_array($a->system_key, self::CONTROLLED)) {
                    $messages[] = 'Select an active non-controlled account. Inventory, supplier, customer and payroll balances require source workflows.';
                }
                if ((bccomp($row['debit'], '0', 2) > 0) === (bccomp($row['credit'], '0', 2) > 0)) {
                    $messages[] = 'Each row must have exactly one positive debit or credit.';
                }
                $debit = bcadd($debit, $row['debit'], 2);
                $credit = bcadd($credit, $row['credit'], 2);
            }
            if ($messages) {
                $errors[] = ['row' => $index + 2, 'messages' => $messages];
            }
        }
        if ($resource === 'opening-balances' && ! $errors && (count($rows) < 2 || bccomp($debit, $credit, 2) !== 0)) {
            $errors[] = ['row' => null, 'messages' => ['Opening debits and credits must balance exactly; at least two accounts are required.']];
        }

        return $errors;
    }

    public function preview(Request $r, string $resource)
    {
        $company = $this->authorizeImport($r);
        abort_unless(isset(self::HEADERS[$resource]), 404);
        $d = $r->validate(['file' => 'required|file|max:5120|extensions:csv,xlsx', 'warehouse_id' => 'nullable|integer', 'date' => 'required|date_format:Y-m-d']);
        $warehouse = $d['warehouse_id'] ?? null;
        if (in_array($resource, ['employees', 'opening-balances'])) {
            abort_unless($warehouse && $r->user()->canAccessWarehouse((int) $warehouse), 422, 'Select an active company warehouse.');
        } else {
            $warehouse = null;
        }
        if ($warehouse !== null) {
            $warehouse = (int) $warehouse;
        }
        $rows = ImportFile::read($r->file('file'), self::HEADERS[$resource]);
        $errors = $this->validateRows($resource, $rows, $company, $warehouse);
        if (! $errors && $resource === 'opening-balances') {
            foreach ($rows as &$row) {
                $row['debit'] = Decimal::money($row['debit']);
                $row['credit'] = Decimal::money($row['credit']);
            }unset($row);
        }
        $fingerprintRows = $rows;
        if ($resource === 'opening-balances') {
            usort($fingerprintRows, fn ($a, $b) => strcmp($a['account_code'], $b['account_code']));
        }
        $id = (string) Str::uuid();
        DB::table('data_imports')->insert(['key' => $id, 'company_id' => $company, 'created_by' => $r->user()->id, 'warehouse_id' => $warehouse, 'resource' => $resource, 'file_hash' => hash('sha256', json_encode([$resource, $d['date'], $warehouse, $fingerprintRows])), 'date' => $d['date'], 'rows' => json_encode($rows), 'errors' => json_encode($errors), 'expires_at' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['id' => $id, 'headers' => self::HEADERS[$resource], 'rows' => $rows, 'errors' => $errors, 'can_commit' => ! $errors], 201);
    }

    public function commit(Request $r, string $id)
    {
        $company = $this->authorizeImport($r);
        abort_unless(Str::isUuid($id), 404);
        $result = DB::transaction(function () use ($r, $id, $company) {
            DB::table('companies')->where('id', $company)->lockForUpdate()->first();
            $import = DB::table('data_imports')->where('key', $id)->where('company_id', $company)->where('created_by', $r->user()->id)->lockForUpdate()->first();
            abort_unless($import, 404);
            if ($import->status === 'committed') {
                return json_decode($import->result, true);
            }
            abort_if(now()->greaterThan($import->expires_at), 409, 'Preview expired. Upload again for fresh validation.');
            abort_if(DB::table('data_imports')->where('company_id', $company)->where('file_hash', $import->file_hash)->where('status', 'committed')->exists(), 409, 'These records have already been imported.');
            $rows = json_decode($import->rows, true);
            $errors = $this->validateRows($import->resource, $rows, $company, $import->warehouse_id);
            if ($errors) {
                throw ValidationException::withMessages(['file' => array_map(fn ($e) => 'Row '.($e['row'] ?? 'total').': '.implode(' ', $e['messages']), $errors)]);
            }
            if ($import->warehouse_id) {
                abort_unless($r->user()->canAccessWarehouse($import->warehouse_id), 403);
            }
            $ids = [];
            if ($import->resource === 'opening-balances') {
                $lines = [];
                foreach ($rows as $row) {
                    $lines[] = ['account_id' => DB::table('accounts')->where('company_id', $company)->where('code', $row['account_code'])->value('id'), 'debit' => $row['debit'], 'credit' => $row['credit']];
                }
                $ids[] = Accounting::post($company, ['date' => $import->date, 'warehouse_id' => $import->warehouse_id, 'description' => 'Opening balance import '.$id, 'source_type' => 'opening_balance_import', 'idempotency_key' => $id, 'lines' => $lines]);
            } else {
                foreach ($rows as $index => $row) {
                    if ($import->resource === 'employees') {
                        $row = [...$row, 'warehouse_id' => $import->warehouse_id, 'idempotency_key' => (string) Uuid::uuid5(Uuid::NAMESPACE_URL, $id.'-'.$index)];
                    }
                    $internal = Request::create('/api/import', 'POST', $row);
                    $internal->setUserResolver(fn () => $r->user());
                    $controller = $import->resource === 'employees' ? new OperationsController : new ErpController;
                    $ids[] = $controller->store($internal, $import->resource)->getData(true)['id'];
                }
            }
            $result = ['count' => count($rows), 'ids' => $ids];
            DB::table('data_imports')->where('key', $id)->update(['status' => 'committed', 'result' => json_encode($result), 'updated_at' => now()]);
            Audit::record('import_committed', 'data_imports', $import->id, ['resource' => $import->resource, 'count' => count($rows)]);

            return $result;
        });

        return response()->json($result);
    }
}
