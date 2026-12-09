<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\DailyAccounts;
use App\Services\Audit;
use App\Services\Decimal;
use App\Services\Numbering;
use App\Services\Operations;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SimpleController extends Controller
{
    use DailyAccounts;

    private function ops(Request $r, string $permission): Operations
    {
        abort_unless($r->user()->company_id && $r->user()->canDo($permission), 403);

        return new Operations($r->user());
    }

    private function warehouses(Request $r): array
    {
        $r->validate(['warehouse_id' => 'nullable|integer']);
        $ids = $r->user()->warehouseIds(true);
        if ($r->filled('warehouse_id')) {
            abort_unless(in_array($r->integer('warehouse_id'), $ids), 403);

            return [$r->integer('warehouse_id')];
        }

        return $ids;
    }

    private function money(bool $positive = false): array
    {
        return ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/', 'numeric', $positive ? 'gt:0' : 'min:0'];
    }

    private function common(): array
    {
        return ['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'warehouse_id' => 'required|integer'];
    }

    public function stock(Request $r)
    {
        $this->ops($r, 'operations.view');
        $ids = $this->warehouses($r);
        $company = $r->user()->company_id;
        $finance = $r->user()->canDo('finance.view');
        $material = DB::table('material_lots as l')->join('material_items as i', 'i.id', '=', 'l.material_id')->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')->leftJoin('material_movements as m', 'm.lot_id', '=', 'l.id')->where('l.company_id', $company)->whereIn('l.warehouse_id', $ids)->selectRaw('i.id as item_id,i.name,i.unit,l.warehouse_id,w.name as warehouse,ROUND(COALESCE(SUM(m.quantity),0),3) as available,ROUND(COALESCE(SUM(m.value_aed),0),2) as value_aed,COALESCE(SUM(CASE WHEN m.reason=\'purchase_cancel\' OR (m.quantity>0 AND m.reason!=\'customer_return\') THEN m.quantity ELSE 0 END),0) as received')->groupBy('i.id', 'i.name', 'i.unit', 'l.warehouse_id', 'w.name')->get();
        $delivered = DB::table('simple_delivery_lines as x')->join('simple_deliveries as d', 'd.id', '=', 'x.delivery_id')->join('material_lots as l', 'l.id', '=', 'x.lot_id')->where('d.company_id', $company)->whereIn('d.warehouse_id', $ids)->selectRaw('l.material_id,d.warehouse_id,SUM(x.quantity) as quantity')->groupBy('l.material_id', 'd.warehouse_id')->get()->keyBy(fn ($x) => $x->warehouse_id.':'.$x->material_id);
        $rows = [];
        foreach ($material as $m) {
            $row = ['key' => 'material:'.$m->item_id, 'item_id' => $m->item_id, 'warehouse_id' => $m->warehouse_id, 'warehouse' => $m->warehouse, 'name' => $m->name, 'unit' => $m->unit, 'received' => bcadd((string) $m->received, '0', 3), 'available' => bcadd((string) $m->available, '0', 3), 'delivered' => bcadd((string) ($delivered->get($m->warehouse_id.':'.$m->item_id)?->quantity ?? 0), '0', 3)];
            if ($finance) {
                $row['value_aed'] = Decimal::money((string) $m->value_aed);
            }$rows[] = $row;
        }
        $batches = DB::table('inventory_batches as b')->join('species as s', 's.id', '=', 'b.species_id')->join('warehouses as w', 'w.id', '=', 'b.warehouse_id')->where('b.company_id', $company)->whereIn('b.warehouse_id', $ids)->select('b.*', 's.name as species', 'w.name as warehouse')->get();
        if ($batches->isNotEmpty()) {
            $batchIds = $batches->pluck('id')->all();
            $movements = DB::table('stock_movements')->whereIn('batch_id', $batchIds)->selectRaw('batch_id, COALESCE(SUM(pieces),0) as pieces, COALESCE(SUM(weight_kg),0) as weight_kg, COALESCE(SUM(value_aed),0) as value_aed, COALESCE(SUM(CASE WHEN pieces > 0 THEN pieces ELSE 0 END),0) as received')->groupBy('batch_id')->get()->keyBy('batch_id');
            $activeRes = DB::table('stock_reservations')->whereIn('batch_id', $batchIds)->where('active', true)->selectRaw('batch_id, COALESCE(SUM(pieces),0) as pieces')->groupBy('batch_id')->get()->keyBy('batch_id');
            $oldDeliveredMap = DB::table('stock_reservations as r')->join('containers as c', 'c.id', '=', 'r.container_id')->whereIn('r.batch_id', $batchIds)->whereIn('c.status', ['dispatched', 'delivered', 'closed'])->selectRaw('r.batch_id, COALESCE(SUM(r.pieces),0) as pieces')->groupBy('r.batch_id')->get()->keyBy('batch_id');
            $newDeliveredMap = DB::table('simple_delivery_lines')->whereIn('batch_id', $batchIds)->selectRaw('batch_id, COALESCE(SUM(quantity),0) as quantity')->groupBy('batch_id')->get()->keyBy('batch_id');
            foreach ($batches as $b) {
                $mov = $movements->get($b->id);
                $pieces = (int) ($mov?->pieces ?? 0);
                $reserved = (int) ($activeRes->get($b->id)?->pieces ?? 0);
                $oldDelivered = $oldDeliveredMap->get($b->id)?->pieces ?? 0;
                $newDelivered = $newDeliveredMap->get($b->id)?->quantity ?? 0;
                $row = ['key' => 'batch:'.$b->id, 'warehouse_id' => $b->warehouse_id, 'warehouse' => $b->warehouse, 'name' => $b->species.($b->grade ? ' / '.$b->grade : '').' · '.$b->reference, 'unit' => 'piece', 'received' => (string) ($mov?->received ?? 0), 'available' => (string) ($pieces - $reserved), 'on_hand' => (string) $pieces, 'weight_kg' => (string) ($mov?->weight_kg ?? '0'), 'delivered' => bcadd((string) $oldDelivered, (string) $newDelivered, 3), 'reserved' => $reserved];
                if ($finance) {
                    $row['value_aed'] = Decimal::money((string) ($mov?->value_aed ?? '0'));
                }
                $rows[] = $row;
            }
        }

        $returns = DB::table('simple_return_lines as r')->join('simple_delivery_lines as x', 'x.id', '=', 'r.delivery_line_id')->join('simple_deliveries as d', 'd.id', '=', 'x.delivery_id')->leftJoin('material_lots as l', 'l.id', '=', 'x.lot_id')->where('d.company_id', $company)->whereIn('d.warehouse_id', $ids)->selectRaw('d.warehouse_id,l.material_id,x.batch_id,SUM(r.quantity) as quantity')->groupBy('d.warehouse_id', 'l.material_id', 'x.batch_id')->get()->keyBy(fn ($x) => $x->warehouse_id.':'.($x->batch_id ? 'batch:'.$x->batch_id : 'material:'.$x->material_id));
        foreach ($rows as &$row) {
            $returned = $returns->get($row['warehouse_id'].':'.$row['key']);
            $row['delivered'] = bcsub($row['delivered'], (string) ($returned?->quantity ?? '0'), 3);
        }
        unset($row);

        return response()->json(['data' => $rows]);
    }

    public function summary(Request $r)
    {
        $this->dates($r);
        $this->ops($r, 'dashboard.view');
        $ids = $this->warehouses($r);
        $result = ['stock' => [], 'finance' => null, 'salary_paid' => null, 'salary_due' => null];
        if ($r->user()->canDo('operations.view')) {
            $rows = $this->stock($r)->getData(true)['data'];
            $units = [];
            foreach ($rows as $row) {
                $unit = $row['unit'];
                $units[$unit] ??= ['unit' => $unit, 'available' => '0.000', 'delivered' => '0.000'];
                foreach (['available', 'delivered'] as $key) {
                    $units[$unit][$key] = bcadd($units[$unit][$key], (string) $row[$key], 3);
                }
            }$result['stock'] = array_values($units);
        }
        if ($r->user()->canDo('finance.view')) {
            $report = (new OperationsController)->report($r)->getData(true);
            $f = $report['totals'];
            if ($r->user()->isSuperAdmin() && ! $r->filled('warehouse_id')) {
                foreach ($report['unallocated_company_activity'] as $entry) {
                    if ($entry['type'] === 'revenue') {
                        $f['revenue'] = bcsub($f['revenue'], (string) $entry['balance'], 2);
                    } elseif ($entry['type'] === 'cogs') {
                        $f['cogs'] = bcadd($f['cogs'], (string) $entry['balance'], 2);
                    } else {
                        $f['expenses'] = bcadd($f['expenses'], (string) $entry['balance'], 2);
                    }
                }
            }
            $result['finance'] = ['income' => $f['revenue'], 'stock_cost' => $f['cogs'], 'expenses' => $f['expenses'], 'profit' => $report['combined_net_profit'] ?? $f['net_profit']];
        }
        if ($r->user()->canDo('hr.view')) {
            $salary = $this->salaries($r)->getData(true)['data'];
            $result['salary_paid'] = Decimal::sum(array_column($salary, 'paid'));
            $result['salary_due'] = Decimal::sum(array_column($salary, 'payable'));
        }

        return response()->json($result);
    }

    public function receive(Request $r)
    {
        $ops = $this->ops($r, 'operations.manage');
        $d = $r->validate([...$this->common(), 'supplier_id' => 'nullable|integer', 'invoice_reference' => 'nullable|string|max:100', 'due_on' => 'nullable|date_format:Y-m-d|after_or_equal:date', 'name' => 'required|string|max:255', 'unit' => 'required|in:piece,kg,bag,litre', 'quantity' => 'required|numeric|gt:0|max:99999999|decimal:0,3', 'total_cost' => $this->money(), 'funding_account_id' => 'nullable|integer']);
        $d['warehouse_id'] = (int) $d['warehouse_id'];

        return response()->json($ops->execute('simple:receive', $d, function () use ($ops, $d, $r) {
            $ops->warehouse($d['warehouse_id']);
            $item = DB::table('material_items')->where('company_id', $r->user()->company_id)->where('name', $d['name'])->first();
            $ops->fail($item && ($item->unit !== $d['unit'] || ! $item->active), 'unit', 'Use the existing item’s unit, or choose a different item name.');
            $ops->fail($d['unit'] === 'piece' && bccomp((string) $d['quantity'], bcadd((string) $d['quantity'], '0', 0), 3) !== 0, 'quantity', 'Pieces must be whole numbers.');
            $itemId = $item?->id ?? $ops->insert('material_items', ['name' => $d['name'], 'unit' => $d['unit'], 'kind' => 'other', 'reorder_level' => '0', 'active' => true]);
            if (bccomp($d['total_cost'], '0', 2) > 0) {
                abort_unless($r->user()->canDo('finance.post'), 403);
            }
            $supplier = $d['supplier_id'] ?? null;
            if ($supplier) {
                $partner = $ops->row('suppliers', (int) $supplier);
                $ops->fail(! $partner->active, 'supplier_id', 'Choose an active supplier.');
            }
            $funding = $d['funding_account_id'] ?? null;
            $ops->fail(! $funding && bccomp($d['total_cost'], '0', 2) > 0 && (! $supplier || empty($d['invoice_reference'])), 'supplier_id', 'Unpaid purchases need a supplier and invoice reference.');
            if ($supplier && ! empty($d['invoice_reference'])) {
                $ops->fail(DB::table('simple_purchases as p')->join('material_lots as l', 'l.id', '=', 'p.lot_id')->where('p.company_id', $r->user()->company_id)->where('l.supplier_id', $supplier)->where('p.invoice_reference', $d['invoice_reference'])->exists() || DB::table('supplier_invoices')->where('company_id', $r->user()->company_id)->where('supplier_id', $supplier)->where('reference', $d['invoice_reference'])->exists(), 'invoice_reference', 'This supplier invoice is already recorded.');
            }
            if ($funding || bccomp((string) $d['total_cost'], '0', 2) > 0) {
                abort_unless($r->user()->canDo('finance.post'), 403);
            }
            $j = $ops->journal('simple_stock_in', $d['date'], 'Stock received: '.$d['name'], $d['warehouse_id'], $ops->pair($ops->account('materials'), $ops->funding($funding), (string) $d['total_cost']));
            $id = $ops->insert('material_lots', ['warehouse_id' => $d['warehouse_id'], 'supplier_id' => $supplier, 'material_id' => $itemId, 'reference' => Numbering::next($r->user()->company_id, 'STK'), 'date' => $d['date'], 'journal_entry_id' => $j]);
            DB::table('material_movements')->insert(['company_id' => $r->user()->company_id, 'lot_id' => $id, 'quantity' => $d['quantity'], 'value_aed' => $d['total_cost'], 'reason' => 'purchase', 'created_by' => $r->user()->id, 'created_at' => now()]);
            $invoice = null;
            if (! $funding && bccomp($d['total_cost'], '0', 2) > 0) {
                $invoice = $ops->insert('supplier_invoices', ['warehouse_id' => $d['warehouse_id'], 'supplier_id' => $supplier, 'reference' => $d['invoice_reference'], 'date' => $d['date'], 'due_on' => $d['due_on'] ?? $d['date'], 'amount' => $d['total_cost']]);
                DB::table('supplier_invoice_matches')->insert(['invoice_id' => $invoice, 'material_lot_id' => $id, 'amount' => $d['total_cost']]);
            }
            $ops->insert('simple_purchases', ['warehouse_id' => $d['warehouse_id'], 'lot_id' => $id, 'supplier_invoice_id' => $invoice, 'invoice_reference' => $d['invoice_reference'] ?? null, 'due_on' => $d['due_on'] ?? null, 'funding_account_id' => $funding, 'amount' => $d['total_cost'], 'created_by' => $r->user()->id]);
            Audit::record('stock_received', 'material_lots', $id);

            return ['id' => $id];
        }), 201);
    }

    public function deliver(Request $r)
    {
        $ops = $this->ops($r, 'operations.manage');
        $d = $r->validate([...$this->common(), 'stock_key' => ['required', 'string', 'regex:/^(material|batch):[1-9][0-9]*$/'], 'quantity' => 'required|numeric|gt:0|max:99999999|decimal:0,3', 'weight_kg' => 'nullable|numeric|gt:0|max:99999999|decimal:0,3', 'customer_id' => 'nullable|integer', 'destination' => 'required|string|max:255', 'notes' => 'nullable|string|max:2000', 'sale_amount' => $this->money(), 'paid' => 'required|boolean', 'funding_account_id' => 'nullable|integer']);
        $d['warehouse_id'] = (int) $d['warehouse_id'];

        return response()->json($ops->execute('simple:deliver', $d, function () use ($ops, $d, $r) {
            $w = $d['warehouse_id'];
            $ops->warehouse($w);
            if (! empty($d['customer_id'])) {
                $partner = $ops->row('customers', (int) $d['customer_id']);
                $ops->fail(! $partner->active, 'customer_id', 'Choose an active customer.');
            }
            [$kind,$source] = explode(':', $d['stock_key']);
            $lines = [];
            $cost = '0.00';
            if ($kind === 'batch') {
                $b = $ops->row('inventory_batches', (int) $source);
                $ops->fail($d['date'] < substr($b->received_at, 0, 10), 'date', 'Delivery cannot precede receiving.');
                $ops->fail($b->warehouse_id !== $w, 'stock_key', 'Select stock from this warehouse.');
                $ops->fail(bccomp((string) $d['quantity'], bcadd((string) $d['quantity'], '0', 0), 3) !== 0, 'quantity', 'Pieces must be whole numbers.');
                $ops->fail(empty($d['weight_kg']), 'weight_kg', 'Confirm the delivered weight for this existing batch.');
                $cost = $ops->take($b->id, (int) $d['quantity'], (string) $d['weight_kg'], 'simple_delivery', 'delivery');
                $account = $ops->account($b->status === 'raw' ? 'raw_inventory' : 'finished_inventory');
                $lines[] = ['batch_id' => $b->id, 'quantity' => $d['quantity'], 'weight_kg' => $d['weight_kg'], 'cost' => $cost];
            } else {
                $item = $ops->row('material_items', (int) $source);
                $remaining = bcadd((string) $d['quantity'], '0', 3);
                $ops->fail($item->unit === 'piece' && bccomp($remaining, bcadd($remaining, '0', 0), 3) !== 0, 'quantity', 'Pieces must be whole numbers.');
                $lots = DB::table('material_lots')->where('company_id', $r->user()->company_id)->where('warehouse_id', $w)->where('material_id', $item->id)->orderBy('date')->orderBy('id')->get();
                foreach ($lots as $lot) {
                    if (bccomp($remaining, '0', 3) <= 0) {
                        break;
                    }$balance = Operations::materialBalance($lot->id);
                    if (bccomp((string) $balance->quantity, '0', 3) <= 0) {
                        continue;
                    }
                    $ops->fail($d['date'] < $lot->date, 'date', 'Delivery cannot precede receiving.');
                    $qty = bccomp($remaining, (string) $balance->quantity, 3) >= 0 ? (string) $balance->quantity : $remaining;
                    $value = bccomp($qty, (string) $balance->quantity, 3) === 0 ? (string) $balance->value_aed : Decimal::ratio((string) $balance->value_aed, $qty, $balance->quantity);
                    DB::table('material_movements')->insert(['company_id' => $r->user()->company_id, 'lot_id' => $lot->id, 'quantity' => bcsub('0', $qty, 3), 'value_aed' => bcsub('0', $value, 2), 'reason' => 'simple_delivery', 'created_by' => $r->user()->id, 'created_at' => now()]);
                    $lines[] = ['lot_id' => $lot->id, 'quantity' => $qty, 'cost' => $value];
                    $cost = bcadd($cost, $value, 2);
                    $remaining = bcsub($remaining, $qty, 3);
                }
                $ops->fail(bccomp($remaining, '0', 3) > 0, 'quantity', 'Not enough stock available.');
                $account = $ops->account('materials');
            }
            $id = $ops->insert('simple_deliveries', ['warehouse_id' => $w, 'reference' => Numbering::next($r->user()->company_id, 'DEL'), 'date' => $d['date'], 'customer_id' => $d['customer_id'] ?? null, 'destination' => $d['destination'], 'notes' => $d['notes'] ?? null, 'sale_amount' => $d['sale_amount'], 'stock_cost' => $cost, 'created_by' => $r->user()->id]);
            foreach ($lines as $line) {
                DB::table('simple_delivery_lines')->insert(['delivery_id' => $id, ...$line]);
            }
            $ops->journal('simple_delivery_stock', $d['date'], 'Stock delivered #'.$id, $w, $ops->pair($ops->account('cogs'), $account, $cost));
            if (bccomp($d['sale_amount'], '0', 2) > 0) {
                abort_unless($r->user()->canDo('finance.post'), 403);
                $ops->journal('simple_delivery_sale', $d['date'], 'Sale on delivery #'.$id, $w, $ops->pair($ops->account('receivable'), $ops->account('sales'), $d['sale_amount']));
                if ($d['paid']) {
                    $this->receipt($ops, $r, $id, ['date' => $d['date'], 'amount' => $d['sale_amount'], 'funding_account_id' => $d['funding_account_id'] ?? null]);
                }
            }
            Audit::record('delivered', 'simple_deliveries', $id);

            return ['id' => $id];
        }), 201);
    }

    private function receipt(Operations $ops, Request $r, int $id, array $d): int
    {
        $delivery = $ops->row('simple_deliveries', $id);
        $ops->warehouse($delivery->warehouse_id);
        $ops->fail($this->cancelled('delivery', $id), 'delivery', 'This delivery is cancelled.');
        $money = $this->deliveryMoney($delivery);
        $ops->fail($d['date'] < max($delivery->date, DB::table('simple_events')->where('source_type', 'delivery')->where('source_id', $id)->max('date') ?? $delivery->date), 'date', 'Payment cannot precede delivery or its latest return.');
        $ops->fail(bccomp($d['amount'], $money['due'], 2) > 0, 'amount', 'Payment exceeds the amount due.');
        $ops->fail(empty($d['funding_account_id']), 'funding_account_id', 'Select cash or bank.');
        $j = $ops->journal('simple_delivery_payment', $d['date'], 'Payment for delivery '.$delivery->reference, $delivery->warehouse_id, $ops->pair($ops->funding((int) $d['funding_account_id']), $ops->account('receivable'), $d['amount']));
        $payment = $ops->insert('simple_delivery_receipts', ['warehouse_id' => $delivery->warehouse_id, 'delivery_id' => $id, 'date' => $d['date'], 'amount' => $d['amount'], 'funding_account_id' => $d['funding_account_id'], 'journal_entry_id' => $j]);
        Audit::record('delivery_payment', 'simple_delivery_receipts', $payment);

        return $payment;
    }

    public function payment(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.post');
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'amount' => $this->money(true), 'funding_account_id' => 'required|integer']);

        return response()->json($ops->execute('simple:payment:'.$id, $d, fn () => ['id' => $this->receipt($ops, $r, $id, $d)]), 201);
    }

    public function deliveries(Request $r)
    {
        $this->ops($r, 'operations.view');
        $ids = $this->warehouses($r);
        $finance = $r->user()->canDo('finance.view');
        $rows = [];
        $simpleDeliveries = DB::table('simple_deliveries as d')->join('warehouses as w', 'w.id', '=', 'd.warehouse_id')->where('d.company_id', $r->user()->company_id)->whereIn('d.warehouse_id', $ids)->select('d.*', 'w.name as warehouse')->orderByDesc('d.id')->get();
        if ($simpleDeliveries->isNotEmpty()) {
            $deliveryIds = $simpleDeliveries->pluck('id')->all();
            $deliveryLines = DB::table('simple_delivery_lines as x')->leftJoin('material_lots as l', 'l.id', '=', 'x.lot_id')->leftJoin('material_items as i', 'i.id', '=', 'l.material_id')->leftJoin('inventory_batches as b', 'b.id', '=', 'x.batch_id')->whereIn('x.delivery_id', $deliveryIds)->select('x.*', 'i.name', 'i.unit', 'b.reference as batch')->get()->groupBy('delivery_id');
            $deliveryPaid = DB::table('simple_delivery_receipts')->whereIn('delivery_id', $deliveryIds)->selectRaw('delivery_id, COALESCE(SUM(amount),0) as paid')->groupBy('delivery_id')->get()->keyBy('delivery_id');
            foreach ($simpleDeliveries as $d) {
                $lines = $deliveryLines->get($d->id, collect());
                $d->items = $lines->map(fn ($l) => ['name' => $l->name ?? $l->batch, 'quantity' => (string) $l->quantity, 'unit' => $l->unit ?? 'piece']);
                $d->source = 'simple';
                $d->customer = $d->customer_id ? DB::table('customers')->where('id', $d->customer_id)->value('name') : null;
                $d->cancelled = $this->cancelled('delivery', $d->id);
                $paid = (string) ($deliveryPaid->get($d->id)?->paid ?? '0');
                $money = $this->deliveryMoney($d);
                $d->amount_due = $money['due'];
                $d->credited = $money['credit'];
                $d->net_sale = $money['net_sale'];
                if (! $finance) {
                    unset($d->sale_amount,$d->stock_cost,$d->amount_due,$d->credited,$d->net_sale);
                }
                $rows[] = $d;
            }
        }
        $containers = DB::table('containers as c')->join('confirmed_sales as s', 's.id', '=', 'c.sale_id')->join('warehouses as w', 'w.id', '=', 'c.warehouse_id')->where('c.company_id', $r->user()->company_id)->whereIn('c.warehouse_id', $ids)->whereIn('c.status', ['dispatched', 'delivered', 'closed'])->select('c.id', 'c.reference', 'c.warehouse_id', 'c.dispatched_on as date', 'w.name as warehouse', 's.destination', 'c.revenue as sale_amount', 's.currency')->get();
        if ($containers->isNotEmpty()) {
            $containerIds = $containers->pluck('id')->all();
            $containerLines = DB::table('stock_reservations as x')->join('inventory_batches as b', 'b.id', '=', 'x.batch_id')->whereIn('x.container_id', $containerIds)->select('x.container_id', 'b.reference as name', 'x.pieces as quantity')->get()->groupBy('container_id');
            foreach ($containers as $c) {
                $c->source = 'existing';
                $c->items = $containerLines->get($c->id, collect())->map(fn ($l) => ['name' => $l->name, 'quantity' => (string) $l->quantity, 'unit' => 'piece']);
                if (! $finance) {
                    unset($c->sale_amount);
                }
                $rows[] = $c;
            }
        }
        $this->dates($r);
        $rows = array_values(array_filter($rows, fn ($x) => (! $r->filled('from') || $x->date >= $r->input('from')) && (! $r->filled('to') || $x->date <= $r->input('to'))));
        usort($rows, fn ($a, $b) => strcmp((string) ($b->date ?? ''), (string) ($a->date ?? '')));

        return response()->json(['data' => $rows]);
    }

    public function expenses(Request $r)
    {
        $this->ops($r, 'finance.view');
        $ids = $this->warehouses($r);
        $rows = DB::table('operation_costs as c')->leftJoin('warehouses as w', 'w.id', '=', 'c.warehouse_id')->where('c.company_id', $r->user()->company_id)->whereIn('c.warehouse_id', $ids)->select('c.id', 'c.warehouse_id', 'c.employee_id', 'c.trip_id', 'c.processing_id', 'c.container_id', 'c.bill_id', 'c.reference', 'c.date', 'c.description', 'c.category', 'c.amount', 'w.name as warehouse')->get()->all();
        foreach ($rows as $x) {
            $x->source = 'expense';
            $x->cancelled = $this->cancelled('expense', $x->id) || DB::table('work_entries as w')->join('simple_events as e', 'e.source_id', '=', 'w.id')->where('w.cost_id', $x->id)->where('e.source_type', 'work')->where('e.kind', 'cancel')->exists();
            $x->can_cancel = ! $x->employee_id && ! $x->trip_id && ! $x->processing_id && ! $x->container_id && ! $x->bill_id;
        }
        foreach (DB::table('expenses as e')->join('journal_entries as j', 'j.id', '=', 'e.journal_entry_id')->leftJoin('warehouses as w', 'w.id', '=', 'j.warehouse_id')->where('e.company_id', $r->user()->company_id)->where(fn ($q) => $q->whereIn('j.warehouse_id', $ids)->when($r->user()->isSuperAdmin() && ! $r->filled('warehouse_id'), fn ($q) => $q->orWhereNull('j.warehouse_id')))->select('e.id', 'j.date', 'e.description', 'e.amount', 'w.name as warehouse')->get() as $e) {
            $e->reference = 'EXP-'.$e->id;
            $e->category = 'General';
            $e->source = 'legacy-expense';
            $e->can_cancel = false;
            $e->cancelled = false;
            $rows[] = $e;
        }
        $this->dates($r);
        $rows = array_values(array_filter($rows, fn ($x) => (! $r->filled('from') || $x->date >= $r->input('from')) && (! $r->filled('to') || $x->date <= $r->input('to'))));
        usort($rows, fn ($a, $b) => strcmp((string) ($b->date ?? ''), (string) ($a->date ?? '')));

        return response()->json(['data' => $rows]);
    }

    public function expense(Request $r)
    {
        $ops = $this->ops($r, 'finance.post');
        $d = $r->validate([...$this->common(), 'category' => 'required|string|max:100', 'description' => 'required|string|max:255', 'amount' => $this->money(true), 'funding_account_id' => 'nullable|integer']);
        $d['warehouse_id'] = (int) $d['warehouse_id'];

        return response()->json($ops->execute('simple:expense', $d, fn () => $ops->cost($d)), 201);
    }

    public function salaries(Request $r)
    {
        $this->ops($r, 'hr.view');
        $employees = DB::table('employees as e')->join('warehouses as w', 'w.id', '=', 'e.warehouse_id')->where('e.company_id', $r->user()->company_id)->whereIn('e.warehouse_id', $this->warehouses($r))->select('e.*', 'w.name as warehouse')->get();
        if ($employees->isEmpty()) {
            return response()->json(['data' => []]);
        }
        $empIds = $employees->pluck('id')->all();
        $whIds = $employees->pluck('warehouse_id')->unique()->values()->all();
        $accruedMap = DB::table('work_entries')->whereNotIn('id', DB::table('simple_events')->where('kind', 'cancel')->where('source_type', 'work')->select('source_id'))->whereIn('employee_id', $empIds)->whereIn('warehouse_id', $whIds)->selectRaw('warehouse_id, employee_id, COALESCE(SUM(amount),0) as accrued')->groupBy('warehouse_id', 'employee_id')->get()->keyBy(fn ($row) => $row->warehouse_id.':'.$row->employee_id);
        $paymentRows = DB::table('employee_payments')->whereNotIn('id', DB::table('simple_events')->where('kind', 'cancel')->where('source_type', 'employee-payment')->select('source_id'))->whereIn('employee_id', $empIds)->whereIn('warehouse_id', $whIds)->selectRaw('warehouse_id, employee_id, kind, COALESCE(SUM(amount),0) as total')->groupBy('warehouse_id', 'employee_id', 'kind')->get()->groupBy(fn ($row) => $row->warehouse_id.':'.$row->employee_id);
        $deductionMap = DB::table('payroll_lines as l')->join('payroll_runs as r', 'r.id', '=', 'l.run_id')->whereIn('l.employee_id', $empIds)->whereIn('r.warehouse_id', $whIds)->where('r.status', 'posted')->selectRaw('r.warehouse_id, l.employee_id, COALESCE(SUM(l.deductions),0) as deductions')->groupBy('r.warehouse_id', 'l.employee_id')->get()->keyBy(fn ($row) => $row->warehouse_id.':'.$row->employee_id);
        $rows = [];
        foreach ($employees as $e) {
            $key = $e->warehouse_id.':'.$e->id;
            $accrued = Decimal::money((string) ($accruedMap->get($key)?->accrued ?? '0'));
            $nonAdvancePaid = '0.00';
            $wagesPaid = '0.00';
            $advance = '0.00';
            foreach ($paymentRows->get($key, collect()) as $p) {
                $amt = (string) $p->total;
                if ($p->kind !== 'advance') {
                    $nonAdvancePaid = bcadd($nonAdvancePaid, $amt, 2);
                }
                if ($p->kind === 'wages') {
                    $wagesPaid = bcadd($wagesPaid, $amt, 2);
                }
                if ($p->kind === 'advance') {
                    $advance = bcadd($advance, $amt, 2);
                }
                if ($p->kind === 'advance_recovery') {
                    $advance = bcsub($advance, $amt, 2);
                }
            }
            $deductions = (string) ($deductionMap->get($key)?->deductions ?? '0');
            $payable = bcsub(bcsub($accrued, $nonAdvancePaid, 2), $deductions, 2);
            $rows[] = ['id' => $e->id, 'name' => $e->name, 'warehouse' => $e->warehouse, 'warehouse_id' => $e->warehouse_id, 'payment_basis' => $e->payment_basis, 'rate' => Decimal::money((string) $e->rate), 'phone' => $e->phone, 'active' => (bool) $e->active, 'accrued' => $accrued, 'paid' => Decimal::money($wagesPaid), 'deductions' => $deductions, 'payable' => $payable, 'advances' => $advance];
        }

        return response()->json(['data' => $rows]);
    }

    public function salary(Request $r)
    {
        $ops = $this->ops($r, 'hr.pay');
        $d = $r->validate([...$this->common(), 'employee_id' => 'required|integer', 'kind' => 'required|in:salary,payment,advance', 'salary_amount' => $this->money(), 'paid_amount' => $this->money(), 'funding_account_id' => 'required|integer']);
        $d['warehouse_id'] = (int) $d['warehouse_id'];
        $d['employee_id'] = (int) $d['employee_id'];

        return response()->json($ops->execute('simple:salary', $d, function () use ($ops, $d) {
            $e = $ops->row('employees', $d['employee_id']);
            $ops->warehouse($d['warehouse_id']);
            $ops->fail($e->warehouse_id !== $d['warehouse_id'] || ! $e->active, 'employee_id', 'Choose an active employee in this warehouse.');
            $result = [];
            if ($d['kind'] === 'advance') {
                $ops->fail(bccomp($d['paid_amount'], '0', 2) <= 0, 'paid_amount', 'Enter an advance amount.');

                return $ops->employeePayment([...$d, 'kind' => 'advance', 'amount' => $d['paid_amount']]);
            }
            if ($d['kind'] === 'payment') {
                $ops->fail(bccomp($d['paid_amount'], '0', 2) <= 0, 'paid_amount', 'Enter a payment amount.');

                return $ops->employeePayment([...$d, 'kind' => 'wages', 'amount' => $d['paid_amount']]);
            }
            $month = substr($d['date'], 0, 7);
            $has = DB::table('work_entries')->whereNotIn('id', DB::table('simple_events')->where('kind', 'cancel')->where('source_type', 'work')->select('source_id'))->where('employee_id', $e->id)->where('warehouse_id', $e->warehouse_id)->where('basis', 'monthly')->whereBetween('date', [$month.'-01', Carbon::parse($d['date'])->endOfMonth()->toDateString()])->exists();
            if (! $has) {
                $ops->fail(bccomp($d['salary_amount'], '0', 2) <= 0, 'salary_amount', 'Enter the salary for this month.');
                $result['work_id'] = $ops->work([...$d, 'job_type' => 'Salary', 'basis' => 'monthly', 'quantity' => '1', 'rate' => $d['salary_amount']])['id'];
            }
            if (bccomp($d['paid_amount'], '0', 2) > 0) {
                $result['payment_id'] = $ops->employeePayment([...$d, 'kind' => 'wages', 'amount' => $d['paid_amount']])['id'];
            }
            $ops->fail(! $result, 'salary_amount', 'This month’s salary is already recorded. Enter a payment amount to pay the balance.');

            return $result;
        }), 201);
    }
}
