<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class Operations
{
    private int $company;

    private string $key;

    public function __construct(private User $actor)
    {
        $this->company = (int) $actor->company_id;
    }

    public function execute(string $action, array $d, callable $work): array
    {
        return DB::transaction(function () use ($action, $d, $work) {
            DB::table('companies')->where('id', $this->company)->lockForUpdate()->first();
            $this->key = $d['idempotency_key'];
            $hash = hash('sha256', json_encode($d));
            $existing = DB::table('operation_requests')->where('company_id', $this->company)->where('key', $this->key)->first();
            if ($existing) {
                $this->fail($existing->action !== $action || ! hash_equals($existing->request_hash, $hash), 'idempotency_key', 'This submission key was used for different data.');

                return json_decode($existing->result, true, 512, JSON_THROW_ON_ERROR);
            }
            $financial = str_starts_with($action, 'simple:') || in_array($action, ['create:material-lots', 'create:processing', 'create:costs', 'create:bills', 'create:work', 'bulk:work', 'create:employee-payments', 'create:transfers', 'controls:adjustments', 'controls:payments', 'controls:payroll', 'controls:refunds', 'customer:return', 'customer:refund']) || preg_match('/:(receive|complete|dispatch|deliver|receipt|issue|approve)$/', $action);
            if ($financial && isset($d['date'])) {
                $this->fail(DB::table('financial_periods')->where('company_id', $this->company)->where('locked', true)->where('starts_on', '<=', $d['date'])->where('ends_on', '>=', $d['date'])->exists(), 'date', 'This accounting period is locked.');
            }
            $result = $work();
            DB::table('operation_requests')->insert(['company_id' => $this->company, 'key' => $this->key, 'action' => $action, 'request_hash' => $hash, 'result' => json_encode($result), 'created_at' => now()]);

            return $result;
        }, 3);
    }

    public function fail(bool $condition, string $field, string $message): void
    {
        if ($condition) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    public function warehouse(int $id): object
    {
        abort_unless($this->actor->canAccessWarehouse($id), 403, 'This warehouse is not assigned to your account.');

        return $this->row('warehouses', $id);
    }

    public function row(string $table, int $id): object
    {
        $row = DB::table($table)->where('company_id', $this->company)->where('id', $id)->first();
        abort_unless($row, 404);

        return $row;
    }

    public function insert(string $table, array $d): int
    {
        return DB::table($table)->insertGetId([...$d, 'company_id' => $this->company, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function account(string $key): int
    {
        $a = DB::table('accounts')->where('company_id', $this->company)->where('system_key', $key)->first();
        if ($a) {
            return $a->id;
        }
        [$code,$name,$type] = match ($key) {
            'equipment' => ['1500', 'Equipment', 'asset'],
            'accumulated_depreciation' => ['1510', 'Accumulated depreciation', 'asset'],
            'depreciation_expense' => ['6060', 'Depreciation expense', 'expense'],
            'payroll_deductions' => ['2310', 'Payroll deductions payable', 'liability'],
            'warehouse_clearing' => ['1260', 'Inter-warehouse clearing', 'asset'],
            'collection_clearing' => ['1240', 'Collection costs awaiting receiving', 'asset'],'transit' => ['1250', 'Dispatched inventory in transit', 'asset'],'salaries_payable' => ['2300', 'Salaries payable', 'liability'],'employee_advances' => ['1120', 'Employee advances', 'asset'],'customer_advances' => ['2400', 'Customer advances', 'liability'],'export_expense' => ['6040', 'Shipment expenses', 'expense'],'fx_gain' => ['4100', 'Foreign exchange gains', 'revenue'],'fx_loss' => ['6050', 'Foreign exchange losses', 'expense'],default => throw new \LogicException('Missing system account '.$key)
        };
        $candidate = $code;
        $i = 1;
        while (DB::table('accounts')->where('company_id', $this->company)->where('code', $candidate)->exists()) {
            $candidate = $code.'-'.($i++);
        }

        return $this->insert('accounts', ['code' => $candidate, 'name' => $name, 'type' => $type, 'system_key' => $key, 'active' => true]);
    }

    public function funding(?int $id): int
    {
        if (! $id) {
            return $this->account('payable');
        }$a = $this->row('accounts', $id);
        $this->fail(! $a->active || ! in_array($a->system_key, ['cash', 'bank']), 'funding_account_id', 'Select the company cash or bank account.');

        return $id;
    }

    public function journal(string $suffix, string $date, string $description, ?int $warehouse, array $lines): ?int
    {
        $lines = array_values(array_filter($lines, fn ($l) => bccomp((string) ($l['debit'] ?? 0), '0', 2) > 0 || bccomp((string) ($l['credit'] ?? 0), '0', 2) > 0));
        if (! $lines) {
            return null;
        }

        return Accounting::post($this->company, ['date' => $date, 'description' => $description, 'warehouse_id' => $warehouse, 'source_type' => 'operation_'.$suffix, 'idempotency_key' => (string) Uuid::uuid5(Uuid::NAMESPACE_URL, $this->company.'|'.$this->key.'|'.$suffix), 'lines' => $lines]);
    }

    public function pair(int $debit, int $credit, string $amount): array
    {
        return [['account_id' => $debit, 'debit' => $amount, 'credit' => '0'], ['account_id' => $credit, 'debit' => '0', 'credit' => $amount]];
    }

    public function movement(int $batch, int $pieces, string $kg, string $value, string $reason, string $suffix): void
    {
        DB::table('stock_movements')->insert(['company_id' => $this->company, 'batch_id' => $batch, 'pieces' => $pieces, 'weight_kg' => $kg, 'value_aed' => $value, 'reason' => $reason, 'idempotency_key' => (string) Uuid::uuid5(Uuid::NAMESPACE_URL, $this->company.'|'.$this->key.'|movement|'.$suffix), 'created_by' => $this->actor->id, 'created_at' => now()]);
    }

    public static function balance(int $batch): object
    {
        return DB::table('stock_movements')->where('batch_id', $batch)->selectRaw('COALESCE(SUM(pieces),0) as pieces, COALESCE(SUM(weight_kg),0) as weight_kg, COALESCE(SUM(value_aed),0) as value_aed')->first();
    }

    public static function materialBalance(int $lot): object
    {
        return DB::table('material_movements')->where('lot_id', $lot)->selectRaw('ROUND(COALESCE(SUM(quantity),0),3) as quantity, ROUND(COALESCE(SUM(value_aed),0),2) as value_aed')->first();
    }

    private function available(int $batch, ?int $exceptContainer = null): object
    {
        $balance = self::balance($batch);
        $reserved = DB::table('stock_reservations')->where('batch_id', $batch)->where('active', true)->when($exceptContainer, fn ($q) => $q->where('container_id', '!=', $exceptContainer))->selectRaw('COALESCE(SUM(pieces),0) as pieces,COALESCE(SUM(weight_kg),0) as weight_kg')->first();

        return (object) ['pieces' => (int) $balance->pieces - (int) $reserved->pieces, 'weight_kg' => bcsub((string) $balance->weight_kg, (string) $reserved->weight_kg, 3), 'value_aed' => (string) $balance->value_aed];
    }

    public function take(int $batch, int $pieces, string $kg, string $reason, string $suffix, ?int $exceptContainer = null): string
    {
        $b = $this->row('inventory_batches', $batch);
        $this->warehouse($b->warehouse_id);
        $balance = self::balance($batch);
        $free = $this->available($batch, $exceptContainer);
        $this->fail($pieces <= 0 || $pieces > $free->pieces || bccomp($kg, '0', 3) <= 0 || bccomp($kg, (string) $free->weight_kg, 3) > 0, 'stock', 'Requested pieces or weight exceed unreserved stock.');
        $this->fail(($pieces === (int) $balance->pieces) !== (bccomp($kg, (string) $balance->weight_kg, 3) === 0), 'stock', 'Consuming all pieces requires the full batch weight, and vice versa.');
        $value = $pieces === (int) $balance->pieces ? (string) $balance->value_aed : Decimal::ratio((string) $balance->value_aed, $pieces, $balance->pieces);
        $this->movement($batch, -$pieces, bcsub('0', $kg, 3), bcsub('0', $value, 2), $reason, $suffix);

        return $value;
    }

    private function location(int $warehouse, int $location): void
    {
        $l = $this->row('locations', $location);
        $this->fail($l->warehouse_id !== $warehouse || ! $l->active, 'location_id', 'Select an active location in this warehouse.');
    }

    private function batch(int $warehouse, int $species, int $location, string $status, ?int $supplier, string $date, ?string $grade = null, ?int $receipt = null): int
    {
        $this->location($warehouse, $location);

        return DB::table('inventory_batches')->insertGetId(['company_id' => $this->company, 'warehouse_id' => $warehouse, 'species_id' => $species, 'location_id' => $location, 'supplier_id' => $supplier, 'receipt_item_id' => $receipt, 'grade' => $grade, 'status' => $status, 'reference' => Numbering::next($this->company, $status === 'raw' ? 'RAW' : 'BAT'), 'received_at' => $date.' 12:00:00']);
    }

    public function trip(array $d): array
    {
        $this->warehouse($d['warehouse_id']);
        $driver = $this->row('employees', $d['driver_id']);
        $this->fail(! $driver->active, 'driver_id', 'Select an active driver employee.');
        $this->fail($driver->warehouse_id !== $d['warehouse_id'], 'driver_id', 'Select a driver belonging to this warehouse.');
        $vehicle = $this->row('vehicles', $d['vehicle_id']);
        $this->warehouse($driver->warehouse_id);
        $this->fail(! $vehicle->active, 'vehicle_id', 'Vehicle is inactive.');
        $id = $this->insert('collection_trips', ['warehouse_id' => $d['warehouse_id'], 'driver_id' => $d['driver_id'], 'vehicle_id' => $d['vehicle_id'], 'date' => $d['date'], 'reference' => Numbering::next($this->company, 'TRP'), 'allocation_basis' => $d['allocation_basis'], 'status' => 'collecting', 'created_by' => $this->actor->id]);
        foreach ($d['pickups'] as $p) {
            $supplier = $this->row('suppliers', $p['supplier_id']);
            $species = $this->row('species', $p['species_id']);
            $this->fail(! $supplier->active || ! $species->active, 'pickups', 'Supplier and species must be active.');
            $this->insert('collection_items', ['trip_id' => $id, ...$p]);
        }
        Audit::record('collection_scheduled', 'collection_trips', $id);

        return ['id' => $id];
    }

    public function receive(int $tripId, array $d): array
    {
        $trip = $this->row('collection_trips', $tripId);
        $this->warehouse($trip->warehouse_id);
        $this->fail($trip->status !== 'collecting', 'trip', 'This trip has already been received.');
        $this->location($trip->warehouse_id, $d['location_id']);
        $latest = max(DB::table('operation_costs')->where('trip_id', $tripId)->max('date') ?? $trip->date, DB::table('goods_receipts')->where('trip_id', $tripId)->max('date') ?? $trip->date);
        $this->fail($d['date'] < $trip->date || $d['date'] < $latest, 'date', 'Receiving cannot precede the trip or its costs.');
        $pickups = DB::table('collection_items')->where('trip_id', $tripId)->get()->keyBy('id');

        $seen = [];
        $weights = [];
        $purchase = [];
        foreach ($d['items'] as $i => $r) {
            $p = $pickups->get($r['collection_item_id']);
            $this->fail(! $p || in_array($r['collection_item_id'], $seen), 'items', 'Invalid or repeated pickup.');
            $seen[] = $r['collection_item_id'];
            $this->fail((bool) $p->receiving_closed, 'items', 'This pickup has already been finalized.');
            $prior = DB::table('goods_receipt_items')->where('collection_item_id', $p->id)->selectRaw('COALESCE(SUM(received_pieces),0) as pieces, COALESCE(SUM(received_kg),0) as kg, COALESCE(SUM(purchase_cost),0) as cost')->first();
            $final = $r['final'] ?? true;
            $this->fail(! $final && ($p->collected_pieces < $r['received_pieces'] + $prior->pieces || bccomp(bcadd($r['received_kg'], (string) $prior->kg, 3), (string) $p->collected_kg, 3) > 0), 'items', 'A partial receipt cannot exceed the pickup quantity. Finalize with a discrepancy reason for excess receiving.');
            $this->fail($r['accepted_pieces'] > $r['received_pieces'] || bccomp($r['accepted_kg'], $r['received_kg'], 3) > 0, 'items', 'Accepted stock cannot exceed received stock.');
            $this->fail(($r['accepted_pieces'] === 0) !== (bccomp($r['accepted_kg'], '0', 3) === 0), 'items', 'Accepted pieces and weight must both be zero or both positive.');
            $discrepancy = ($final && ($p->collected_pieces !== $r['received_pieces'] + (int) $prior->pieces || bccomp(bcadd($r['received_kg'], (string) $prior->kg, 3), (string) $p->collected_kg, 3) !== 0)) || $r['accepted_pieces'] !== $r['received_pieces'] || bccomp($r['accepted_kg'], $r['received_kg'], 3) !== 0;
            $this->fail($discrepancy && empty($r['discrepancy_reason']), 'discrepancy_reason', 'Explain receiving shortages, additional quantities, weight changes and rejections.');
            $purchase[$i] = match ($p->purchase_basis) {
                'piece' => Decimal::multiply($r['accepted_pieces'], $p->rate),'kg' => Decimal::multiply($r['accepted_kg'], $p->rate),'free' => '0.00',default => $final ? bcsub((string) $p->rate, (string) $prior->cost, 2) : Decimal::ratio((string) $p->rate, $r['received_pieces'], $p->collected_pieces)
            };
            $weights[] = $trip->allocation_basis === 'pieces' ? $r['accepted_pieces'] : $r['accepted_kg'];
        }
        $tripCost = (string) DB::table('operation_costs')->where('trip_id', $tripId)->sum('amount');
        $closedIds = collect($d['items'])->filter(fn ($r) => $r['final'] ?? true)->pluck('collection_item_id')->all();
        $allClosed = $pickups->every(fn ($p) => $p->receiving_closed || in_array($p->id, $closedIds));
        $alreadyAllocated = (string) DB::table('goods_receipt_items as i')->join('goods_receipts as g', 'g.id', '=', 'i.goods_receipt_id')->where('g.trip_id', $tripId)->sum('i.transport_cost');
        $remainingCost = bcsub($tripCost, $alreadyAllocated, 2);
        $denominator = $trip->allocation_basis === 'pieces' ? $pickups->sum('collected_pieces') : $pickups->sum('collected_kg');
        $portion = $allClosed ? $remainingCost : (bccomp((string) $denominator, '0', 3) > 0 ? Decimal::ratio($tripCost, Decimal::sum($weights, 3), $denominator) : '0.00');
        if (bccomp($portion, $remainingCost, 2) > 0) {
            $portion = $remainingCost;
        }
        $alloc = Decimal::allocate($portion, $weights);
        $receipt = $this->insert('goods_receipts', ['warehouse_id' => $trip->warehouse_id, 'trip_id' => $tripId, 'reference' => Numbering::next($this->company, 'GRN'), 'date' => $d['date'], 'approved_by' => $this->actor->id]);
        $acceptedPurchase = '0.00';
        $rejectedPurchase = '0.00';
        foreach ($d['items'] as $i => $r) {
            $p = $pickups[$r['collection_item_id']];
            $final = $r['final'] ?? true;
            unset($r['final']);
            DB::table('collection_items')->where('id', $p->id)->update(['receiving_closed' => $final]);
            $item = DB::table('goods_receipt_items')->insertGetId(['goods_receipt_id' => $receipt, ...$r, 'purchase_cost' => $purchase[$i], 'transport_cost' => $alloc[$i]]);
            if ($r['accepted_pieces'] > 0) {
                $batch = $this->batch($trip->warehouse_id, $p->species_id, $d['location_id'], 'raw', $p->supplier_id, $d['date'], null, $item);
                $value = bcadd($purchase[$i], $alloc[$i], 2);
                $this->movement($batch, $r['accepted_pieces'], $r['accepted_kg'], $value, 'goods_received', 'receive-'.$i);
                $acceptedPurchase = bcadd($acceptedPurchase, $purchase[$i], 2);
            } else {
                $rejectedPurchase = bcadd($rejectedPurchase, $purchase[$i], 2);
            }
        }
        $allocated = Decimal::sum($alloc);
        $released = $allClosed ? $remainingCost : $allocated;
        $lostTransport = bcsub($released, $allocated, 2);
        $lines = [['account_id' => $this->account('raw_inventory'), 'debit' => bcadd($acceptedPurchase, $allocated, 2), 'credit' => '0'], ['account_id' => $this->account('abnormal_loss'), 'debit' => bcadd($rejectedPurchase, $lostTransport, 2), 'credit' => '0'], ['account_id' => $this->account('payable'), 'debit' => '0', 'credit' => bcadd($acceptedPurchase, $rejectedPurchase, 2)], ['account_id' => $this->account('collection_clearing'), 'debit' => '0', 'credit' => $released]];
        $this->journal('receiving', $d['date'], 'Receiving '.$trip->reference, $trip->warehouse_id, $lines);
        DB::table('collection_trips')->where('id', $tripId)->update(['status' => $allClosed ? 'received' : 'collecting', 'updated_at' => now()]);
        Audit::record('received', 'goods_receipts', $receipt);

        return ['id' => $receipt];
    }

    public function materialReceipt(array $d): array
    {
        $this->warehouse($d['warehouse_id']);
        $material = $this->row('material_items', $d['material_id']);
        $this->fail(! $material->active, 'material_id', 'Material is inactive.');
        if (! empty($d['supplier_id'])) {
            $this->row('suppliers', $d['supplier_id']);
        }
        $value = Decimal::multiply($d['quantity'], $d['unit_cost']);
        $j = $this->journal('material_purchase', $d['date'], 'Material purchase: '.$material->name, $d['warehouse_id'], $this->pair($this->account('materials'), $this->funding($d['funding_account_id'] ?? null), $value));
        $id = $this->insert('material_lots', ['warehouse_id' => $d['warehouse_id'], 'material_id' => $d['material_id'], 'supplier_id' => $d['supplier_id'] ?? null, 'reference' => Numbering::next($this->company, 'MAT'), 'date' => $d['date'], 'journal_entry_id' => $j]);
        DB::table('material_movements')->insert(['company_id' => $this->company, 'lot_id' => $id, 'quantity' => $d['quantity'], 'value_aed' => $value, 'reason' => 'purchase', 'created_by' => $this->actor->id, 'created_at' => now()]);
        Audit::record('materials_received', 'material_lots', $id);

        return ['id' => $id];
    }

    public function issueMaterial(int $id, array $d): array
    {
        $lot = $this->row('material_lots', $id);
        $this->warehouse($lot->warehouse_id);
        $this->fail($d['date'] < $lot->date, 'date', 'Material use cannot precede receiving.');
        $targets = array_filter(['processing_id' => $d['processing_id'] ?? null, 'container_id' => $d['container_id'] ?? null]);
        $this->fail(count($targets) > 1, 'target', 'Select one processing order or container, or warehouse use.');
        $debit = $this->account('operating_expense');
        $processing = null;
        foreach ($targets as $field => $targetId) {
            $target = $this->row($field === 'processing_id' ? 'processing_orders' : 'containers', $targetId);
            $this->fail($target->warehouse_id !== $lot->warehouse_id, 'target', 'Material and target must belong to the same warehouse.');
            $this->fail(($field === 'processing_id' && $target->status !== 'in_progress') || ($field === 'container_id' && in_array($target->status, ['closed', 'cancelled'])), 'target', 'This material target has been finalized.');
            $this->fail($d['date'] < $target->date || $d['date'] < $lot->date, 'date', 'Material use cannot precede receiving or its target.');
            $debit = $this->account($field === 'processing_id' ? 'wip' : 'export_expense');
            if ($field === 'processing_id') {
                $processing = $target;
            }
        }
        $balance = self::materialBalance($id);
        $this->fail(bccomp($d['quantity'], (string) $balance->quantity, 3) > 0, 'quantity', 'Consumption exceeds available materials.');
        $cost = bccomp($d['quantity'], (string) $balance->quantity, 3) === 0 ? (string) $balance->value_aed : Decimal::ratio((string) $balance->value_aed, $d['quantity'], $balance->quantity);
        DB::table('material_movements')->insert(['company_id' => $this->company, 'lot_id' => $id, 'quantity' => bcsub('0', $d['quantity'], 3), 'value_aed' => bcsub('0', $cost, 2), 'reason' => $d['purpose'], 'created_by' => $this->actor->id, 'created_at' => now()]);
        $j = $this->journal('material_issue', $d['date'], $d['purpose'], $lot->warehouse_id, $this->pair($debit, $this->account('materials'), $cost));
        if ($processing) {
            DB::table('material_consumption')->insert(['processing_id' => $processing->id, 'lot_id' => $id, 'quantity' => $d['quantity'], 'cost' => $cost]);
            DB::table('processing_orders')->where('id', $processing->id)->update(['input_cost' => bcadd((string) $processing->input_cost, $cost, 2), 'updated_at' => now()]);
        }
        $issue = $this->insert('material_issues', ['warehouse_id' => $lot->warehouse_id, 'lot_id' => $id, 'processing_id' => $d['processing_id'] ?? null, 'container_id' => $d['container_id'] ?? null, 'date' => $d['date'], 'purpose' => $d['purpose'], 'quantity' => $d['quantity'], 'cost' => $cost, 'journal_entry_id' => $j]);
        Audit::record('materials_issued', 'material_issues', $issue);

        return ['id' => $issue];
    }

    public function startProcessing(array $d): array
    {
        $warehouse = $d['warehouse_id'];
        $this->warehouse($warehouse);
        $pieces = 0;
        $kg = '0.000';
        $raw = '0.00';
        $materialCost = '0.00';
        $inputs = [];
        $species = null;
        $seen = [];
        foreach ($d['inputs'] as $i => $input) {
            $b = $this->row('inventory_batches', $input['batch_id']);
            $this->fail($b->warehouse_id !== $warehouse || $b->status !== 'raw' || in_array($b->id, $seen), 'inputs', 'Select distinct raw batches from this warehouse.');
            $seen[] = $b->id;
            $this->fail($d['date'] < substr((string) $b->received_at, 0, 10), 'date', 'Processing cannot precede receiving.');
            $this->fail($species !== null && $b->species_id !== $species, 'inputs', 'A processing order must contain a single animal species.');
            $species = $b->species_id;
            $cost = $this->take($b->id, $input['pieces'], $input['weight_kg'], 'processing_issue', 'process-raw-'.$i);
            $inputs[] = [...$input, 'cost' => $cost];
            $pieces += $input['pieces'];
            $kg = bcadd($kg, $input['weight_kg'], 3);
            $raw = bcadd($raw, $cost, 2);
        }
        $consumption = [];
        $seen = [];
        foreach ($d['materials'] as $m) {
            $lot = $this->row('material_lots', $m['lot_id']);
            $this->fail($lot->warehouse_id !== $warehouse || in_array($lot->id, $seen), 'materials', 'Select distinct material lots from this warehouse.');
            $seen[] = $lot->id;
            $balance = self::materialBalance($lot->id);
            $this->fail(bccomp($m['quantity'], (string) $balance->quantity, 3) > 0, 'materials', 'Material consumption exceeds available stock.');
            $cost = bccomp($m['quantity'], (string) $balance->quantity, 3) === 0 ? (string) $balance->value_aed : Decimal::ratio((string) $balance->value_aed, $m['quantity'], $balance->quantity);
            DB::table('material_movements')->insert(['company_id' => $this->company, 'lot_id' => $lot->id, 'quantity' => bcsub('0', $m['quantity'], 3), 'value_aed' => bcsub('0', $cost, 2), 'reason' => 'processing_issue', 'created_by' => $this->actor->id, 'created_at' => now()]);
            $consumption[] = [...$m, 'cost' => $cost];
            $materialCost = bcadd($materialCost, $cost, 2);
        }
        $id = $this->insert('processing_orders', ['warehouse_id' => $warehouse, 'species_id' => $species, 'reference' => Numbering::next($this->company, 'PRS'), 'date' => $d['date'], 'input_pieces' => $pieces, 'input_kg' => $kg, 'input_cost' => bcadd($raw, $materialCost, 2), 'status' => 'in_progress']);
        foreach ($inputs as $input) {
            DB::table('processing_inputs')->insert(['processing_id' => $id, ...$input]);
        }foreach ($consumption as $m) {
            DB::table('material_consumption')->insert(['processing_id' => $id, ...$m]);
        }
        $this->journal('processing_issue', $d['date'], 'Issue stock and materials to processing', $warehouse, [['account_id' => $this->account('wip'), 'debit' => bcadd($raw, $materialCost, 2), 'credit' => '0'], ['account_id' => $this->account('raw_inventory'), 'debit' => '0', 'credit' => $raw], ['account_id' => $this->account('materials'), 'debit' => '0', 'credit' => $materialCost]]);
        Audit::record('started', 'processing_orders', $id);

        return ['id' => $id];
    }

    public function completeProcessing(int $id, array $d): array
    {
        $p = $this->row('processing_orders', $id);
        $this->warehouse($p->warehouse_id);
        $this->fail($p->status !== 'in_progress', 'processing', 'This order is already completed.');
        $latest = max(DB::table('operation_costs')->where('processing_id', $id)->max('date') ?? $p->date, DB::table('material_issues')->where('processing_id', $id)->max('date') ?? $p->date);
        $this->fail($d['date'] < $p->date || $d['date'] < $latest, 'date', 'Completion cannot precede processing or its costs.');
        $count = array_sum(array_column($d['outputs'], 'pieces'));
        $this->fail($count + $d['normal_loss_pieces'] + $d['abnormal_loss_pieces'] !== $p->input_pieces, 'outputs', 'Finished pieces plus normal and abnormal losses must equal input pieces.');
        $cost = bcadd((string) $p->input_cost, (string) DB::table('operation_costs')->where('processing_id', $id)->sum('amount'), 2);
        $abnormal = Decimal::ratio($cost, $d['abnormal_loss_pieces'], $p->input_pieces);
        $saleable = bcsub($cost, $abnormal, 2);
        $alloc = Decimal::allocate($saleable, array_column($d['outputs'], 'pieces'));
        $inputs = DB::table('processing_inputs')->where('processing_id', $id)->pluck('batch_id');
        $this->fail($count === 0, 'outputs', 'At least one finished skin is required; use an approved write-off workflow for total loss.');
        foreach ($d['outputs'] as $i => $o) {
            $batch = $this->batch($p->warehouse_id, $p->species_id, $o['location_id'], 'preserved', null, $d['date'], $o['grade'] ?? null);
            $this->movement($batch, $o['pieces'], $o['weight_kg'], $alloc[$i], 'processing_output', 'output-'.$i);
            DB::table('processing_outputs')->insert(['processing_id' => $id, 'batch_id' => $batch, 'pieces' => $o['pieces'], 'weight_kg' => $o['weight_kg'], 'cost' => $alloc[$i]]);
            foreach ($inputs as $input) {
                DB::table('batch_lineage')->insert(['source_batch_id' => $input, 'batch_id' => $batch, 'kind' => 'processing']);
            }
        }
        $this->journal('processing_finish', $d['date'], 'Complete '.$p->reference, $p->warehouse_id, [['account_id' => $this->account('finished_inventory'), 'debit' => $saleable, 'credit' => '0'], ['account_id' => $this->account('abnormal_loss'), 'debit' => $abnormal, 'credit' => '0'], ['account_id' => $this->account('wip'), 'debit' => '0', 'credit' => $cost]]);
        DB::table('processing_orders')->where('id', $id)->update(['status' => 'completed', 'normal_loss_pieces' => $d['normal_loss_pieces'], 'abnormal_loss_pieces' => $d['abnormal_loss_pieces'], 'abnormal_loss_cost' => $abnormal, 'completed_on' => $d['date'], 'approved_by' => $this->actor->id, 'updated_at' => now()]);
        Audit::record('completed', 'processing_orders', $id);

        return ['id' => $id];
    }

    public function cost(array $d, ?int $employee = null, ?string $suffix = null): array
    {
        $w = $d['warehouse_id'];
        $this->warehouse($w);
        $targets = array_filter(['trip_id' => $d['trip_id'] ?? null, 'processing_id' => $d['processing_id'] ?? null, 'container_id' => $d['container_id'] ?? null]);
        $this->fail(count($targets) > 1, 'target', 'A cost must have exactly one target, or be warehouse overhead.');
        $debit = $this->account('operating_expense');
        foreach ($targets as $field => $id) {
            $table = match ($field) {
                'trip_id' => 'collection_trips','processing_id' => 'processing_orders',default => 'containers'
            };
            $target = $this->row($table, $id);
            $this->fail($d['date'] < $target->date, 'date', 'Cost cannot precede its target operation.');
            $this->fail($target->warehouse_id !== $w, 'target', 'Cost and target must belong to the same warehouse.');
            $this->fail($field === 'trip_id' && DB::table('goods_receipts')->where('trip_id', $id)->exists(), 'target', 'Trip costs are frozen after the first receipt. Post a separate warehouse expense for later costs.');
            $this->fail(($field === 'trip_id' && $target->status !== 'collecting') || ($field === 'processing_id' && $target->status !== 'in_progress') || ($field === 'container_id' && in_array($target->status, ['closed', 'cancelled'])), 'target', 'This cost target has been finalized.');
            $debit = $this->account(match ($field) {
                'trip_id' => 'collection_clearing','processing_id' => 'wip',default => 'export_expense'
            });
        }
        $credit = $employee ? $this->account('salaries_payable') : $this->funding($d['funding_account_id'] ?? null);
        $j = $this->journal($suffix ?? ($employee ? 'wage_accrual' : 'cost'), $d['date'], $d['description'], $w, $this->pair($debit, $credit, $d['amount']));
        $id = $this->insert('operation_costs', ['bill_id' => $d['bill_id'] ?? null, 'warehouse_id' => $w, 'reference' => Numbering::next($this->company, 'EX'), 'date' => $d['date'], 'description' => $d['description'], 'paid_by_name' => $d['paid_by_name'] ?? null, 'category' => $d['category'], 'amount' => $d['amount'], 'trip_id' => $d['trip_id'] ?? null, 'processing_id' => $d['processing_id'] ?? null, 'container_id' => $d['container_id'] ?? null, 'employee_id' => $employee, 'journal_entry_id' => $j]);
        Audit::record('cost_recorded', 'operation_costs', $id);

        return ['id' => $id];
    }

    public function bill(array $d): array
    {
        $this->warehouse($d['warehouse_id']);
        $this->fail(DB::table('expense_bills')->where('company_id', $this->company)->where('bill_reference', $d['bill_reference'])->exists(), 'bill_reference', 'This expense bill has already been recorded.');
        $this->fail(bccomp(Decimal::sum(array_column($d['allocations'], 'amount')), $d['total_amount'], 2) !== 0, 'allocations', 'Allocation amounts must exactly equal the original bill total.');
        $id = $this->insert('expense_bills', ['warehouse_id' => $d['warehouse_id'], 'bill_reference' => $d['bill_reference'], 'date' => $d['date'], 'description' => $d['description'], 'category' => $d['category'], 'total_amount' => $d['total_amount']]);
        foreach ($d['allocations'] as $i => $allocation) {
            $this->cost(['warehouse_id' => $d['warehouse_id'], 'date' => $d['date'], 'category' => $d['category'], 'description' => $d['bill_reference'].' / '.$d['description'], 'amount' => $allocation['amount'], 'funding_account_id' => $d['funding_account_id'] ?? null, 'bill_id' => $id, ...collect($allocation)->except('amount')->all()], null, 'bill_allocation_'.$i);
        }
        Audit::record('expense_allocated', 'expense_bills', $id);

        return ['id' => $id];
    }

    public function work(array $d, ?string $suffix = null): array
    {
        $employee = $this->row('employees', $d['employee_id']);
        $this->warehouse($employee->warehouse_id);
        $this->fail($employee->warehouse_id !== $d['warehouse_id'], 'employee_id', 'Select an employee belonging to this warehouse.');
        $this->fail(! $employee->active, 'employee_id', 'Employee is inactive.');
        $this->fail($d['basis'] === 'monthly' && DB::table('work_entries')->whereNotIn('id', DB::table('simple_events')->where('kind', 'cancel')->where('source_type', 'work')->select('source_id'))->where('employee_id', $employee->id)->where('job_type', $d['job_type'])->where('basis', 'monthly')->whereBetween('date', [substr($d['date'], 0, 7).'-01', Carbon::parse($d['date'])->endOfMonth()->format('Y-m-d')])->exists(), 'date', 'This monthly job has already been accrued for this employee.');
        $this->fail($d['basis'] === 'monthly' && bccomp((string) $d['quantity'], '1', 3) !== 0, 'quantity', 'A monthly salary accrual must use one month.');
        $this->fail(in_array($d['basis'], ['piece', 'job']) && bccomp((string) $d['quantity'], bcadd((string) $d['quantity'], '0', 0), 3) !== 0, 'quantity', 'Pieces and jobs must use whole units.');
        $rate = $d['rate'] ?? null;
        if ($rate === null) {
            $match = DB::table('employee_rates')->where('employee_id', $employee->id)->where('job_type', $d['job_type'])->where('basis', $d['basis'])->first();
            $rate = $match?->rate ?? ($employee->payment_basis === $d['basis'] ? $employee->rate : null);
        }
        $this->fail($rate === null, 'rate', 'Enter the agreed rate for this job, or configure a matching employee rate.');
        $amount = Decimal::multiply($rate, $d['quantity']);
        $this->fail(bccomp($amount, '0', 2) <= 0, 'rate', 'Wage accrual must be positive.');
        $cost = $this->cost([...$d, 'amount' => $amount, 'description' => 'Labour: '.$employee->name.' / '.$d['job_type'], 'category' => 'labour'], $employee->id, $suffix);
        $id = $this->insert('work_entries', ['warehouse_id' => $d['warehouse_id'], 'employee_id' => $employee->id, 'cost_id' => $cost['id'], 'date' => $d['date'], 'job_type' => $d['job_type'], 'basis' => $d['basis'], 'quantity' => $d['quantity'], 'rate' => $rate, 'amount' => $amount]);

        return ['id' => $id];
    }

    public function employeePayment(array $d): array
    {
        $e = $this->row('employees', $d['employee_id']);
        $this->warehouse($e->warehouse_id);
        $this->warehouse($d['warehouse_id']);
        $this->fail($e->warehouse_id !== $d['warehouse_id'], 'employee_id', 'Select an employee belonging to this warehouse.');
        $balances = $this->employeeBalance($e->id, $d['warehouse_id']);
        $this->fail($d['kind'] === 'wages' && bccomp($d['amount'], $balances['payable'], 2) > 0, 'amount', 'Payment exceeds accrued wages in this warehouse.');
        $this->fail($d['kind'] === 'advance_recovery' && (bccomp($d['amount'], $balances['payable'], 2) > 0 || bccomp($d['amount'], $balances['advances'], 2) > 0), 'amount', 'Advance recovery exceeds outstanding wages or advances.');
        $debit = $this->account($d['kind'] === 'advance' ? 'employee_advances' : 'salaries_payable');
        $credit = $d['kind'] === 'advance_recovery' ? $this->account('employee_advances') : $this->funding($d['funding_account_id']);
        $j = $this->journal('employee_payment', $d['date'], 'Employee '.$d['kind'].': '.$e->name, $d['warehouse_id'], $this->pair($debit, $credit, $d['amount']));
        $id = $this->insert('employee_payments', ['warehouse_id' => $d['warehouse_id'], 'employee_id' => $e->id, 'date' => $d['date'], 'kind' => $d['kind'], 'amount' => $d['amount'], 'journal_entry_id' => $j]);
        Audit::record('employee_payment', 'employee_payments', $id);

        return ['id' => $id];
    }

    public function employeeBalance(int $employee, int $warehouse): array
    {
        $accrued = Decimal::money((string) DB::table('work_entries')->whereNotIn('id', DB::table('simple_events')->where('kind', 'cancel')->where('source_type', 'work')->select('source_id'))->where('employee_id', $employee)->where('warehouse_id', $warehouse)->sum('amount'));
        $payments = DB::table('employee_payments')->whereNotIn('id', DB::table('simple_events')->where('kind', 'cancel')->where('source_type', 'employee-payment')->select('source_id'))->where('employee_id', $employee)->where('warehouse_id', $warehouse)->get();
        $paid = '0.00';
        $advance = '0.00';
        foreach ($payments as $p) {
            if ($p->kind !== 'advance') {
                $paid = bcadd($paid, (string) $p->amount, 2);
            }if ($p->kind === 'advance') {
                $advance = bcadd($advance, (string) $p->amount, 2);
            }if ($p->kind === 'advance_recovery') {
                $advance = bcsub($advance, (string) $p->amount, 2);
            }
        }

        $deductions = (string) DB::table('payroll_lines as l')->join('payroll_runs as r', 'r.id', '=', 'l.run_id')->where('l.employee_id', $employee)->where('r.warehouse_id', $warehouse)->where('r.status', 'posted')->sum('l.deductions');

        return ['accrued' => $accrued, 'paid' => $paid, 'deductions' => $deductions, 'payable' => bcsub(bcsub($accrued, $paid, 2), $deductions, 2), 'advances' => $advance];
    }

    public function transfer(array $d): array
    {
        $b = $this->row('inventory_batches', $d['batch_id']);
        $this->warehouse($b->warehouse_id);
        $this->warehouse($d['destination_warehouse_id']);
        $this->fail($b->warehouse_id === $d['destination_warehouse_id'], 'destination_warehouse_id', 'Select a different warehouse.');
        $this->fail(! in_array($b->status, ['raw', 'preserved']), 'batch_id', 'This stock is not transferable.');
        $cost = $this->take($b->id, $d['pieces'], $d['weight_kg'], 'warehouse_transfer', 'transfer-out');
        $child = $this->batch($d['destination_warehouse_id'], $b->species_id, $d['location_id'], $b->status, $b->supplier_id, $d['date'], $b->grade);
        $this->movement($child, $d['pieces'], $d['weight_kg'], $cost, 'warehouse_transfer', 'transfer-in');
        DB::table('batch_lineage')->insert(['source_batch_id' => $b->id, 'batch_id' => $child, 'kind' => 'transfer']);
        $account = $this->account($b->status === 'raw' ? 'raw_inventory' : 'finished_inventory');
        $clearing = $this->account('warehouse_clearing');
        $this->journal('transfer', $d['date'], 'Warehouse stock transfer', null, [
            ['account_id' => $account, 'debit' => $cost, 'credit' => '0', 'warehouse_id' => $d['destination_warehouse_id']],
            ['account_id' => $clearing, 'debit' => '0', 'credit' => $cost, 'warehouse_id' => $d['destination_warehouse_id']],
            ['account_id' => $clearing, 'debit' => $cost, 'credit' => '0', 'warehouse_id' => $b->warehouse_id],
            ['account_id' => $account, 'debit' => '0', 'credit' => $cost, 'warehouse_id' => $b->warehouse_id],
        ]);
        $id = $this->insert('stock_transfers', ['warehouse_id' => $b->warehouse_id, 'destination_warehouse_id' => $d['destination_warehouse_id'], 'source_batch_id' => $b->id, 'batch_id' => $child, 'pieces' => $d['pieces'], 'weight_kg' => $d['weight_kg'], 'cost' => $cost, 'date' => $d['date']]);
        Audit::record('transferred', 'stock_transfers', $id);

        return ['id' => $id, 'batch_id' => $child];
    }

    public function sale(array $d): array
    {
        $this->warehouse($d['warehouse_id']);
        $customer = $this->row('customers', $d['customer_id']);
        $this->fail(! $customer->active, 'customer_id', 'Customer is inactive.');
        $this->fail($d['currency'] === 'AED' && bccomp($d['exchange_rate'], '1', 8) !== 0, 'exchange_rate', 'AED exchange rate must be 1.');
        $this->fail($d['currency'] !== 'AED' && ! DB::table('currencies')->where('company_id', $this->company)->where('code', $d['currency'])->where('active', true)->exists(), 'currency', 'Configure this currency first.');
        $converted = Decimal::multiply($d['amount'], $d['exchange_rate']);
        $this->fail(! preg_match('/^(?:0|[1-9][0-9]{0,12})\.[0-9]{2}$/', $converted), 'amount', 'Converted sale amount exceeds the supported accounting range.');
        $this->fail(bccomp($converted, '0', 2) <= 0, 'amount', 'Sale value must be at least AED 0.01 after conversion.');
        $id = $this->insert('confirmed_sales', [...collect($d)->except('idempotency_key')->all(), 'reference' => Numbering::next($this->company, 'SO'), 'amount_aed' => Decimal::multiply($d['amount'], $d['exchange_rate'])]);
        Audit::record('sale_confirmed', 'confirmed_sales', $id);

        return ['id' => $id];
    }

    public function container(array $d): array
    {
        $this->fail(DB::table('containers')->where('company_id', $this->company)->where('container_number', $d['container_number'])->exists(), 'container_number', 'This container number is already in use.');
        $sale = $this->row('confirmed_sales', $d['sale_id']);
        $this->fail($d['date'] < $sale->date, 'date', 'A container cannot precede its confirmed sale.');
        $this->warehouse($sale->warehouse_id);
        $this->fail($sale->warehouse_id !== $d['warehouse_id'], 'warehouse_id', 'A container must use its sale warehouse.');
        $already = (string) DB::table('containers')->where('sale_id', $sale->id)->where('status', '!=', 'cancelled')->sum('revenue');
        $remaining = bcsub((string) $sale->amount, $already, 2);
        $this->fail(bccomp($d['revenue'], $remaining, 2) > 0, 'revenue', 'Container revenue exceeds the unallocated confirmed sale.');
        $base = bccomp($d['revenue'], $remaining, 2) === 0 ? bcsub((string) $sale->amount_aed, (string) DB::table('containers')->where('sale_id', $sale->id)->where('status', '!=', 'cancelled')->sum('revenue_aed'), 2) : Decimal::multiply($d['revenue'], $sale->exchange_rate);
        $this->fail(bccomp($base, '0', 2) <= 0, 'revenue', 'Allocated revenue must be at least AED 0.01.');
        $id = $this->insert('containers', ['warehouse_id' => $sale->warehouse_id, 'sale_id' => $sale->id, 'reference' => Numbering::next($this->company, 'EXP'), 'container_number' => $d['container_number'], 'seal_number' => $d['seal_number'] ?? null, 'date' => $d['date'], 'revenue' => $d['revenue'], 'revenue_aed' => $base, 'status' => 'reserved']);
        $seen = [];
        foreach ($d['items'] as $i) {
            $b = $this->row('inventory_batches', $i['batch_id']);
            $this->fail($b->warehouse_id !== $sale->warehouse_id || $b->status !== 'preserved' || in_array($b->id, $seen), 'items', 'Container batches must be distinct preserved batches from its single warehouse.');
            $seen[] = $b->id;
            $free = $this->available($b->id);
            $this->fail($i['pieces'] > $free->pieces || bccomp($i['weight_kg'], $free->weight_kg, 3) > 0, 'items', 'Insufficient unreserved stock.');
            $physical = self::balance($b->id);
            $totalReservedPieces = (int) $physical->pieces - $free->pieces + $i['pieces'];
            $totalReservedKg = bcadd(bcsub((string) $physical->weight_kg, (string) $free->weight_kg, 3), $i['weight_kg'], 3);
            $this->fail(($totalReservedPieces === (int) $physical->pieces) !== (bccomp($totalReservedKg, (string) $physical->weight_kg, 3) === 0), 'items', 'Reserving all pieces must also reserve all remaining weight.');
            $this->fail(($i['pieces'] === (int) $physical->pieces) !== (bccomp($i['weight_kg'], (string) $physical->weight_kg, 3) === 0), 'items', 'Full-batch pieces and weight must be selected together.');
            DB::table('stock_reservations')->insert(['container_id' => $id, 'batch_id' => $b->id, 'pieces' => $i['pieces'], 'weight_kg' => $i['weight_kg'], 'active' => true]);
        }
        Audit::record('container_reserved', 'containers', $id);

        return ['id' => $id];
    }

    public function supplierInvoiceBalance(int $invoice): array
    {
        $i = $this->row('supplier_invoices', $invoice);
        $linkedIds = DB::table('simple_purchases')->where('supplier_invoice_id', $invoice)->pluck('id')->all();
        if ($linkedIds && DB::table('simple_events')->where('source_type', 'purchase')->where('kind', 'cancel')->whereIn('source_id', $linkedIds)->distinct()->count('source_id') === count($linkedIds)) {
            return ['credits' => $i->amount, 'paid' => '0.00', 'refunds' => '0.00', 'outstanding' => '0.00'];
        }
        $credits = (string) DB::table('stock_adjustments as a')->join('inventory_batches as b', 'b.id', '=', 'a.batch_id')->join('supplier_invoice_matches as m', 'm.receipt_item_id', '=', 'b.receipt_item_id')->where('m.invoice_id', $invoice)->where('a.status', 'approved')->sum('a.supplier_credit');
        $credits = bcsub($credits, (string) DB::table('supplier_invoice_matches')->where('invoice_id', $invoice)->sum('preexisting_credit'), 2);
        $paid = (string) DB::table('supplier_payments')->whereNotIn('id', DB::table('simple_events')->where('source_type', 'supplier-payment')->where('kind', 'cancel')->select('source_id'))->where('invoice_id', $invoice)->sum('amount');
        $refunds = (string) DB::table('supplier_refunds')->where('invoice_id', $invoice)->sum('amount');

        return ['credits' => $credits, 'paid' => $paid, 'refunds' => $refunds, 'outstanding' => bcadd(bcsub(bcsub((string) $i->amount, $credits, 2), $paid, 2), $refunds, 2)];
    }

    public function customerReturnTotals(int $container): array
    {
        return ['credit' => (string) DB::table('customer_returns')->where('container_id', $container)->sum('credit_original'), 'credit_aed' => (string) DB::table('customer_returns')->where('container_id', $container)->sum('credit_aed'), 'cost' => (string) DB::table('customer_returns')->where('container_id', $container)->sum('cost_aed')];
    }

    public function cancelContainer(int $id, array $d): array
    {
        $c = $this->row('containers', $id);
        $this->warehouse($c->warehouse_id);
        $this->fail($c->status !== 'reserved', 'container', 'Only an undispatched container may be cancelled.');
        $this->fail($d['date'] < $c->date, 'date', 'Cancellation cannot precede preparation.');
        $this->fail(DB::table('customer_receipts')->where('container_id', $id)->exists(), 'container', 'Settle customer advances before cancelling this container.');
        DB::table('stock_reservations')->where('container_id', $id)->update(['active' => false]);
        DB::table('containers')->where('id', $id)->update(['status' => 'cancelled', 'authorization_note' => $d['reason'], 'updated_at' => now()]);
        Audit::record('container_cancelled', 'containers', $id, ['reason' => $d['reason'], 'date' => $d['date']]);

        return ['id' => $id];
    }

    public function dispatch(int $id, array $d): array
    {
        $c = $this->row('containers', $id);
        $this->warehouse($c->warehouse_id);
        $this->fail($c->status !== 'reserved', 'container', 'Only a reserved container can be dispatched.');
        $this->fail($d['date'] < $c->date, 'date', 'Dispatch cannot precede container preparation.');
        foreach (DB::table('shipment_requirements')->where('container_id', $id)->where('required', true)->get() as $requirement) {
            $documents = DB::table('shipment_documents')->where('container_id', $id)->where('kind', $requirement->kind)->whereNotNull('verified_by')->where(fn ($q) => $q->whereNull('expires_on')->orWhere('expires_on', '>=', $d['date']))->get();
            $valid = $documents->contains(fn ($doc) => Storage::disk('local')->exists($doc->path) && hash_equals($doc->sha256, hash('sha256', Storage::disk('local')->get($doc->path))));
            $this->fail(! $valid, 'documents', 'A verified, unexpired document is required for '.$requirement->kind.'.');
        }

        $cost = '0.00';
        foreach (DB::table('stock_reservations')->where('container_id', $id)->where('active', true)->get() as $i) {
            $b = $this->row('inventory_batches', $i->batch_id);
            $this->fail($b->warehouse_id !== $c->warehouse_id || $b->status !== 'preserved', 'items', 'Invalid warehouse or stock condition.');
            $itemCost = $this->take($b->id, $i->pieces, (string) $i->weight_kg, 'container_dispatch', 'dispatch-'.$i->id, $id);
            DB::table('stock_reservations')->where('id', $i->id)->update(['dispatched_cost' => $itemCost]);
            $cost = bcadd($cost, $itemCost, 2);
        }
        DB::table('stock_reservations')->where('container_id', $id)->update(['active' => false]);
        $sale = $this->row('confirmed_sales', $c->sale_id);
        $debit = $this->account($sale->recognition === 'dispatch' ? 'cogs' : 'transit');
        $this->journal('dispatch_stock', $d['date'], 'Dispatch '.$c->reference, $c->warehouse_id, $this->pair($debit, $this->account('finished_inventory'), $cost));
        DB::table('containers')->where('id', $id)->update(['status' => 'dispatched', 'stock_cost' => $cost, 'dispatched_on' => $d['date'], 'authorization_note' => $d['authorization_note'], 'updated_at' => now()]);
        if ($sale->recognition === 'dispatch') {
            $this->recognize($id, $d['date']);
        }Audit::record('dispatched', 'containers', $id);

        return ['id' => $id];
    }

    private function recognize(int $id, string $date): void
    {
        $c = $this->row('containers', $id);
        $sale = $this->row('confirmed_sales', $c->sale_id);
        $advance = DB::table('customer_receipts')->where('container_id', $id)->where('was_advance', true)->get();
        $paid = Decimal::sum($advance->pluck('amount'));
        $advanceBase = Decimal::sum($advance->pluck('amount_aed'));
        $this->fail($advance->contains(fn ($p) => $p->date > $date), 'date', 'Revenue recognition cannot precede an already recorded advance.');
        $remaining = bcsub(bcsub((string) $c->revenue, $this->customerReturnTotals($id)['credit'], 2), $paid, 2);
        $receivable = Decimal::multiply($remaining, $sale->exchange_rate);
        $difference = bcsub(bcadd($advanceBase, $receivable, 2), (string) $c->revenue_aed, 2);
        $lines = [['account_id' => $this->account('customer_advances'), 'debit' => $advanceBase, 'credit' => '0'], ['account_id' => $this->account('receivable'), 'debit' => $receivable, 'credit' => '0'], ['account_id' => $this->account('sales'), 'debit' => '0', 'credit' => $c->revenue_aed]];
        if (bccomp($difference, '0', 2) > 0) {
            $lines[] = ['account_id' => $this->account('fx_gain'), 'debit' => '0', 'credit' => $difference];
        } elseif (bccomp($difference, '0', 2) < 0) {
            $lines[] = ['account_id' => $this->account('fx_loss'), 'debit' => bcsub('0', $difference, 2), 'credit' => '0'];
        }
        $this->journal('recognize_revenue', $date, 'Recognize sale '.$c->reference, $c->warehouse_id, $lines);
        DB::table('containers')->where('id', $id)->update(['recognized' => true, 'receivable_aed' => $receivable, 'updated_at' => now()]);
    }

    public function deliver(int $id, array $d): array
    {
        $c = $this->row('containers', $id);
        $this->warehouse($c->warehouse_id);
        $this->fail($c->status !== 'dispatched', 'container', 'Container must be dispatched first.');
        $this->fail($d['date'] < $c->dispatched_on, 'date', 'Delivery cannot precede dispatch.');
        if (! $c->recognized) {
            $this->journal('delivery_cost', $d['date'], 'Delivery '.$c->reference, $c->warehouse_id, $this->pair($this->account('cogs'), $this->account('transit'), (string) $c->stock_cost));
            $this->recognize($id, $d['date']);
        }
        DB::table('containers')->where('id', $id)->update(['status' => 'delivered', 'delivered_on' => $d['date'], 'updated_at' => now()]);
        Audit::record('delivered', 'containers', $id);

        return ['id' => $id];
    }

    public function receipt(int $id, array $d): array
    {
        $c = $this->row('containers', $id);
        $this->warehouse($c->warehouse_id);
        $this->fail(in_array($c->status, ['closed', 'cancelled']), 'container', 'This container is closed.');
        $sale = $this->row('confirmed_sales', $c->sale_id);
        $recognitionDate = $sale->recognition === 'dispatch' ? $c->dispatched_on : $c->delivered_on;
        $this->fail($d['date'] < $sale->date || ($c->recognized && $recognitionDate && $d['date'] < $recognitionDate), 'date', 'Payment cannot precede the confirmed sale or its recorded recognition event.');
        $paid = (string) DB::table('customer_receipts')->where('container_id', $id)->sum('amount');
        $remaining = bcsub(bcsub((string) $c->revenue, $this->customerReturnTotals($id)['credit'], 2), $paid, 2);
        $this->fail(bccomp($d['amount'], $remaining, 2) > 0, 'amount', 'Receipt exceeds this container’s outstanding amount.');
        $this->fail($sale->currency === 'AED' && bccomp($d['exchange_rate'], '1', 8) !== 0, 'exchange_rate', 'AED receipt rate must be 1.');
        $actual = Decimal::multiply($d['amount'], $d['exchange_rate']);
        $this->fail(bccomp($actual, '0', 2) <= 0, 'amount', 'Payment must convert to at least AED 0.01.');
        $ar = $c->recognized ? (bccomp($d['amount'], $remaining, 2) === 0 ? (string) $c->receivable_aed : Decimal::multiply($d['amount'], $sale->exchange_rate)) : '0.00';
        $lines = [['account_id' => $this->funding($d['funding_account_id']), 'debit' => $actual, 'credit' => '0'], ['account_id' => $this->account($c->recognized ? 'receivable' : 'customer_advances'), 'debit' => '0', 'credit' => $c->recognized ? $ar : $actual]];
        $diff = $c->recognized ? bcsub($actual, $ar, 2) : '0.00';
        if (bccomp($diff, '0', 2) > 0) {
            $lines[] = ['account_id' => $this->account('fx_gain'), 'debit' => '0', 'credit' => $diff];
        } elseif (bccomp($diff, '0', 2) < 0) {
            $lines[] = ['account_id' => $this->account('fx_loss'), 'debit' => bcsub('0', $diff, 2), 'credit' => '0'];
        }
        $j = $this->journal('customer_receipt', $d['date'], 'Customer payment '.$c->reference, $c->warehouse_id, $lines);
        $payment = $this->insert('customer_receipts', ['warehouse_id' => $c->warehouse_id, 'container_id' => $id, 'date' => $d['date'], 'amount' => $d['amount'], 'exchange_rate' => $d['exchange_rate'], 'amount_aed' => $actual, 'ar_settled_aed' => $ar, 'was_advance' => ! $c->recognized, 'journal_entry_id' => $j]);
        if ($c->recognized) {
            DB::table('containers')->where('id', $id)->update(['receivable_aed' => bcsub((string) $c->receivable_aed, $ar, 2), 'updated_at' => now()]);
        }Audit::record('customer_receipt', 'customer_receipts', $payment);

        return ['id' => $payment];
    }

    public function close(int $id, array $d): array
    {
        $c = $this->row('containers', $id);
        $this->warehouse($c->warehouse_id);
        $refunds = (string) DB::table('customer_refunds as r')->join('customer_returns as c', 'c.id', '=', 'r.return_id')->where('c.container_id', $id)->sum('r.amount');
        $remaining = bcadd(bcsub(bcsub((string) $c->revenue, $this->customerReturnTotals($id)['credit'], 2), (string) DB::table('customer_receipts')->where('container_id', $id)->sum('amount'), 2), $refunds, 2);
        $credits = (string) DB::table('customer_returns')->where('container_id', $id)->sum('customer_credit');
        $this->fail(bccomp($credits, $refunds, 2) !== 0, 'container', 'Refund the remaining customer credit before closing.');
        $this->fail($c->status !== 'delivered' || ! $c->recognized || bccomp($remaining, '0', 2) !== 0, 'container', 'Deliver and fully settle this container before finalizing profit.');
        DB::table('containers')->where('id', $id)->update(['status' => 'closed', 'updated_at' => now()]);
        Audit::record('profit_finalized', 'containers', $id);

        return ['id' => $id];
    }
}
