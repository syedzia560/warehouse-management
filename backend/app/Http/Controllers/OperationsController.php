<?php

namespace App\Http\Controllers;

use App\Actions\Files\ListRecordFilesAction;
use App\Models\User;
use App\Services\Audit;
use App\Services\Decimal;
use App\Services\Numbering;
use App\Services\Operations;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OperationsController extends Controller
{
    private const RESOURCES = ['material-issues' => ['material_issues', 'operations.view'], 'bills' => ['expense_bills', 'finance.view'], 'warehouses' => ['warehouses', 'operations.view'], 'employees' => ['employees', 'hr.view'], 'employee-rates' => ['employee_rates', 'hr.view'], 'trips' => ['collection_trips', 'operations.view'], 'materials' => ['material_items', 'operations.view'], 'material-lots' => ['material_lots', 'operations.view'], 'processing' => ['processing_orders', 'operations.view'], 'batches' => ['inventory_batches', 'operations.view'], 'containers' => ['containers', 'operations.view'], 'sales' => ['confirmed_sales', 'finance.view'], 'costs' => ['operation_costs', 'finance.view'], 'work' => ['work_entries', 'hr.view'], 'employee-payments' => ['employee_payments', 'hr.view'], 'attendance' => ['employee_attendance', 'hr.view'], 'leave' => ['employee_leave', 'hr.view'], 'transfers' => ['stock_transfers', 'operations.view'], 'customer-receipts' => ['customer_receipts', 'finance.view']];

    private const BASES = 'monthly,day,hour,piece,kg,job';

    private function authorize(Request $r, string $permission): Operations
    {
        abort_unless($r->user()->canDo($permission), 403);
        abort_unless($r->user()->company_id, 409, 'Complete company onboarding first.');

        return new Operations($r->user());
    }

    private function money(bool $positive = false, int $scale = 2): array
    {
        return ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,'.$scale.'})?$/', 'numeric', $positive ? 'gt:0' : 'min:0'];
    }

    private function qty(bool $positive = true): array
    {
        return ['required', 'numeric', $positive ? 'gt:0' : 'min:0', 'max:99999999.999', 'decimal:0,3'];
    }

    private function common(): array
    {
        return ['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'warehouse_id' => 'required|integer'];
    }

    private function scoped(Request $r, string $table, ?string $column = 'warehouse_id')
    {
        $q = DB::table($table)->where('company_id', $r->user()->company_id);
        if ($table === 'warehouses') {
            return $q->when(! $r->user()->canDo('company.manage'), fn ($q) => $q->whereIn('id', $r->user()->warehouseIds(true)));
        }
        if ($column) {
            $q->whereIn($column, $r->user()->warehouseIds(true));
        }
        if ($column && $r->filled('warehouse_id')) {
            $q->where($column, $r->integer('warehouse_id'));
        }

        return $q;
    }

    public function index(Request $r, string $resource)
    {
        abort_unless(isset(self::RESOURCES[$resource]), 404);
        [$table,$permission] = self::RESOURCES[$resource];
        $this->authorize($r, $permission);
        $r->validate(['warehouse_id' => 'nullable|integer', 'q' => 'nullable|string|max:100', 'page' => 'nullable|integer|min:1']);
        if ($r->filled('warehouse_id')) {
            abort_unless(in_array($r->integer('warehouse_id'), $r->user()->warehouseIds(true)), 403);
        }
        $q = $this->scoped($r, $table, in_array($table, ['material_items', 'employee_rates']) ? null : 'warehouse_id');
        if ($table === 'employee_rates') {
            $q->whereIn('employee_id', $this->scoped($r, 'employees')->select('id'));
        }
        $field = match ($resource) {
            'warehouses','employees','materials' => 'name','costs','bills' => 'description','employee-rates','work' => 'job_type','employee-payments','attendance','leave','transfers','customer-receipts','material-issues' => null,default => 'reference'
        };
        if ($r->filled('q')) {
            $pattern = '%'.$r->input('q').'%';
            if ($resource === 'containers') {
                $q->where(fn ($sub) => $sub->whereLike('reference', $pattern)->orWhereLike('container_number', $pattern));
            } elseif ($field) {
                $q->whereLike($field, $pattern);
            }
        }
        $page = $q->orderByDesc('id')->paginate(20);
        $cache = $this->preload($page->getCollection(), $resource);
        $page->getCollection()->transform(fn ($row) => $this->enrich($r, $resource, $row, false, $cache));

        return response()->json($page);
    }

    public function show(Request $r, string $resource, int $id)
    {
        abort_unless(isset(self::RESOURCES[$resource]), 404);
        [$table,$permission] = self::RESOURCES[$resource];
        $ops = $this->authorize($r, $permission);
        $row = $ops->row($table, $id);
        if (isset($row->warehouse_id)) {
            abort_unless(in_array($row->warehouse_id, $r->user()->warehouseIds(true)), 403);
        }if ($resource === 'warehouses') {
            abort_unless(in_array($id, $r->user()->warehouseIds(true)), 403);
        }if ($resource === 'employee-rates') {
            abort_unless(in_array($ops->row('employees', $row->employee_id)->warehouse_id, $r->user()->warehouseIds(true)), 403);
        }

        return response()->json($this->enrich($r, $resource, $row, true));
    }

    private function preload(Collection $rows, string $resource): array
    {
        if ($rows->isEmpty()) {
            return [];
        }
        $warehouseIds = $rows->pluck('warehouse_id')->merge($rows->pluck('destination_warehouse_id'))->filter()->unique()->values()->all();
        $employeeIds = $rows->pluck('employee_id')->merge($rows->pluck('driver_id'))->filter()->unique()->values()->all();
        $cache = [
            'warehouses' => $warehouseIds ? DB::table('warehouses')->whereIn('id', $warehouseIds)->pluck('name', 'id')->all() : [],
            'employees' => $employeeIds ? DB::table('employees')->whereIn('id', $employeeIds)->pluck('name', 'id')->all() : [],
        ];
        if ($resource === 'trips') {
            $vehicleIds = $rows->pluck('vehicle_id')->filter()->unique()->values()->all();
            $tripIds = $rows->pluck('id')->all();
            $pickups = DB::table('collection_items as c')
                ->join('suppliers as s', 's.id', '=', 'c.supplier_id')
                ->join('species as p', 'p.id', '=', 'c.species_id')
                ->whereIn('c.trip_id', $tripIds)
                ->select('c.*', 's.name as supplier', 'p.name as species')
                ->get();
            $itemIds = $pickups->pluck('id')->all();
            $received = $itemIds ? DB::table('goods_receipt_items')->whereIn('collection_item_id', $itemIds)->selectRaw('collection_item_id, COALESCE(SUM(received_pieces),0) as pieces, COALESCE(SUM(received_kg),0) as kg')->groupBy('collection_item_id')->get()->keyBy('collection_item_id') : collect();
            foreach ($pickups as $pickup) {
                $rec = $received->get($pickup->id);
                $pickup->received_pieces = (int) ($rec->pieces ?? 0);
                $pickup->received_kg = (string) ($rec->kg ?? '0');
            }
            $cache['vehicles'] = $vehicleIds ? DB::table('vehicles')->whereIn('id', $vehicleIds)->pluck('plate_number', 'id')->all() : [];
            $cache['pickups'] = $pickups->groupBy('trip_id');
        }
        if ($resource === 'batches') {
            $batchIds = $rows->pluck('id')->all();
            $speciesIds = $rows->pluck('species_id')->filter()->unique()->values()->all();
            $locationIds = $rows->pluck('location_id')->filter()->unique()->values()->all();
            $supplierIds = $rows->pluck('supplier_id')->filter()->unique()->values()->all();
            $cache['stock_balances'] = DB::table('stock_movements')->whereIn('batch_id', $batchIds)->selectRaw('batch_id, COALESCE(SUM(pieces),0) as pieces, COALESCE(SUM(weight_kg),0) as weight_kg, COALESCE(SUM(value_aed),0) as value_aed')->groupBy('batch_id')->get()->keyBy('batch_id');
            $cache['stock_reserved'] = DB::table('stock_reservations')->whereIn('batch_id', $batchIds)->where('active', true)->selectRaw('batch_id, COALESCE(SUM(pieces),0) as pieces, COALESCE(SUM(weight_kg),0) as weight_kg')->groupBy('batch_id')->get()->keyBy('batch_id');
            $cache['species'] = $speciesIds ? DB::table('species')->whereIn('id', $speciesIds)->pluck('name', 'id')->all() : [];
            $cache['locations'] = $locationIds ? DB::table('locations')->whereIn('id', $locationIds)->pluck('name', 'id')->all() : [];
            $cache['suppliers'] = $supplierIds ? DB::table('suppliers')->whereIn('id', $supplierIds)->pluck('name', 'id')->all() : [];
        }
        if ($resource === 'material-lots') {
            $lotIds = $rows->pluck('id')->all();
            $materialIds = $rows->pluck('material_id')->filter()->unique()->values()->all();
            $cache['material_balances'] = DB::table('material_movements')->whereIn('lot_id', $lotIds)->selectRaw('lot_id, COALESCE(SUM(quantity),0) as quantity, COALESCE(SUM(value_aed),0) as value_aed')->groupBy('lot_id')->get()->keyBy('lot_id');
            $cache['material_items'] = $materialIds ? DB::table('material_items')->whereIn('id', $materialIds)->get()->keyBy('id') : collect();
        }
        if ($resource === 'sales') {
            $saleIds = $rows->pluck('id')->all();
            $customerIds = $rows->pluck('customer_id')->filter()->unique()->values()->all();
            $cache['customers'] = $customerIds ? DB::table('customers')->whereIn('id', $customerIds)->pluck('name', 'id')->all() : [];
            $cache['sale_allocated'] = DB::table('containers')->whereIn('sale_id', $saleIds)->where('status', '!=', 'cancelled')->selectRaw('sale_id, COALESCE(SUM(revenue),0) as allocated')->groupBy('sale_id')->pluck('allocated', 'sale_id')->all();
        }
        if ($resource === 'warehouses') {
            $cache['warehouse_files'] = ListRecordFilesAction::countsFor((int) ($rows->first()->company_id ?? 0), 'warehouse', $rows->pluck('id')->all());
        }

        return $cache;
    }

    private function enrich(Request $r, string $resource, object $row, bool $detail = false, array $cache = []): object
    {
        if ($resource === 'warehouses') {
            $row->files_count = isset($cache['warehouse_files'])
                ? ($cache['warehouse_files'][$row->id] ?? 0)
                : (ListRecordFilesAction::countsFor($r->user()->company_id, 'warehouse', [$row->id])[$row->id] ?? 0);
        }
        if (isset($row->warehouse_id)) {
            $row->warehouse = $cache['warehouses'][$row->warehouse_id] ?? DB::table('warehouses')->where('id', $row->warehouse_id)->value('name');
        }
        if (isset($row->employee_id)) {
            $row->employee = $cache['employees'][$row->employee_id] ?? DB::table('employees')->where('id', $row->employee_id)->value('name');
        }
        if ($resource === 'trips') {
            $row->driver = $cache['employees'][$row->driver_id] ?? DB::table('employees')->where('id', $row->driver_id)->value('name');
            $row->vehicle = $cache['vehicles'][$row->vehicle_id] ?? DB::table('vehicles')->where('id', $row->vehicle_id)->value('plate_number');
            if (isset($cache['pickups'])) {
                $row->pickups = $cache['pickups']->get($row->id, collect());
            } else {
                $row->pickups = DB::table('collection_items as c')->join('suppliers as s', 's.id', '=', 'c.supplier_id')->join('species as p', 'p.id', '=', 'c.species_id')->where('c.trip_id', $row->id)->select('c.*', 's.name as supplier', 'p.name as species')->get();
                foreach ($row->pickups as $pickup) {
                    $pickup->received_pieces = (int) DB::table('goods_receipt_items')->where('collection_item_id', $pickup->id)->sum('received_pieces');
                    $pickup->received_kg = (string) DB::table('goods_receipt_items')->where('collection_item_id', $pickup->id)->sum('received_kg');
                }
            }
        }
        if ($resource === 'transfers') {
            $row->destination_warehouse = $cache['warehouses'][$row->destination_warehouse_id] ?? DB::table('warehouses')->where('id', $row->destination_warehouse_id)->value('name');
        }
        if ($resource === 'batches') {
            $b = isset($cache['stock_balances']) ? ($cache['stock_balances']->get($row->id) ?? (object) ['pieces' => 0, 'weight_kg' => '0', 'value_aed' => '0']) : Operations::balance($row->id);
            foreach ((array) $b as $k => $v) {
                if ($k !== 'batch_id') {
                    $row->$k = $v;
                }
            }
            $reserved = isset($cache['stock_reserved']) ? ($cache['stock_reserved']->get($row->id) ?? (object) ['pieces' => 0, 'weight_kg' => '0']) : DB::table('stock_reservations')->where('batch_id', $row->id)->where('active', true)->selectRaw('COALESCE(SUM(pieces),0) as pieces,COALESCE(SUM(weight_kg),0) as weight_kg')->first();
            $row->reserved_pieces = (int) $reserved->pieces;
            $row->available_pieces = (int) $row->pieces - (int) $reserved->pieces;
            $row->available_kg = bcsub((string) $row->weight_kg, (string) $reserved->weight_kg, 3);
            $row->species = $cache['species'][$row->species_id] ?? DB::table('species')->where('id', $row->species_id)->value('name');
            $row->location = $cache['locations'][$row->location_id] ?? DB::table('locations')->where('id', $row->location_id)->value('name');
            $row->supplier = $row->supplier_id ? ($cache['suppliers'][$row->supplier_id] ?? DB::table('suppliers')->where('id', $row->supplier_id)->value('name')) : null;
            if ($detail) {
                $origins = $this->origins($row->id, $r->user()->company_id);
                $row->origins = $origins['origins'];
                $row->trace_complete = $origins['trace_complete'];
                $row->movements = DB::table('stock_movements')->where('batch_id', $row->id)->orderBy('id')->get();
                $row->sources = DB::table('batch_lineage as l')->join('inventory_batches as b', 'b.id', '=', 'l.source_batch_id')->where('l.batch_id', $row->id)->select('b.id', 'b.reference', 'b.supplier_id', 'l.kind')->get();
            }
        }
        if ($resource === 'material-lots') {
            $b = isset($cache['material_balances']) ? ($cache['material_balances']->get($row->id) ?? (object) ['quantity' => '0', 'value_aed' => '0']) : Operations::materialBalance($row->id);
            $row->quantity = $b->quantity;
            $row->value_aed = $b->value_aed;
            $m = isset($cache['material_items']) ? $cache['material_items']->get($row->material_id) : DB::table('material_items')->find($row->material_id);
            $row->material = $m->name;
            $row->unit = $m->unit;
            if ($detail) {
                $row->movements = DB::table('material_movements')->where('lot_id', $row->id)->orderBy('id')->get();
            }
        }
        if ($resource === 'processing') {
            $row->total_cost = bcadd((string) $row->input_cost, (string) DB::table('operation_costs')->where('processing_id', $row->id)->sum('amount'), 2);
            $row->inputs = DB::table('processing_inputs as p')->join('inventory_batches as b', 'b.id', '=', 'p.batch_id')->where('processing_id', $row->id)->select('p.*', 'b.reference')->get();
            $row->materials = DB::table('material_consumption as c')->join('material_lots as l', 'l.id', '=', 'c.lot_id')->join('material_items as m', 'm.id', '=', 'l.material_id')->where('processing_id', $row->id)->select('c.*', 'l.reference', 'm.name')->get();
            $row->outputs = DB::table('processing_outputs as o')->join('inventory_batches as b', 'b.id', '=', 'o.batch_id')->where('processing_id', $row->id)->select('o.*', 'b.reference', 'b.grade')->get();
            $row->piece_yield = $row->status === 'completed' ? bcdiv(bcmul((string) $row->outputs->sum('pieces'), '100', 4), (string) $row->input_pieces, 2) : null;
        }
        if ($resource === 'containers') {
            $sale = DB::table('confirmed_sales')->find($row->sale_id);
            $row->customer = DB::table('customers')->where('id', $sale->customer_id)->value('name');
            $row->destination = $sale->destination;
            $row->currency = $sale->currency;
            $row->recognition = $sale->recognition;
            $row->items = DB::table('stock_reservations as r')->join('inventory_batches as b', 'b.id', '=', 'r.batch_id')->where('r.container_id', $row->id)->select('r.*', 'b.reference', 'b.grade')->get();
            $estimate = '0.00';
            foreach ($row->items as $i) {
                $b = Operations::balance($i->batch_id);
                if ($row->status === 'reserved' && $b->pieces > 0) {
                    $estimate = bcadd($estimate, Decimal::ratio((string) $b->value_aed, $i->pieces, $b->pieces), 2);
                }
            }$row->estimated_stock_cost = $row->status === 'reserved' ? $estimate : $row->stock_cost;
            $row->shipment_expenses = bcadd((string) DB::table('operation_costs')->where('container_id', $row->id)->sum('amount'), (string) DB::table('material_issues')->where('container_id', $row->id)->sum('cost'), 2);
            $returns = (new Operations($r->user()))->customerReturnTotals($row->id);
            $row->return_credit = $returns['credit'];
            $row->return_credit_aed = $returns['credit_aed'];
            $row->returned_stock_cost = $returns['cost'];
            $row->net_revenue = bcsub((string) $row->revenue, $returns['credit'], 2);
            $row->net_revenue_aed = bcsub((string) $row->revenue_aed, $returns['credit_aed'], 2);
            $row->contribution_profit = bcsub(bcsub($row->net_revenue_aed, bcsub((string) $row->estimated_stock_cost, $returns['cost'], 2), 2), $row->shipment_expenses, 2);
            $row->paid_original = (string) DB::table('customer_receipts')->where('container_id', $row->id)->sum('amount');
            $row->outstanding_original = bcsub($row->net_revenue, $row->paid_original, 2);
            $row->profit_status = $row->status === 'closed' ? 'Finalized' : ($row->recognized ? 'Recognized; costs open' : 'Estimated');
            if ($detail) {
                $row->payments = DB::table('customer_receipts')->where('container_id', $row->id)->orderBy('id')->get();
            }
        }
        if ($resource === 'sales') {
            $row->customer = $cache['customers'][$row->customer_id] ?? DB::table('customers')->where('id', $row->customer_id)->value('name');
            $row->allocated = (string) ($cache['sale_allocated'][$row->id] ?? DB::table('containers')->where('sale_id', $row->id)->where('status', '!=', 'cancelled')->sum('revenue'));
            $row->unallocated = bcsub((string) $row->amount, $row->allocated, 2);
        }
        if ($resource === 'bills') {
            $row->allocations = DB::table('operation_costs')->where('bill_id', $row->id)->get();
        }
        if ($resource === 'employees') {
            $ops = new Operations($r->user());
            $row->balances = $ops->employeeBalance($row->id, $row->warehouse_id);
            $row->rates = DB::table('employee_rates')->where('employee_id', $row->id)->get();
        }
        foreach (['rate', 'amount', 'amount_aed', 'value_aed', 'input_cost', 'cost', 'total_cost', 'abnormal_loss_cost', 'stock_cost', 'total_amount', 'revenue', 'revenue_aed', 'receivable_aed'] as $field) {
            if (isset($row->$field)) {
                $row->$field = Decimal::money((string) $row->$field);
            }
        }
        if (in_array($resource, ['employees', 'employee-rates', 'work', 'employee-payments'])) {
            return $row;
        }

        return $this->redact($r, $row);
    }

    private function origins(int $batch, int $company): array
    {
        $frontier = [$batch];
        $visited = [];
        $receipts = [];
        $depth = 0;
        while ($frontier && $depth++ < 30 && count($visited) < 10000) {
            $ids = array_values(array_diff($frontier, $visited));
            if (! $ids) {
                break;
            }$visited = [...$visited, ...$ids];
            $roots = DB::table('inventory_batches')->where('company_id', $company)->whereIn('id', $ids)->whereNotNull('receipt_item_id')->pluck('receipt_item_id')->all();
            $receipts = [...$receipts, ...$roots];
            $frontier = DB::table('batch_lineage')->whereIn('batch_id', $ids)->pluck('source_batch_id')->all();
        }
        $rows = DB::table('goods_receipt_items as g')->join('collection_items as i', 'i.id', '=', 'g.collection_item_id')->join('collection_trips as t', 't.id', '=', 'i.trip_id')->join('suppliers as s', 's.id', '=', 'i.supplier_id')->join('employees as e', 'e.id', '=', 't.driver_id')->join('vehicles as v', 'v.id', '=', 't.vehicle_id')->whereIn('g.id', array_unique($receipts))->where('t.company_id', $company)->select('s.name as slaughterhouse', 't.reference as collection_trip', 't.date as collection_date', 'e.name as driver', 'v.plate_number')->distinct()->get();

        return ['origins' => $rows, 'trace_complete' => ! $frontier];
    }

    private function normalize(array $d): array
    {
        foreach ($d as $k => $v) {
            if (is_array($v)) {
                $d[$k] = $this->normalize($v);
            } elseif ($v !== null && ($k === 'pieces' || str_ends_with((string) $k, '_pieces') || str_ends_with((string) $k, '_id'))) {
                $d[$k] = (int) $v;
            }
        }

        return $d;
    }

    private function redact(Request $r, mixed $data): mixed
    {
        if ($r->user()->canDo('finance.view')) {
            return $data;
        }
        $hidden = ['rate', 'purchase_cost', 'transport_cost', 'value_aed', 'input_cost', 'cost', 'total_cost', 'abnormal_loss_cost', 'amount', 'revenue', 'revenue_aed', 'stock_cost', 'estimated_stock_cost', 'receivable_aed', 'shipment_expenses', 'contribution_profit', 'paid_original', 'outstanding_original', 'exchange_rate', 'amount_aed', 'ar_settled_aed', 'dispatched_cost', 'net_revenue_aed', 'return_credit', 'return_credit_aed', 'returned_stock_cost', 'net_revenue'];
        if ($data instanceof Collection) {
            return $data->map(fn ($v) => $this->redact($r, $v));
        }
        if (is_object($data)) {
            $copy = clone $data;
            foreach ((array) $copy as $k => $v) {
                if (in_array($k, $hidden)) {
                    unset($copy->$k);
                } else {
                    $copy->$k = $this->redact($r, $v);
                }
            }

            return $copy;
        }
        if (is_array($data)) {
            foreach ($data as $k => $v) {
                if (in_array($k, $hidden)) {
                    unset($data[$k]);
                } else {
                    $data[$k] = $this->redact($r, $v);
                }
            }
        }

        return $data;
    }

    public function options(Request $r)
    {
        abort_unless($r->user()->canDo('operations.view') || $r->user()->canDo('hr.view') || $r->user()->canDo('finance.view'), 403);
        $u = $r->user();
        $c = $u->company_id;
        abort_unless($c, 409);
        $ids = $u->warehouseIds();
        $rawBatches = DB::table('inventory_batches')->where('company_id', $c)->whereIn('warehouse_id', $ids)->orderByDesc('id')->limit(500)->get();
        $batchCache = $this->preload($rawBatches, 'batches');
        $batches = $rawBatches->map(fn ($b) => $this->enrich($r, 'batches', $b, false, $batchCache))->filter(fn ($b) => $b->pieces > 0)->values();
        $rawLots = DB::table('material_lots')->where('company_id', $c)->whereIn('warehouse_id', $ids)->orderByDesc('id')->limit(500)->get();
        $lotCache = $this->preload($rawLots, 'material-lots');
        $lots = $rawLots->map(fn ($m) => $this->enrich($r, 'material-lots', $m, false, $lotCache))->filter(fn ($m) => bccomp((string) $m->quantity, '0', 3) > 0)->values();
        $salesRows = $u->canDo('finance.view') ? $this->scoped($r, 'confirmed_sales')->get() : collect();
        $saleCache = $this->preload($salesRows, 'sales');

        return response()->json(['warehouses' => DB::table('warehouses')->whereIn('id', $ids)->get(), 'locations' => DB::table('locations')->where('company_id', $c)->whereIn('warehouse_id', $ids)->where('active', true)->get(), 'suppliers' => DB::table('suppliers')->where('company_id', $c)->where('active', true)->select('id', 'name')->get(), 'customers' => $u->canDo('finance.view') ? DB::table('customers')->where('company_id', $c)->where('active', true)->select('id', 'name')->get() : [], 'species' => DB::table('species')->where('company_id', $c)->where('active', true)->get(), 'vehicles' => DB::table('vehicles')->where('company_id', $c)->where('active', true)->get(), 'drivers' => DB::table('employees')->where('company_id', $c)->whereIn('warehouse_id', $ids)->where('active', true)->select('id', 'name', 'job_title', 'warehouse_id')->get(), 'employees' => $u->canDo('hr.view') ? $this->scoped($r, 'employees')->where('active', true)->select('id', 'name', 'warehouse_id', 'payment_basis', 'rate')->get() : [], 'users' => $u->canDo('hr.manage') ? DB::table('users')->where('company_id', $c)->when(! $u->isSuperAdmin(), fn ($q) => $q->whereIn('id', DB::table('user_warehouses')->whereIn('warehouse_id', $ids)->select('user_id')))->select('id', 'name', 'email')->get() : [], 'batches' => $u->canDo('operations.view') ? $batches : [], 'material_lots' => $u->canDo('operations.view') ? $lots : [], 'materials' => DB::table('material_items')->where('company_id', $c)->where('active', true)->get(), 'trips' => $this->scoped($r, 'collection_trips')->where('status', 'collecting')->select('id', 'reference', 'warehouse_id')->get(), 'processing' => $this->scoped($r, 'processing_orders')->where('status', 'in_progress')->select('id', 'reference', 'warehouse_id')->get(), 'containers' => $this->scoped($r, 'containers')->whereNotIn('status', ['closed', 'cancelled'])->select('id', 'reference', 'warehouse_id')->get(), 'sales' => $u->canDo('finance.view') ? $salesRows->map(fn ($s) => $this->enrich($r, 'sales', $s, false, $saleCache)) : [], 'funding_accounts' => ($u->canDo('finance.post') || $u->canDo('hr.pay')) ? DB::table('accounts')->where('company_id', $c)->whereIn('system_key', ['cash', 'bank'])->select('id', 'name')->get() : [], 'currencies' => ['AED', ...DB::table('currencies')->where('company_id', $c)->where('active', true)->pluck('code')->all()], 'bases' => explode(',', self::BASES)]);
    }

    public function store(Request $r, string $resource)
    {
        $permission = match ($resource) {
            'warehouses' => 'warehouses.manage','employees','employee-rates','work','attendance','leave' => 'hr.manage','employee-payments' => 'hr.pay','costs','bills','sales','customer-receipts' => 'finance.post','containers' => 'shipments.manage',default => 'operations.manage'
        };
        $ops = $this->authorize($r, $permission);
        if ($resource === 'containers') {
            abort_unless($r->user()->canDo('finance.post'), 403);
        }$common = $this->common();
        $basis = 'required|in:'.self::BASES;
        $rules = match ($resource) {
            'warehouses' => ['idempotency_key' => 'required|uuid', 'name' => 'required|string|max:255', 'address' => 'required|string|max:2000'],
            'employees' => ['idempotency_key' => 'required|uuid', 'warehouse_id' => 'required|integer', 'name' => 'required|string|max:255', 'job_title' => 'required|string|max:100', 'phone' => 'nullable|string|max:50', 'starts_on' => 'required|date_format:Y-m-d', 'payment_basis' => $basis, 'rate' => $this->money(), 'user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where('company_id', $r->user()->company_id)], 'notes' => 'nullable|string|max:2000'],
            'employee-rates' => ['idempotency_key' => 'required|uuid', 'employee_id' => 'required|integer', 'job_type' => 'required|string|max:100', 'basis' => $basis, 'rate' => $this->money()],
            'trips' => [...$common, 'driver_id' => 'required|integer', 'vehicle_id' => 'required|integer', 'allocation_basis' => 'required|in:pieces,kg', 'pickups' => 'required|array|min:1|max:100', 'pickups.*.supplier_id' => 'required|integer', 'pickups.*.species_id' => 'required|integer', 'pickups.*.collected_pieces' => 'required|integer|min:1|max:100000000', 'pickups.*.collected_kg' => $this->qty(), 'pickups.*.purchase_basis' => 'required|in:piece,kg,fixed,contract,free', 'pickups.*.rate' => $this->money(), 'pickups.*.notes' => 'nullable|string|max:1000'],
            'materials' => ['idempotency_key' => 'required|uuid', 'name' => 'required|string|max:255', 'kind' => 'required|in:salt,chemical,packing,other', 'unit' => 'required|string|max:30', 'reorder_level' => $this->qty(false)],
            'material-lots' => [...$common, 'material_id' => 'required|integer', 'supplier_id' => 'nullable|integer', 'quantity' => $this->qty(), 'unit_cost' => $this->money(), 'funding_account_id' => 'nullable|integer'],
            'processing' => [...$common, 'inputs' => 'required|array|min:1|max:100', 'inputs.*.batch_id' => 'required|integer|distinct', 'inputs.*.pieces' => 'required|integer|min:1|max:100000000', 'inputs.*.weight_kg' => $this->qty(), 'materials' => 'present|array|max:100', 'materials.*.lot_id' => 'required|integer|distinct', 'materials.*.quantity' => $this->qty()],
            'bills' => [...$common, 'bill_reference' => 'required|string|max:100', 'description' => 'required|string|max:255', 'category' => 'required|string|max:100', 'total_amount' => $this->money(true), 'funding_account_id' => 'nullable|integer', 'allocations' => 'required|array|min:1|max:100', 'allocations.*.amount' => $this->money(true), 'allocations.*.trip_id' => 'nullable|integer', 'allocations.*.processing_id' => 'nullable|integer', 'allocations.*.container_id' => 'nullable|integer'],
            'costs' => [...$common, 'category' => 'required|string|max:100', 'description' => 'required|string|max:255', 'amount' => $this->money(true), 'trip_id' => 'nullable|integer', 'processing_id' => 'nullable|integer', 'container_id' => 'nullable|integer', 'funding_account_id' => 'nullable|integer'],
            'work' => [...$common, 'employee_id' => 'required|integer', 'job_type' => 'required|string|max:100', 'basis' => $basis, 'quantity' => $this->qty(), 'rate' => ['nullable', ...array_slice($this->money(), 1)], 'trip_id' => 'nullable|integer', 'processing_id' => 'nullable|integer', 'container_id' => 'nullable|integer'],
            'employee-payments' => [...$common, 'employee_id' => 'required|integer', 'kind' => 'required|in:wages,advance,advance_recovery', 'amount' => $this->money(true), 'funding_account_id' => 'required_unless:kind,advance_recovery|nullable|integer'],
            'attendance' => [...$common, 'employee_id' => 'required|integer', 'hours' => 'required|numeric|min:0|max:24|decimal:0,2', 'notes' => 'nullable|string|max:1000'],
            'leave' => [...$common, 'employee_id' => 'required|integer', 'kind' => 'required|string|max:100', 'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on', 'status' => 'required|in:pending,approved,rejected', 'notes' => 'nullable|string|max:1000'],
            'sales' => [...$common, 'customer_id' => 'required|integer', 'destination' => 'required|string|max:100', 'currency' => 'required|regex:/^[A-Z]{3}$/', 'exchange_rate' => $this->money(true, 8), 'amount' => $this->money(true), 'recognition' => 'required|in:dispatch,delivery'],
            'containers' => [...$common, 'sale_id' => 'required|integer', 'container_number' => ['required', 'string', 'max:100'], 'seal_number' => 'nullable|string|max:100', 'revenue' => $this->money(true), 'items' => 'required|array|min:1|max:100', 'items.*.batch_id' => 'required|integer|distinct', 'items.*.pieces' => 'required|integer|min:1|max:100000000', 'items.*.weight_kg' => $this->qty()],
            'transfers' => [...$common, 'batch_id' => 'required|integer', 'destination_warehouse_id' => 'required|integer', 'location_id' => 'required|integer', 'pieces' => 'required|integer|min:1|max:100000000', 'weight_kg' => $this->qty()],
            default => null
        };
        abort_unless($rules, 404);
        $d = $this->normalize($r->validate($rules));
        $result = $ops->execute('create:'.$resource, $d, function () use ($resource, $d, $ops, $r) {
            if ($resource === 'warehouses') {
                $id = DB::table('warehouses')->insertGetId(['company_id' => $r->user()->company_id, 'name' => $d['name'], 'address' => $d['address'], 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
                Audit::record('created', 'warehouses', $id);

                return ['id' => $id];
            }
            if ($resource === 'employees') {
                $ops->warehouse($d['warehouse_id']);
                if (! empty($d['user_id'])) {
                    $linked = User::findOrFail($d['user_id']);
                    $ops->fail(! $linked->isSuperAdmin() && ! $linked->canAccessWarehouse($d['warehouse_id']), 'user_id', 'Assign this login to the employee warehouse before linking it.');
                }
                $ops->fail(! empty($d['user_id']) && DB::table('employees')->where('user_id', $d['user_id'])->exists(), 'user_id', 'This login is already linked to an employee.');
                $id = DB::table('employees')->insertGetId([...collect($d)->except('idempotency_key')->all(), 'company_id' => $r->user()->company_id, 'reference' => Numbering::next($r->user()->company_id, 'EMP'), 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
                Audit::record('created', 'employees', $id);

                return ['id' => $id];
            }
            if ($resource === 'employee-rates') {
                $e = $ops->row('employees', $d['employee_id']);
                $ops->warehouse($e->warehouse_id);
                DB::table('employee_rates')->updateOrInsert(['employee_id' => $e->id, 'job_type' => $d['job_type'], 'basis' => $d['basis']], ['company_id' => $e->company_id, 'rate' => $d['rate'], 'created_at' => now(), 'updated_at' => now()]);
                Audit::record('job_rate_updated', 'employees', $e->id);

                return ['id' => $e->id];
            }
            if ($resource === 'materials') {
                $ops->fail(DB::table('material_items')->where('company_id', $r->user()->company_id)->where('name', $d['name'])->exists(), 'name', 'This material name is already in use.');
                $id = DB::table('material_items')->insertGetId([...collect($d)->except('idempotency_key')->all(), 'company_id' => $r->user()->company_id, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
                Audit::record('created', 'material_items', $id);

                return ['id' => $id];
            }
            if (in_array($resource, ['attendance', 'leave'])) {
                $e = $ops->row('employees', $d['employee_id']);
                $ops->warehouse($e->warehouse_id);
                $ops->warehouse($d['warehouse_id']);
                $ops->fail($e->warehouse_id !== $d['warehouse_id'], 'employee_id', 'Select an employee belonging to this warehouse.');
                $table = $resource === 'attendance' ? 'employee_attendance' : 'employee_leave';
                $values = collect($d)->except('idempotency_key')->all();
                $values['company_id'] = $e->company_id;
                $values['updated_at'] = now();
                $values['created_at'] = now();
                if ($resource === 'leave') {
                    $values['approved_by'] = $d['status'] === 'pending' ? null : $r->user()->id;
                    unset($values['date']);
                    $id = DB::table($table)->insertGetId($values);
                } else {
                    DB::table($table)->updateOrInsert(['employee_id' => $e->id, 'date' => $d['date']], $values);
                    $id = DB::table($table)->where('employee_id', $e->id)->where('date', $d['date'])->value('id');
                }Audit::record('recorded', $table, $id);

                return ['id' => $id];
            }

            return match ($resource) {
                'trips' => $ops->trip($d),'material-lots' => $ops->materialReceipt($d),'processing' => $ops->startProcessing($d),'costs' => $ops->cost($d),'bills' => $ops->bill($d),'work' => $ops->work($d),'employee-payments' => $ops->employeePayment($d),'sales' => $ops->sale($d),'containers' => $ops->container($d),'transfers' => $ops->transfer($d)
            };
        });

        return response()->json($result, 201);
    }

    public function bulkAttendance(Request $r)
    {
        $ops = $this->authorize($r, 'hr.manage');
        $d = $this->normalize($r->validate([
            'idempotency_key' => 'required|uuid',
            'warehouse_id' => 'required|integer',
            'date' => 'required|date_format:Y-m-d',
            'entries' => 'required|array|min:1|max:200',
            'entries.*.employee_id' => 'required|integer|distinct',
            'entries.*.hours' => 'required|numeric|min:0|max:24|decimal:0,2',
            'entries.*.notes' => 'nullable|string|max:1000',
        ]));
        $result = $ops->execute('bulk:attendance', $d, function () use ($ops, $d, $r) {
            $ops->warehouse($d['warehouse_id']);
            $ids = [];
            foreach ($d['entries'] as $entry) {
                $e = $ops->row('employees', $entry['employee_id']);
                $ops->fail($e->warehouse_id !== $d['warehouse_id'] || ! $e->active, 'entries', 'All employees must be active and belong to this warehouse.');
                DB::table('employee_attendance')->updateOrInsert(
                    ['employee_id' => $e->id, 'date' => $d['date']],
                    [
                        'company_id' => $r->user()->company_id,
                        'warehouse_id' => $d['warehouse_id'],
                        'hours' => $entry['hours'],
                        'notes' => $entry['notes'] ?? null,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]
                );
                $id = (int) DB::table('employee_attendance')->where('employee_id', $e->id)->where('date', $d['date'])->value('id');
                Audit::record('recorded', 'employee_attendance', $id);
                $ids[] = $id;
            }

            return ['count' => count($ids), 'ids' => $ids];
        });

        return response()->json($result, 201);
    }

    public function bulkWork(Request $r)
    {
        $ops = $this->authorize($r, 'hr.manage');
        $d = $this->normalize($r->validate([
            'idempotency_key' => 'required|uuid',
            'warehouse_id' => 'required|integer',
            'date' => 'required|date_format:Y-m-d',
            'job_type' => 'required|string|max:100',
            'basis' => 'required|in:'.self::BASES,
            'trip_id' => 'nullable|integer',
            'processing_id' => 'nullable|integer',
            'container_id' => 'nullable|integer',
            'entries' => 'required|array|min:1|max:200',
            'entries.*.employee_id' => 'required|integer|distinct',
            'entries.*.quantity' => $this->qty(),
            'entries.*.rate' => ['nullable', ...array_slice($this->money(), 1)],
        ]));
        $result = $ops->execute('bulk:work', $d, function () use ($ops, $d) {
            $ops->warehouse($d['warehouse_id']);
            $ids = [];
            foreach (array_values($d['entries']) as $i => $entry) {
                $created = $ops->work([
                    'warehouse_id' => $d['warehouse_id'],
                    'date' => $d['date'],
                    'job_type' => $d['job_type'],
                    'basis' => $d['basis'],
                    'trip_id' => $d['trip_id'] ?? null,
                    'processing_id' => $d['processing_id'] ?? null,
                    'container_id' => $d['container_id'] ?? null,
                    'employee_id' => $entry['employee_id'],
                    'quantity' => $entry['quantity'],
                    'rate' => ($entry['rate'] ?? '') === '' ? null : $entry['rate'],
                ], 'bulk_work_'.$i);
                $ids[] = $created['id'];
            }

            return ['count' => count($ids), 'ids' => $ids];
        });

        return response()->json($result, 201);
    }

    public function action(Request $r, string $resource, int $id, string $action)
    {
        $permission = match ($action) {
            'cancel' => 'shipments.manage', 'issue' => 'operations.manage','receive','complete' => 'operations.approve','dispatch','deliver' => 'shipments.dispatch','receipt','close' => 'finance.post',default => null
        };
        abort_unless($permission, 404);
        $ops = $this->authorize($r, $permission);
        $common = ['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d'];
        $rules = match ($resource.':'.$action) {
            'material-lots:issue' => [...$common, 'quantity' => $this->qty(), 'purpose' => 'required|string|max:255', 'processing_id' => 'nullable|integer', 'container_id' => 'nullable|integer'],'trips:receive' => [...$common, 'location_id' => 'required|integer', 'items' => 'required|array|min:1|max:100', 'items.*.collection_item_id' => 'required|integer|distinct', 'items.*.received_pieces' => 'required|integer|min:0|max:100000000', 'items.*.accepted_pieces' => 'required|integer|min:0|max:100000000', 'items.*.received_kg' => $this->qty(false), 'items.*.accepted_kg' => $this->qty(false), 'items.*.final' => 'sometimes|boolean', 'items.*.discrepancy_reason' => 'nullable|string|max:2000'],
            'processing:complete' => [...$common, 'inspection_passed' => 'required|accepted', 'normal_loss_pieces' => 'required|integer|min:0|max:100000000', 'abnormal_loss_pieces' => 'required|integer|min:0|max:100000000', 'outputs' => 'required|array|min:1|max:100', 'outputs.*.location_id' => 'required|integer', 'outputs.*.pieces' => 'required|integer|min:1|max:100000000', 'outputs.*.weight_kg' => $this->qty(), 'outputs.*.grade' => 'nullable|string|max:50'],
            'containers:dispatch' => [...$common, 'documents_verified' => 'required|accepted', 'authorization_note' => 'required|string|max:2000'],
            'containers:cancel' => [...$common, 'reason' => 'required|string|min:10|max:2000'], 'containers:deliver','containers:close' => $common,
            'containers:receipt' => [...$common, 'amount' => $this->money(true), 'exchange_rate' => $this->money(true, 8), 'funding_account_id' => 'required|integer'],default => null
        };
        abort_unless($rules, 404);
        $d = $this->normalize($r->validate($rules));
        $result = $ops->execute($resource.':'.$id.':'.$action, $d, fn () => match ($action) {
            'cancel' => $ops->cancelContainer($id, $d), 'issue' => $ops->issueMaterial($id, $d),'receive' => $ops->receive($id, $d),'complete' => $ops->completeProcessing($id, $d),'dispatch' => $ops->dispatch($id, $d),'deliver' => $ops->deliver($id, $d),'receipt' => $ops->receipt($id, $d),'close' => $ops->close($id, $d)
        });

        return response()->json($result);
    }

    public function update(Request $r, string $resource, int $id)
    {
        $permission = match ($resource) {
            'employees','leave' => 'hr.manage','warehouses' => 'warehouses.manage','materials' => 'operations.manage',default => null
        };
        abort_unless($permission, 404);
        $ops = $this->authorize($r, $permission);
        $rules = match ($resource) {
            'employees' => ['name' => 'required|string|max:255', 'job_title' => 'required|string|max:100', 'phone' => 'nullable|string|max:50', 'payment_basis' => 'required|in:'.self::BASES, 'rate' => $this->money(), 'notes' => 'nullable|string|max:2000', 'active' => 'required|boolean'], 'warehouses' => ['name' => 'required|string|max:255', 'address' => 'required|string|max:2000', 'active' => 'required|boolean'],'materials' => ['name' => 'required|string|max:255', 'kind' => 'required|in:salt,chemical,packing,other', 'unit' => 'required|string|max:30', 'reorder_level' => $this->qty(false), 'active' => 'required|boolean'],'leave' => ['status' => 'required|in:pending,approved,rejected', 'notes' => 'nullable|string|max:1000']
        };
        $d = $this->normalize($r->validate($rules));
        DB::transaction(function () use ($r, $resource, $id, $d, $ops) {
            DB::table('companies')->where('id', $r->user()->company_id)->lockForUpdate()->first();
            $table = self::RESOURCES[$resource][0];
            $row = $ops->row($table, $id);
            if (isset($row->warehouse_id)) {
                $ops->warehouse($row->warehouse_id);
            }
            if ($resource === 'warehouses' && ! $d['active']) {
                $open = DB::table('containers')->where('warehouse_id', $id)->whereNotIn('status', ['closed', 'cancelled'])->exists() || DB::table('processing_orders')->where('warehouse_id', $id)->where('status', 'in_progress')->exists() || DB::table('collection_trips')->where('warehouse_id', $id)->where('status', 'collecting')->exists();
                $batchIds = DB::table('inventory_batches')->where('warehouse_id', $id)->pluck('id');
                $stock = DB::table('stock_movements')->whereIn('batch_id', $batchIds)->sum('pieces');
                $lotIds = DB::table('material_lots')->where('warehouse_id', $id)->pluck('id');
                $materials = DB::table('material_movements')->whereIn('lot_id', $lotIds)->sum('quantity');
                $ops->fail($open || $stock > 0 || $materials > 0, 'active', 'Clear stock and open operations before deactivating this warehouse.');
            }
            if ($resource === 'materials') {
                $ops->fail($d['unit'] !== $row->unit && DB::table('material_lots')->where('material_id', $id)->exists(), 'unit', 'A material unit cannot change after stock has been received. Create a different material instead.');
            }
            $extra = $resource === 'leave' ? ['approved_by' => $d['status'] === 'pending' ? null : $r->user()->id] : [];
            DB::table($table)->where('id', $id)->update([...$d, ...$extra, 'updated_at' => now()]);
            Audit::record('updated', $table, $id, ['fields' => array_keys($d)]);
        });

        return response()->json(['id' => $id]);
    }

    public function statement(Request $r, int $id)
    {
        $ops = $this->authorize($r, 'hr.view');
        $e = $ops->row('employees', $id);
        abort_unless(in_array($e->warehouse_id, $r->user()->warehouseIds(true)), 403);
        $rows = [[
            'warehouse_id' => $e->warehouse_id,
            'warehouse' => DB::table('warehouses')->where('id', $e->warehouse_id)->value('name'),
            ...$ops->employeeBalance($id, $e->warehouse_id),
        ]];

        return response()->json(['employee' => $e, 'balances' => $rows, 'work' => DB::table('work_entries')->where('employee_id', $id)->where('warehouse_id', $e->warehouse_id)->orderByDesc('id')->limit(100)->get(), 'payments' => DB::table('employee_payments')->where('employee_id', $id)->where('warehouse_id', $e->warehouse_id)->orderByDesc('id')->limit(100)->get()]);
    }

    public function report(Request $r)
    {
        $this->authorize($r, 'finance.view');
        $r->validate(['warehouse_id' => 'nullable|integer', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
        $ids = $r->user()->warehouseIds(true);
        if ($r->filled('warehouse_id')) {
            abort_unless(in_array($r->integer('warehouse_id'), $ids), 403);
            $ids = [$r->integer('warehouse_id')];
        }$rows = [];
        foreach (DB::table('warehouses')->whereIn('id', $ids)->get() as $warehouse) {
            $w = $warehouse->id;
            $ledger = DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('j.company_id', $r->user()->company_id)->where('l.warehouse_id', $w)->when($r->filled('from'), fn ($q) => $q->where('j.date', '>=', $r->input('from')))->when($r->filled('to'), fn ($q) => $q->where('j.date', '<=', $r->input('to')))->selectRaw('a.type,a.system_key,ROUND(SUM(l.debit)-SUM(l.credit),2) as balance')->groupBy('a.type', 'a.system_key')->get();
            $revenue = '0.00';
            $cogs = '0.00';
            $expenses = '0.00';
            $exchangeGain = '0.00';
            $exchangeLoss = '0.00';
            foreach ($ledger as $entry) {
                $balance = (string) $entry->balance;
                if ($entry->type === 'revenue') {
                    if ($entry->system_key === 'fx_gain') {
                        $exchangeGain = bcsub($exchangeGain, $balance, 2);
                    } else {
                        $revenue = bcsub($revenue, $balance, 2);
                    }
                } elseif ($entry->type === 'cogs') {
                    $cogs = bcadd($cogs, $balance, 2);
                } elseif ($entry->type === 'expense') {
                    if ($entry->system_key === 'fx_loss') {
                        $exchangeLoss = bcadd($exchangeLoss, $balance, 2);
                    } else {
                        $expenses = bcadd($expenses, $balance, 2);
                    }
                }
            }
            $raw = '0.00';
            $finished = '0.00';
            foreach (DB::table('inventory_batches')->where('warehouse_id', $w)->get() as $b) {
                $bal = Operations::balance($b->id);
                if ($b->status === 'raw') {
                    $raw = bcadd($raw, (string) $bal->value_aed, 2);
                } else {
                    $finished = bcadd($finished, (string) $bal->value_aed, 2);
                }
            }
            $materials = '0.00';
            foreach (DB::table('material_lots')->where('warehouse_id', $w)->get() as $lot) {
                $materials = bcadd($materials, (string) Operations::materialBalance($lot->id)->value_aed, 2);
            }
            $wip = '0.00';
            foreach (DB::table('processing_orders')->where('warehouse_id', $w)->where('status', 'in_progress')->get() as $p) {
                $wip = bcadd($wip, bcadd((string) $p->input_cost, (string) DB::table('operation_costs')->where('processing_id', $p->id)->sum('amount'), 2), 2);
            }
            $transit = (string) DB::table('containers')->where('warehouse_id', $w)->where('status', 'dispatched')->where('recognized', false)->sum('stock_cost');
            $clearing = (string) (DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.warehouse_id', $w)->where('a.system_key', 'collection_clearing')->selectRaw('ROUND(COALESCE(SUM(l.debit-l.credit),0),2) as balance')->value('balance') ?? '0');
            $subledger = Decimal::sum([$raw, $finished, $materials, $wip, $transit, $clearing]);
            $assetKeys = ['raw_inventory', 'finished_inventory', 'materials', 'wip', 'transit', 'collection_clearing'];
            $asset = (string) (DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.warehouse_id', $w)->where('a.company_id', $r->user()->company_id)->whereIn('a.system_key', $assetKeys)->selectRaw('ROUND(COALESCE(SUM(l.debit-l.credit),0),2) as balance')->value('balance') ?? '0');
            $rows[] = ['warehouse_id' => $w, 'warehouse' => $warehouse->name, 'revenue' => $revenue, 'cogs' => $cogs, 'expenses' => $expenses, 'gross_profit' => bcsub($revenue, $cogs, 2), 'exchange_gain' => $exchangeGain, 'exchange_loss' => $exchangeLoss, 'net_profit' => bcsub(bcadd(bcsub(bcsub($revenue, $cogs, 2), $expenses, 2), $exchangeGain, 2), $exchangeLoss, 2), 'current_inventory' => ['raw' => $raw, 'finished' => $finished, 'materials' => $materials, 'wip' => $wip, 'in_transit' => $transit, 'collection_clearing' => $clearing], 'subledger_inventory' => $subledger, 'ledger_inventory' => Decimal::money($asset), 'reconciliation_difference' => bcsub($subledger, $asset, 2)];
        }
        $totals = [];
        foreach (['revenue', 'cogs', 'expenses', 'exchange_gain', 'exchange_loss', 'gross_profit', 'net_profit', 'subledger_inventory', 'ledger_inventory', 'reconciliation_difference'] as $key) {
            $totals[$key] = Decimal::sum(array_column($rows, $key));
        }
        $unallocated = DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('j.company_id', $r->user()->company_id)->whereNull('l.warehouse_id')->when($r->filled('from'), fn ($q) => $q->where('j.date', '>=', $r->input('from')))->when($r->filled('to'), fn ($q) => $q->where('j.date', '<=', $r->input('to')))->whereIn('a.type', ['expense', 'cogs', 'revenue'])->selectRaw('a.type, ROUND(SUM(l.debit-l.credit),2) as balance')->groupBy('a.type')->get();
        $canCompany = $r->user()->isSuperAdmin();
        if (! $canCompany) {
            $unallocated = collect();
        }$companyNet = $totals['net_profit'];
        foreach ($unallocated as $a) {
            $companyNet = bcsub($companyNet, (string) $a->balance, 2);
        }

        return response()->json(['can_view_combined' => $canCompany && ! $r->filled('warehouse_id'), 'combined_net_profit' => $canCompany && ! $r->filled('warehouse_id') ? $companyNet : null, 'warehouses' => $rows, 'totals' => $totals, 'unallocated_company_activity' => $unallocated, 'inventory_as_of' => 'current', 'from' => $r->input('from'), 'to' => $r->input('to')]);
    }
}
