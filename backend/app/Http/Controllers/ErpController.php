<?php

namespace App\Http\Controllers;

use App\Actions\Files\ListRecordFilesAction;
use App\Models\User;
use App\Services\Accounting;
use App\Services\Audit;
use App\Services\Inbox;
use App\Services\Numbering;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ErpController extends Controller
{
    private const RESOURCES = [
        'suppliers' => ['masters', 'SUP'], 'customers' => ['masters', 'CUS'], 'species' => ['masters', 'SP'],
        'vehicles' => ['masters', 'VEH'], 'locations' => ['masters', 'LOC'], 'accounts' => ['finance', 'ACC'],
        'journal_entries' => ['finance', 'JV'], 'audit_logs' => ['audit', 'AUD'], 'users' => ['users', 'USR'], 'financial_periods' => ['finance', 'PER'],
    ];

    private function permit(Request $r, string $permission, bool $company = true): int
    {
        abort_unless($r->user()->canDo($permission), 403, 'You do not have permission for this action.');
        if ($company) {
            abort_unless($r->user()->company_id, 409, 'Complete company onboarding first.');
        }

        return (int) $r->user()->company_id;
    }

    public function bootstrap(Request $r)
    {
        $user = $r->user();
        abort_unless($user->active, 403, 'This user is inactive.');
        if ($user->requiresMfa() && ! $user->mfa_confirmed_at) {
            return response()->json(['user' => $user, 'mfa_setup_required' => true, 'company' => null, 'role' => null, 'permissions' => [], 'accounts' => [], 'warehouses' => [], 'roles' => []]);
        }
        if (! Schema::hasTable('data_imports') || ! Schema::hasTable('simple_events')) {
            return response()->json(['message' => 'Database update required. In backend run: php artisan migrate --seed. Existing records will be preserved.'], 503);
        }
        $company = $user->company_id;

        $roles = [];
        if ($user->canDo('users.manage')) {
            $superRoleIds = DB::table('role_permissions as rp')
                ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
                ->where('p.name', 'company.manage')
                ->pluck('rp.role_id')
                ->all();
            $roles = DB::table('roles')->whereNull('company_id')->orWhere('company_id', $company)->get()->map(function ($role) use ($superRoleIds) {
                $role->is_super_admin = in_array($role->id, $superRoleIds, true);

                return $role;
            })->all();
        }

        return response()->json(['user' => $user, 'role' => DB::table('roles')->where('id', $user->role_id)->value('name'),
            'is_super_admin' => $user->isSuperAdmin(),
            'permissions' => $user->permissionNames(),
            'mfa_setup_required' => $user->requiresMfa() && ! $user->mfa_confirmed_at,
            'company' => $company ? DB::table('companies')->find($company) : null,
            'warehouses' => $company ? DB::table('warehouses')->whereIn('id', $user->warehouseIds())->get() : [],
            'accounts' => $company && $user->canDo('finance.view') ? DB::table('accounts')->where('company_id', $company)->orderBy('code')->get() : [],
            'roles' => $roles,
        ]);
    }

    public function onboarding(Request $r)
    {
        $this->permit($r, 'company.manage', false);
        $data = $r->validate(['name' => 'required|string|max:255', 'trade_licence' => 'nullable|string|max:255', 'address' => 'required|string|max:2000',
            'email' => 'nullable|email|max:255', 'phone' => 'nullable|string|max:50', 'legal_entity' => 'nullable|string|max:255', 'vat_registered' => 'required|boolean',
            'trn' => 'nullable|required_if:vat_registered,true|regex:/^[0-9]{15}$/', 'financial_year_month' => 'required|integer|between:1,12',
            'warehouse_name' => 'required|string|max:255', 'warehouse_address' => 'required|string|max:2000']);
        $company = DB::transaction(function () use ($r, $data) {
            $user = User::where('id', $r->user()->id)->lockForUpdate()->first();
            abort_if($user->company_id, 409, 'Company onboarding has already been completed.');
            // This deployment is intentionally single-company. Additional tenants need a separate provisioning flow.
            abort_if(DB::table('companies')->exists(), 409, 'A company already exists in this deployment.');
            $companyData = collect($data)->except(['warehouse_name', 'warehouse_address'])->all();
            $id = DB::table('companies')->insertGetId([...$companyData, 'base_currency' => 'AED', 'timezone' => 'Asia/Dubai', 'created_at' => now(), 'updated_at' => now()]);
            $user->update(['company_id' => $id]);
            $r->setUserResolver(fn () => $user);
            auth()->setUser($user);
            DB::table('warehouses')->insert(['company_id' => $id, 'name' => $data['warehouse_name'], 'address' => $data['warehouse_address'], 'created_at' => now(), 'updated_at' => now()]);
            $chart = [
                ['1000', 'Cash in hand', 'asset', 'cash'], ['1010', 'Bank', 'asset', 'bank'], ['1100', 'Accounts receivable', 'asset', 'receivable'],
                ['1200', 'Raw hide inventory', 'asset', 'raw_inventory'], ['1210', 'Preserved inventory', 'asset', 'finished_inventory'], ['1220', 'Salt and consumables', 'asset', 'materials'],
                ['1230', 'Work in progress', 'asset', 'wip'], ['1500', 'Equipment', 'asset', 'equipment'], ['2000', 'Accounts payable', 'liability', 'payable'],
                ['2100', 'VAT payable', 'liability', 'vat'], ['2200', 'Owner loans', 'liability', 'owner_loan'], ['3000', 'Owner capital', 'equity', 'owner_capital'],
                ['3100', 'Owner drawings', 'equity', 'owner_drawings'], ['3200', 'Retained earnings', 'equity', 'retained_earnings'], ['4000', 'Hide and skin sales', 'revenue', 'sales'],
                ['5000', 'Cost of goods sold', 'cogs', 'cogs'], ['6000', 'Operating expenses', 'expense', 'operating_expense'], ['6010', 'Warehouse rent', 'expense', 'rent'],
                ['6020', 'Vehicle expenses', 'expense', 'vehicle_expense'], ['6030', 'Abnormal inventory losses', 'expense', 'abnormal_loss'],
            ];
            foreach ($chart as [$code,$name,$type,$key]) {
                DB::table('accounts')->insert(['company_id' => $id, 'code' => $code, 'name' => $name, 'type' => $type, 'system_key' => $key, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
            Inbox::send($user->id, $id, 'Workspace ready', 'Company setup is complete. Add your actual business partners and record your owner investment.', 'onboarding-complete');
            Audit::record('onboarded', 'companies', $id);

            return $id;
        });

        return response()->json(['id' => $company], 201);
    }

    public function dashboard(Request $r)
    {
        $company = $this->permit($r, 'dashboard.view');
        $r->validate(['warehouse_id' => 'nullable|integer']);
        $user = $r->user();
        $allowedWarehouses = $user->warehouseIds(true);
        if ($r->filled('warehouse_id')) {
            abort_unless(in_array($r->integer('warehouse_id'), $allowedWarehouses, true), 403);
            $scopedWarehouses = [$r->integer('warehouse_id')];
            $financeWarehouses = $scopedWarehouses;
        } else {
            $scopedWarehouses = $user->warehouseIds();
            $financeWarehouses = $user->isSuperAdmin() ? null : $allowedWarehouses;
        }

        $counts = [];
        if ($user->canDo('masters.view')) {
            foreach (['suppliers', 'customers', 'vehicles', 'species'] as $table) {
                $counts[$table] = DB::table($table)->where('company_id', $company)->count();
            }
            $counts['locations'] = DB::table('locations')->where('company_id', $company)->whereIn('warehouse_id', $scopedWarehouses)->count();
        }
        $stock = DB::table('stock_movements')->where('company_id', $company)->whereIn('batch_id', DB::table('inventory_batches')->whereIn('warehouse_id', $scopedWarehouses)->select('id'))->selectRaw('COALESCE(SUM(pieces),0) as pieces, COALESCE(SUM(weight_kg),0) as weight_kg')->first();
        $data = ['counts' => $counts, 'stock' => $stock, 'finance' => null, 'recent' => [], 'queue' => [
            'trips_to_receive' => [],
            'processing_in_progress' => [],
            'containers_active' => [],
            'pending_approvals' => ['stock_adjustments' => 0, 'material_adjustments' => 0, 'payroll_runs' => 0],
            'low_materials_count' => 0,
            'overdue_invoices_count' => 0,
        ]];
        if ($user->canDo('finance.view')) {
            $rows = Accounting::trialBalance($company, null, null, $financeWarehouses);
            $keys = DB::table('accounts')->where('company_id', $company)->pluck('system_key', 'id');
            $f = ['cash' => '0.00', 'bank' => '0.00', 'capital' => '0.00', 'owner_loans' => '0.00', 'revenue' => '0.00', 'expenses' => '0.00', 'profit' => '0.00'];
            foreach ($rows as $a) {
                if (in_array($keys[$a->id], ['cash', 'bank'])) {
                    $f[$keys[$a->id]] = $a->balance;
                }
                if ($keys[$a->id] === 'owner_capital') {
                    $f['capital'] = bcsub('0', $a->balance, 2);
                }
                if ($keys[$a->id] === 'owner_loan') {
                    $f['owner_loans'] = bcsub('0', $a->balance, 2);
                }
                if ($a->type === 'revenue') {
                    $f['revenue'] = bcsub($f['revenue'], $a->balance, 2);
                }
                if (in_array($a->type, ['expense', 'cogs'])) {
                    $f['expenses'] = bcadd($f['expenses'], $a->balance, 2);
                }
            }
            $f['profit'] = bcsub($f['revenue'], $f['expenses'], 2);
            $data['finance'] = $f;
            $data['recent'] = DB::table('journal_entries')->where('company_id', $company)->when($financeWarehouses !== null, fn ($q) => $q->whereIn('warehouse_id', $financeWarehouses))->orderByDesc('id')->limit(6)->get();
            $today = now()->timezone('Asia/Dubai')->toDateString();
            $data['queue']['overdue_invoices_count'] = DB::table('supplier_invoices')
                ->where('company_id', $company)
                ->whereIn('warehouse_id', $scopedWarehouses)
                ->where('due_on', '<', $today)
                ->where('status', '!=', 'paid')
                ->count();
        }
        if ($user->canDo('operations.view')) {
            $warehouseNames = DB::table('warehouses')->whereIn('id', $scopedWarehouses)->pluck('name', 'id');
            $data['queue']['trips_to_receive'] = DB::table('collection_trips as t')
                ->leftJoin('employees as e', 'e.id', '=', 't.driver_id')
                ->where('t.company_id', $company)
                ->whereIn('t.warehouse_id', $scopedWarehouses)
                ->where('t.status', 'collecting')
                ->orderBy('t.date')
                ->orderBy('t.id')
                ->limit(6)
                ->select('t.id', 't.reference', 't.date', 't.warehouse_id', 'e.name as driver')
                ->get()
                ->map(function ($t) use ($warehouseNames) {
                    $t->warehouse = $warehouseNames[$t->warehouse_id] ?? '';
                    $t->pickups_count = DB::table('collection_items')->where('trip_id', $t->id)->count();

                    return $t;
                })->all();
            $data['queue']['processing_in_progress'] = DB::table('processing_orders as p')
                ->where('p.company_id', $company)
                ->whereIn('p.warehouse_id', $scopedWarehouses)
                ->where('p.status', 'in_progress')
                ->orderBy('p.date')
                ->orderBy('p.id')
                ->limit(6)
                ->select('p.id', 'p.reference', 'p.date', 'p.warehouse_id')
                ->get()
                ->map(function ($p) use ($warehouseNames) {
                    $p->warehouse = $warehouseNames[$p->warehouse_id] ?? '';
                    $p->input_pieces = (int) DB::table('processing_inputs')->where('processing_id', $p->id)->sum('pieces');

                    return $p;
                })->all();
            $data['queue']['containers_active'] = DB::table('containers as c')
                ->where('c.company_id', $company)
                ->whereIn('c.warehouse_id', $scopedWarehouses)
                ->whereIn('c.status', ['reserved', 'dispatched', 'delivered'])
                ->orderByDesc('c.id')
                ->limit(6)
                ->select('c.id', 'c.reference', 'c.container_number', 'c.status', 'c.warehouse_id')
                ->get()
                ->map(function ($c) use ($warehouseNames) {
                    $c->warehouse = $warehouseNames[$c->warehouse_id] ?? '';

                    return $c;
                })->all();
            $data['queue']['pending_approvals']['stock_adjustments'] = DB::table('stock_adjustments')
                ->where('company_id', $company)
                ->whereIn('warehouse_id', $scopedWarehouses)
                ->where('status', 'pending')
                ->count();
            $data['queue']['pending_approvals']['material_adjustments'] = DB::table('material_adjustments')
                ->where('company_id', $company)
                ->whereIn('warehouse_id', $scopedWarehouses)
                ->where('status', 'pending')
                ->count();
            $low = 0;
            $reorderMaterials = DB::table('material_items')->where('company_id', $company)->where('active', true)->where('reorder_level', '>', 0)->get();
            foreach ($reorderMaterials as $material) {
                foreach ($scopedWarehouses as $wId) {
                    $qty = (string) DB::table('material_movements as m')->join('material_lots as l', 'l.id', '=', 'm.lot_id')->where('l.warehouse_id', $wId)->where('l.material_id', $material->id)->sum('m.quantity');
                    if (bccomp($qty, (string) $material->reorder_level, 3) < 0) {
                        $low++;
                    }
                }
            }
            $data['queue']['low_materials_count'] = $low;
        }
        if ($user->canDo('hr.view')) {
            $data['queue']['pending_approvals']['payroll_runs'] = DB::table('payroll_runs')
                ->where('company_id', $company)
                ->whereIn('warehouse_id', $scopedWarehouses)
                ->where('status', 'draft')
                ->count();
        }

        return response()->json($data);
    }

    private function resource(Request $r, string $resource, bool $write = false): int
    {
        abort_unless(isset(self::RESOURCES[$resource]), 404);
        $group = self::RESOURCES[$resource][0];
        if ($write && $group === 'masters') {
            return $this->permit($r, $r->isMethod('post') ? 'masters.create' : 'masters.edit');
        }
        $permission = $group === 'users' ? 'users.manage' : ($group === 'audit' ? 'audit.view' : $group.'.'.($write ? ($group === 'finance' ? 'post' : 'manage') : 'view'));

        return $this->permit($r, $permission);
    }

    public function index(Request $r, string $resource)
    {
        $company = $this->resource($r, $resource);
        $r->validate(['q' => 'nullable|string|max:200', 'page' => 'nullable|integer|min:1', 'active' => 'nullable|in:0,1', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $q = DB::table($resource)->where('company_id', $company);
        if ($resource === 'locations') {
            $q->whereIn('warehouse_id', $r->user()->warehouseIds());
        }
        if ($resource === 'journal_entries' && ! $r->user()->isSuperAdmin()) {
            $q->where(function ($query) use ($r) {
                $ids = $r->user()->warehouseIds(true);
                $query->whereIn('warehouse_id', $ids)->orWhereExists(fn ($l) => $l->selectRaw('1')->from('journal_entry_lines')->whereColumn('journal_entry_id', 'journal_entries.id')->whereIn('warehouse_id', $ids));
            });
        }
        $search = match ($resource) {
            'journal_entries' => 'description','audit_logs' => 'action','financial_periods' => null,default => 'name'
        };
        if ($search && $r->filled('q')) {
            $q->whereLike($search, '%'.$r->string('q').'%');
        }
        if ($r->filled('active') && in_array($resource, ['suppliers', 'customers', 'vehicles', 'locations', 'species', 'accounts', 'users'])) {
            $q->where('active', $r->input('active') === '1');
        }
        if ($resource === 'journal_entries') {
            if ($r->filled('from')) {
                $q->where('date', '>=', $r->input('from'));
            }
            if ($r->filled('to')) {
                $q->where('date', '<=', $r->input('to'));
            }
        }
        if ($resource === 'users') {
            $q->select('id', 'name', 'email', 'role_id', 'active', 'all_warehouses', 'created_at');
        }
        $page = $q->orderByDesc('id')->paginate(20);
        if ($resource === 'users') {
            $page->getCollection()->transform(function ($u) {
                $u->warehouse_ids = DB::table('user_warehouses')->where('user_id', $u->id)->pluck('warehouse_id');

                return $u;
            });
        }
        if ($resource === 'journal_entries') {
            $lines = DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->whereIn('journal_entry_id', $page->getCollection()->pluck('id'))->when(! $r->user()->isSuperAdmin(), fn ($q) => $q->whereIn('l.warehouse_id', $r->user()->warehouseIds(true)))->select('l.*', 'a.code', 'a.name')->get()->groupBy('journal_entry_id');
            $reversals = DB::table('journal_entries')->whereIn('reverses_id', $page->getCollection()->pluck('id'))->pluck('id', 'reverses_id');
            $page->getCollection()->transform(function ($j) use ($lines, $reversals) {
                $j->lines = $lines->get($j->id, collect());
                $j->reversed_by = $reversals->get($j->id);

                return $j;
            });
        }
        $fileTypeMap = [
            'suppliers' => 'supplier',
            'customers' => 'customer',
            'vehicles' => 'vehicle',
            'journal_entries' => 'journal_entry',
        ];
        if (isset($fileTypeMap[$resource])) {
            $counts = ListRecordFilesAction::countsFor($company, $fileTypeMap[$resource], $page->getCollection()->pluck('id')->all());
            $page->getCollection()->transform(function ($item) use ($counts) {
                $item->files_count = $counts[$item->id] ?? 0;

                return $item;
            });
        }

        return response()->json($page);
    }

    private function masterRules(string $resource, int $company, ?int $id = null): array
    {
        $rules = ['name' => 'required|string|max:255', 'active' => 'sometimes|boolean'];
        if (in_array($resource, ['suppliers', 'customers'])) {
            $rules += ['contact_person' => 'nullable|string|max:255', 'email' => 'nullable|email|max:255', 'phone' => 'nullable|string|max:50', 'country' => 'nullable|string|max:100', 'emirate' => 'nullable|string|max:100', 'address' => 'nullable|string|max:2000', 'notes' => 'nullable|string|max:2000'];
        }
        if ($resource === 'species') {
            $rules['name'] = ['required', 'string', 'max:255', Rule::unique('species')->where('company_id', $company)->ignore($id)];
        }
        if ($resource === 'vehicles') {
            $rules += ['plate_number' => ['required', 'string', 'max:50', Rule::unique('vehicles')->where('company_id', $company)->ignore($id)], 'capacity_kg' => 'required|numeric|min:0|max:99999999999.999|decimal:0,3'];
        }
        if ($resource === 'locations') {
            $rules += ['code' => ['required', 'string', 'max:50', Rule::unique('locations')->where('company_id', $company)->ignore($id)], 'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('company_id', $company)]];
        }
        if ($resource === 'accounts') {
            $rules += ['code' => ['required', 'string', 'max:20', Rule::unique('accounts')->where('company_id', $company)->ignore($id)], 'type' => 'required|in:asset,liability,equity,revenue,expense,cogs'];
        }

        return $rules;
    }

    public function store(Request $r, string $resource)
    {
        $company = $this->resource($r, $resource, true);
        abort_unless(in_array($resource, ['suppliers', 'customers', 'vehicles', 'species', 'locations', 'accounts']), 405);
        $data = $r->validate($this->masterRules($resource, $company));
        if ($resource === 'locations') {
            abort_unless($r->user()->canAccessWarehouse((int) $data['warehouse_id']), 403);
        }
        $id = DB::transaction(function () use ($r, $resource, $company, $data) {
            if (in_array($resource, ['suppliers', 'customers', 'vehicles'])) {
                $data['reference'] = Numbering::next($company, self::RESOURCES[$resource][1]);
            }
            if (in_array($resource, ['suppliers', 'customers'])) {
                $data['created_by'] = $r->user()->id;
            }
            $id = DB::table($resource)->insertGetId([...$data, 'company_id' => $company, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('created', $resource, $id);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function update(Request $r, string $resource, int $id)
    {
        $company = $this->resource($r, $resource, true);
        abort_unless(in_array($resource, ['suppliers', 'customers', 'vehicles', 'species', 'locations', 'accounts']), 405);
        $data = $r->validate($this->masterRules($resource, $company, $id));
        if ($resource === 'locations') {
            abort_unless($r->user()->canAccessWarehouse((int) $data['warehouse_id']), 403);
            $old = DB::table('locations')->where('company_id', $company)->where('id', $id)->first();
            abort_unless($old && $r->user()->canAccessWarehouse($old->warehouse_id), 403);
            abort_if((int) $data['warehouse_id'] !== $old->warehouse_id && DB::table('inventory_batches')->where('location_id', $id)->exists(), 409, 'Used locations cannot move to another warehouse.');
        }

        return DB::transaction(function () use ($resource, $company, $id, $data) {
            $row = DB::table($resource)->where('company_id', $company)->where('id', $id)->lockForUpdate()->first();
            abort_unless($row, 404);
            if ($resource === 'accounts' && ($row->system_key || DB::table('journal_entry_lines')->where('account_id', $id)->exists())) {
                if ($data['type'] !== $row->type || $data['code'] !== $row->code || isset($data['active']) && ! $data['active']) {
                    throw ValidationException::withMessages(['account' => 'Used or system accounts cannot be reclassified or deactivated.']);
                }
            }
            DB::table($resource)->where('id', $id)->update([...$data, 'updated_at' => now()]);
            Audit::record('updated', $resource, $id, ['fields' => array_keys($data)]);

            return response()->json(['id' => $id]);
        });
    }

    private function postingData(Request $r): array
    {
        return $r->validate(['date' => 'required|date_format:Y-m-d', 'description' => 'required|string|max:500', 'idempotency_key' => 'required|uuid']);
    }

    private function moneyRule(): array
    {
        return ['required', 'regex:/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/', 'numeric', 'gt:0'];
    }

    private function systemAccount(int $company, string $key): int
    {
        return (int) DB::table('accounts')->where('company_id', $company)->where('system_key', $key)->value('id');
    }

    public function capital(Request $r)
    {
        $company = $this->permit($r, 'company.manage');
        $d = $this->postingData($r);
        $v = $r->validate(['amount' => $this->moneyRule(), 'kind' => 'required|in:contribution,withdrawal,loan,loan_repayment', 'funding_account_id' => ['required', Rule::exists('accounts', 'id')->where('company_id', $company)->whereIn('system_key', ['cash', 'bank'])]]);
        $counter = $this->systemAccount($company, match ($v['kind']) {
            'contribution' => 'owner_capital','withdrawal' => 'owner_drawings',default => 'owner_loan'
        });
        $incoming = in_array($v['kind'], ['contribution', 'loan']);
        $lines = [['account_id' => $v['funding_account_id'], 'debit' => $incoming ? $v['amount'] : '0', 'credit' => $incoming ? '0' : $v['amount']], ['account_id' => $counter, 'debit' => $incoming ? '0' : $v['amount'], 'credit' => $incoming ? $v['amount'] : '0']];
        $id = DB::transaction(function () use ($company, $d, $v, $lines) {
            $id = Accounting::post($company, [...$d, 'source_type' => 'capital_'.$v['kind'], 'lines' => $lines]);
            DB::table('owner_capital_transactions')->insertOrIgnore(['company_id' => $company, 'journal_entry_id' => $id, 'kind' => $v['kind'], 'amount' => $v['amount'], 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function expense(Request $r)
    {
        $company = $this->permit($r, 'finance.post');
        abort_unless($r->user()->isSuperAdmin(), 403, 'Use warehouse operation forms for warehouse-specific financial postings.');
        $d = $this->postingData($r);
        $v = $r->validate(['amount' => $this->moneyRule(), 'expense_account_id' => ['required', Rule::exists('accounts', 'id')->where('company_id', $company)->where('type', 'expense')], 'funding_account_id' => ['required', Rule::exists('accounts', 'id')->where('company_id', $company)->whereIn('system_key', ['cash', 'bank'])]]);
        $id = DB::transaction(function () use ($company, $d, $v) {
            $id = Accounting::post($company, [...$d, 'source_type' => 'expense', 'lines' => [['account_id' => $v['expense_account_id'], 'debit' => $v['amount'], 'credit' => '0'], ['account_id' => $v['funding_account_id'], 'debit' => '0', 'credit' => $v['amount']]]]);
            DB::table('expenses')->insertOrIgnore(['company_id' => $company, 'journal_entry_id' => $id, 'description' => $d['description'], 'amount' => $v['amount'], 'created_at' => now(), 'updated_at' => now()]);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }

    public function journal(Request $r)
    {
        $company = $this->permit($r, 'finance.post');
        abort_unless($r->user()->isSuperAdmin(), 403, 'Use warehouse operation forms for warehouse-specific financial postings.');
        $d = $this->postingData($r);
        $v = $r->validate(['lines' => 'required|array|min:2|max:100', 'lines.*.account_id' => 'required|integer', 'lines.*.debit' => ['required', 'regex:/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/'], 'lines.*.credit' => ['required', 'regex:/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/']]);

        return response()->json(['id' => Accounting::post($company, [...$d, 'lines' => $v['lines']])], 201);
    }

    public function reverse(Request $r, int $id)
    {
        $company = $this->permit($r, 'finance.reverse');
        abort_unless($r->user()->isSuperAdmin(), 403);
        $d = $this->postingData($r);
        $reverse = DB::transaction(function () use ($company, $id, $d) {
            DB::table('companies')->where('id', $company)->lockForUpdate()->first();
            $original = DB::table('journal_entries')->where('company_id', $company)->where('id', $id)->first();
            abort_unless($original, 404);
            abort_if(str_starts_with($original->source_type, 'operation_'), 409, 'Operational journals must be corrected through their stock or settlement workflows.');
            $existing = DB::table('journal_entries')->where('reverses_id', $id)->first();
            if ($existing && $existing->idempotency_key !== $d['idempotency_key']) {
                abort(409, 'This journal is already reversed.');
            }
            abort_if($original->reverses_id, 409, 'Reversals cannot be reversed. Post an authorized correction.');
            $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $id)->get()->map(fn ($l) => ['account_id' => $l->account_id, 'debit' => $l->credit, 'credit' => $l->debit])->all();

            return Accounting::post($company, [...$d, 'source_type' => 'reversal', 'reverses_id' => $id, 'lines' => $lines]);
        });

        return response()->json(['id' => $reverse], 201);
    }

    private function reportData(Request $r): array
    {
        $company = $this->permit($r, 'finance.view');
        $d = $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);

        return Accounting::trialBalance($company, $d['from'] ?? null, $d['to'] ?? null, $r->user()->isSuperAdmin() ? null : $r->user()->warehouseIds(true));
    }

    public function trialBalance(Request $r)
    {
        return response()->json(['data' => $this->reportData($r)]);
    }

    public function trialBalanceCsv(Request $r)
    {
        $this->permit($r, 'finance.export');
        $rows = $this->reportData($r);

        return response()->streamDownload(function () use ($rows) {
            $f = fopen('php://output', 'w');
            fputcsv($f, ['Code', 'Account', 'Type', 'Debit AED', 'Credit AED', 'Balance AED'], ',', '"', '');
            foreach ($rows as $a) {
                fputcsv($f, array_map(fn ($v) => preg_match('/^[=+@\-]/', (string) $v) ? "'".$v : $v, [$a->code, $a->name, $a->type, $a->debit, $a->credit, $a->balance]), ',', '"', '');
            }fclose($f);
        }, 'trial-balance.csv', ['Content-Type' => 'text/csv']);
    }

    public function period(Request $r)
    {
        $company = $this->permit($r, 'periods.manage');
        $data = $r->validate(['starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on']);
        $id = DB::transaction(function () use ($r, $company, $data) {
            DB::table('companies')->where('id', $company)->lockForUpdate()->first();
            $id = DB::table('financial_periods')->insertGetId([...$data, 'company_id' => $company, 'locked' => true, 'created_by' => $r->user()->id, 'created_at' => now(), 'updated_at' => now()]);
            Audit::record('locked', 'financial_periods', $id, $data);

            return $id;
        });

        return response()->json(['id' => $id], 201);
    }
}
