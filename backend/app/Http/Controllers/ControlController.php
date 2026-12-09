<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use App\Services\Decimal;
use App\Services\Numbering;
use App\Services\Operations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ControlController extends Controller
{
    private const TABLES = ['refunds' => ['supplier_refunds', 'finance.view'], 'material-counts' => ['material_adjustments', 'operations.view'], 'adjustments' => ['stock_adjustments', 'operations.view'], 'invoices' => ['supplier_invoices', 'finance.view'], 'payments' => ['supplier_payments', 'finance.view'], 'payroll' => ['payroll_runs', 'hr.view'], 'documents' => ['shipment_documents', 'operations.view']];

    private function ops(Request $r, string $permission): Operations
    {
        abort_unless($r->user()->company_id && $r->user()->canDo($permission), 403);

        return new Operations($r->user());
    }

    public function index(Request $r, string $resource)
    {
        abort_unless(isset(self::TABLES[$resource]), 404);
        [$table,$permission] = self::TABLES[$resource];
        $this->ops($r, $permission);
        $r->validate(['warehouse_id' => 'nullable|integer', 'page' => 'nullable|integer|min:1']);
        $q = DB::table($table)->where('company_id', $r->user()->company_id)->whereIn('warehouse_id', $r->user()->warehouseIds(true));
        if ($r->filled('warehouse_id')) {
            $q->where('warehouse_id', $r->integer('warehouse_id'));
        }
        $page = $q->orderByDesc('id')->paginate(20);
        $page->getCollection()->transform(function ($row) use ($resource, $r) {
            if ($resource === 'invoices') {
                foreach ((new Operations($r->user()))->supplierInvoiceBalance($row->id) as $key => $value) {
                    $row->$key = $value;
                }
                $row->supplier = DB::table('suppliers')->where('id', $row->supplier_id)->value('name');
            }
            if ($resource === 'payroll') {
                $row->lines = DB::table('payroll_lines as p')->join('employees as e', 'e.id', '=', 'p.employee_id')->where('run_id', $row->id)->select('p.*', 'e.name')->get();
            }
            if ($resource === 'documents') {
                unset($row->path);
            }

            if (in_array($resource, ['adjustments', 'material-counts']) && ! $r->user()->canDo('finance.view')) {
                unset($row->value_aed,$row->supplier_credit,$row->journal_entry_id);
            }

            return $row;
        });

        return response()->json($page);
    }

    private function normalizeIds(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->normalizeIds($value);
            } elseif ($value !== null && (str_ends_with((string) $key, '_id') || $key === 'pieces')) {
                $data[$key] = (int) $value;
            }
        }

        return $data;
    }

    public function store(Request $r, string $resource)
    {
        $permission = match ($resource) {
            'material-counts','adjustments' => 'operations.manage','invoices','payments','refunds' => 'finance.post','payroll' => 'hr.pay',default => null
        };
        abort_unless($permission, 404);
        $ops = $this->ops($r, $permission);
        $base = ['idempotency_key' => 'required|uuid', 'warehouse_id' => 'required|integer', 'date' => 'required|date_format:Y-m-d'];
        $money = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/'];
        $rules = match ($resource) {
            'material-counts' => [...$base, 'lot_id' => 'required|integer', 'kind' => 'required|in:count,writeoff', 'quantity' => 'required|numeric|min:0|max:99999999|decimal:0,3', 'reason' => 'required|string|min:10|max:2000'],
            'adjustments' => [...$base, 'batch_id' => 'required|integer', 'kind' => 'required|in:count,writeoff,supplier_return', 'pieces' => 'required|integer|min:0|max:100000000', 'weight_kg' => 'required|numeric|min:0|max:99999999|decimal:0,3', 'reason' => 'required|string|min:10|max:2000'],
            'invoices' => [...$base, 'supplier_id' => 'required|integer', 'reference' => 'required|string|max:100', 'due_on' => 'required|date_format:Y-m-d|after_or_equal:date', 'amount' => $money, 'receipt_items' => 'present|array|max:100', 'receipt_items.*' => 'integer|distinct', 'material_lots' => 'present|array|max:100', 'material_lots.*' => 'integer|distinct'],
            'payments','refunds' => [...$base, 'invoice_id' => 'required|integer', 'amount' => [...$money, 'numeric', 'gt:0'], 'funding_account_id' => 'required|integer'],
            'payroll' => [...$base, 'period_from' => 'required|date_format:Y-m-d', 'period_to' => 'required|date_format:Y-m-d|after_or_equal:period_from|before_or_equal:date', 'lines' => 'required|array|min:1|max:200', 'lines.*.employee_id' => 'required|integer|distinct', 'lines.*.work_entry_id' => 'nullable|integer|distinct', 'lines.*.work_entry_ids' => 'nullable|array|min:1|max:500', 'lines.*.work_entry_ids.*' => 'integer|distinct', 'lines.*.deductions' => $money, 'lines.*.deduction_note' => 'nullable|string|max:1000']
        };
        $d = $this->normalizeIds($r->validate($rules));
        $result = $ops->execute('controls:'.$resource, $d, function () use ($resource, $d, $ops, $r) {
            $w = $d['warehouse_id'];
            $ops->warehouse($w);
            if ($resource === 'material-counts') {
                $lot = $ops->row('material_lots', $d['lot_id']);
                $ops->fail($lot->warehouse_id !== $w || $d['date'] < $lot->date, 'lot_id', 'Select a material lot in this warehouse and a date after receiving.');
                $b = Operations::materialBalance($lot->id);
                $ops->fail(bccomp((string) $d['quantity'], (string) $b->quantity, 3) > 0, 'quantity', 'Count or loss quantity cannot exceed physical stock. Record separately valued receipts for positive variances.');
                $id = $ops->insert('material_adjustments', [...collect($d)->except('idempotency_key')->all(), 'created_by' => $r->user()->id, 'value_aed' => $b->value_aed, 'last_movement_id' => DB::table('material_movements')->where('lot_id', $lot->id)->max('id') ?? 0]);
                Audit::record('material_count_requested', 'material_adjustments', $id);

                return ['id' => $id];
            }
            if ($resource === 'adjustments') {
                $b = $ops->row('inventory_batches', $d['batch_id']);
                $ops->fail($b->warehouse_id !== $w, 'batch_id', 'Batch belongs to another warehouse.');
                $ops->fail($d['date'] < substr($b->received_at, 0, 10), 'date', 'Count cannot precede receiving.');
                $ops->fail($d['kind'] === 'supplier_return' && (! $b->supplier_id || ! $b->receipt_item_id || $b->status !== 'raw'), 'batch_id', 'Supplier returns require an original raw receiving lot.');
                $balance = Operations::balance($b->id);
                $ops->fail(($d['pieces'] === 0) !== (bccomp((string) $d['weight_kg'], '0', 3) === 0), 'pieces', 'Pieces and weight must both be zero or both positive.');
                $ops->fail($d['kind'] !== 'count' && $d['pieces'] === 0, 'pieces', 'A write-off or return must remove positive stock.');
                $ops->fail($d['kind'] === 'count' && ($d['pieces'] > $balance->pieces || bccomp((string) $d['weight_kg'], (string) $balance->weight_kg, 3) > 0), 'pieces', 'Positive stock variances require a separately valued receipt. This count can only confirm or reduce stock.');
                $id = $ops->insert('stock_adjustments', ['warehouse_id' => $w, 'batch_id' => $b->id, 'date' => $d['date'], 'kind' => $d['kind'], 'pieces' => $d['pieces'], 'weight_kg' => $d['weight_kg'], 'value_aed' => $balance->value_aed, 'reason' => $d['reason'], 'created_by' => $r->user()->id, 'last_movement_id' => DB::table('stock_movements')->where('batch_id', $b->id)->max('id') ?? 0]);
                Audit::record('adjustment_requested', 'stock_adjustments', $id);

                return ['id' => $id];
            }
            if ($resource === 'invoices') {
                $ops->row('suppliers', $d['supplier_id']);
                $ops->fail(DB::table('supplier_invoices')->where('company_id', $r->user()->company_id)->where('supplier_id', $d['supplier_id'])->where('reference', $d['reference'])->exists(), 'reference', 'Supplier invoice reference already exists.');
                $matches = [];
                $total = '0.00';
                foreach ($d['receipt_items'] as $id) {
                    $item = DB::table('goods_receipt_items as i')->join('goods_receipts as g', 'g.id', '=', 'i.goods_receipt_id')->join('collection_items as c', 'c.id', '=', 'i.collection_item_id')->where('i.id', $id)->where('g.company_id', $r->user()->company_id)->select('i.*', 'g.warehouse_id', 'g.date', 'c.supplier_id')->first();
                    $ops->fail(! $item || $item->warehouse_id !== $w || $item->supplier_id !== $d['supplier_id'], 'receipt_items', 'Receipt must belong to this warehouse and supplier.');
                    $ops->fail($d['date'] < $item->date, 'date', 'Invoice cannot precede its receipt.');
                    $ops->fail(DB::table('supplier_invoice_matches')->where('receipt_item_id', $id)->exists(), 'receipt_items', 'Receipt is already matched.');
                    $returned = (string) DB::table('stock_adjustments as a')->join('inventory_batches as b', 'b.id', '=', 'a.batch_id')->where('b.receipt_item_id', $id)->where('a.status', 'approved')->sum('a.supplier_credit');
                    $cost = bcsub((string) $item->purchase_cost, $returned, 2);
                    $matches[] = ['receipt_item_id' => $id, 'amount' => $cost, 'preexisting_credit' => $returned];
                    $total = bcadd($total, $cost, 2);
                }
                foreach ($d['material_lots'] as $id) {
                    $lot = $ops->row('material_lots', $id);
                    $ops->fail($lot->warehouse_id !== $w || $lot->supplier_id !== $d['supplier_id'], 'material_lots', 'Material lot must belong to this supplier and warehouse.');
                    $ops->fail($d['date'] < $lot->date, 'date', 'Invoice cannot precede its receipt.');
                    $ops->fail(DB::table('supplier_invoice_matches')->where('material_lot_id', $id)->exists(), 'material_lots', 'Material lot is already matched.');
                    $accrued = DB::table('journal_entry_lines as l')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.journal_entry_id', $lot->journal_entry_id)->where('a.system_key', 'payable')->sum('l.credit');
                    $ops->fail(bccomp((string) $accrued, '0', 2) <= 0, 'material_lots', 'Only unpaid purchases accrued to supplier payables can be matched.');
                    $matches[] = ['material_lot_id' => $id, 'amount' => $accrued];
                    $total = bcadd($total, (string) $accrued, 2);
                }
                $ops->fail(! $matches || bccomp($total, $d['amount'], 2) !== 0, 'amount', 'Invoice amount must equal the unmatched receipt purchase cost exactly. Transport is excluded.');
                $id = $ops->insert('supplier_invoices', collect($d)->only(['warehouse_id', 'supplier_id', 'reference', 'date', 'due_on', 'amount'])->all());
                foreach ($matches as $m) {
                    DB::table('supplier_invoice_matches')->insert(['invoice_id' => $id, ...$m]);
                }
                Audit::record('invoice_matched', 'supplier_invoices', $id);

                return ['id' => $id];
            }
            if (in_array($resource, ['payments', 'refunds'])) {
                $invoice = $ops->row('supplier_invoices', $d['invoice_id']);
                $ops->fail($invoice->warehouse_id !== $w || $d['date'] < $invoice->date, 'invoice_id', 'Select an invoice in this warehouse and a valid settlement date.');
                $balance = $ops->supplierInvoiceBalance($invoice->id);
                $refund = $resource === 'refunds';
                $allowed = $refund ? bcsub('0', $balance['outstanding'], 2) : $balance['outstanding'];
                $ops->fail(bccomp($d['amount'], $allowed, 2) > 0, 'amount', $refund ? 'Refund exceeds supplier credit balance.' : 'Payment exceeds invoice outstanding.');
                $funding = $ops->funding($d['funding_account_id']);
                $payable = $ops->account('payable');
                $journal = $ops->journal($refund ? 'supplier_refund' : 'supplier_payment', $d['date'], 'Supplier '.($refund ? 'refund ' : 'payment ').$invoice->reference, $w, $ops->pair($refund ? $funding : $payable, $refund ? $payable : $funding, $d['amount']));
                $id = $ops->insert($refund ? 'supplier_refunds' : 'supplier_payments', [...collect($d)->except('idempotency_key')->all(), 'journal_entry_id' => $journal]);
                $remaining = $ops->supplierInvoiceBalance($invoice->id)['outstanding'];
                DB::table('supplier_invoices')->where('id', $invoice->id)->update(['status' => bccomp($remaining, '0', 2) === 0 ? 'paid' : (bccomp($remaining, '0', 2) < 0 ? 'credit_due' : 'part_paid'), 'updated_at' => now()]);

                Audit::record('supplier_paid', 'supplier_payments', $id);

                return ['id' => $id];
            }
            $ops->fail(DB::table('payroll_runs')->where('company_id', $r->user()->company_id)->where('warehouse_id', $w)->where('status', '!=', 'cancelled')->where('period_from', '<=', $d['period_to'])->where('period_to', '>=', $d['period_from'])->exists(), 'period_from', 'A payroll run already overlaps this warehouse period.');
            $id = $ops->insert('payroll_runs', [...collect($d)->only(['warehouse_id', 'date', 'period_from', 'period_to'])->all(), 'reference' => Numbering::next($r->user()->company_id, 'PAY')]);
            foreach ($d['lines'] as $line) {
                $employee = $ops->row('employees', $line['employee_id']);
                $ids = $line['work_entry_ids'] ?? (isset($line['work_entry_id']) ? [$line['work_entry_id']] : []);
                $ops->fail(! $ids || $employee->warehouse_id !== $w, 'lines', 'Choose accrued earnings for each employee.');
                $gross = '0.00';
                foreach ($ids as $workId) {
                    $work = $ops->row('work_entries', $workId);
                    $ops->fail(DB::table('simple_events')->where('kind', 'cancel')->where('source_type', 'work')->where('source_id', $workId)->exists(), 'work_ids', 'Cancelled earnings cannot be included in payroll.');
                    $ops->fail($work->warehouse_id !== $w || $work->employee_id !== $employee->id || $work->date < $d['period_from'] || $work->date > $d['period_to'], 'lines', 'Earnings must belong to this employee, warehouse and pay period.');
                    $ops->fail(DB::table('payroll_line_earnings')->where('work_entry_id', $workId)->where('active', true)->exists(), 'lines', 'These earnings already belong to a payroll run.');
                    $gross = bcadd($gross, (string) $work->amount, 2);
                }
                $ops->fail(bccomp($line['deductions'], $gross, 2) > 0 || (bccomp($line['deductions'], '0', 2) > 0 && empty($line['deduction_note'])), 'lines', 'Deductions require a reason and cannot exceed earnings.');
                $lineId = DB::table('payroll_lines')->insertGetId(['run_id' => $id, 'employee_id' => $employee->id, 'gross' => $gross, 'deductions' => $line['deductions'], 'net' => bcsub($gross, $line['deductions'], 2), 'deduction_note' => $line['deduction_note'] ?? null]);
                foreach ($ids as $workId) {
                    DB::table('payroll_line_earnings')->insert(['payroll_line_id' => $lineId, 'work_entry_id' => $workId]);
                }

            }
            Audit::record('payroll_prepared', 'payroll_runs', $id);

            return ['id' => $id];
        });

        return response()->json($result, 201);
    }

    public function approve(Request $r, string $resource, int $id)
    {
        $ops = $this->ops($r, $resource === 'payroll' ? 'hr.pay' : 'operations.approve');
        abort_unless(in_array($resource, ['adjustments', 'material-counts', 'payroll']), 404);
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d']);
        $result = $ops->execute('controls:'.$resource.':'.$id.':approve', $d, function () use ($ops, $resource, $id, $d, $r) {
            $row = $ops->row(match ($resource) {
                'payroll' => 'payroll_runs','material-counts' => 'material_adjustments',default => 'stock_adjustments'
            }, $id);
            $ops->warehouse($row->warehouse_id);
            $ops->fail($d['date'] < $row->date, 'date', 'Approval cannot precede the record date.');
            if ($resource === 'payroll') {
                $ops->fail($row->status !== 'draft', 'status', 'Payroll already posted.');
                foreach (DB::table('payroll_lines')->where('run_id', $id)->get() as $line) {
                    $balance = $ops->employeeBalance($line->employee_id, $row->warehouse_id);
                    $ops->fail(bccomp((string) $line->deductions, $balance['payable'], 2) > 0, 'deductions', 'Deductions exceed unpaid employee earnings.');
                    $j = $ops->journal('payroll_deduction_'.$line->id, $d['date'], 'Payroll deductions '.$row->reference, $row->warehouse_id, $ops->pair($ops->account('salaries_payable'), $ops->account('payroll_deductions'), (string) $line->deductions));
                    DB::table('payroll_lines')->where('id', $line->id)->update(['journal_entry_id' => $j]);
                }
                DB::table('payroll_runs')->where('id', $id)->update(['status' => 'posted', 'approved_by' => $r->user()->id, 'updated_at' => now()]);
                Audit::record('payroll_posted', 'payroll_runs', $id);

                return ['id' => $id];
            }
            $ops->fail($row->status !== 'pending', 'status', 'Adjustment already approved.');
            if ($resource === 'material-counts') {
                $lot = $ops->row('material_lots', $row->lot_id);
                $b = Operations::materialBalance($lot->id);
                $ops->fail((int) (DB::table('material_movements')->where('lot_id', $lot->id)->max('id') ?? 0) !== (int) $row->last_movement_id, 'stock', 'Material stock changed after this count request.');
                $qty = $row->kind === 'count' ? bcsub((string) $b->quantity, (string) $row->quantity, 3) : (string) $row->quantity;
                $value = bccomp($qty, '0', 3) === 0 ? '0.00' : (bccomp($qty, (string) $b->quantity, 3) === 0 ? (string) $b->value_aed : Decimal::ratio((string) $b->value_aed, $qty, $b->quantity));
                if (bccomp($qty, '0', 3) > 0) {
                    DB::table('material_movements')->insert(['company_id' => $row->company_id, 'lot_id' => $lot->id, 'quantity' => bcsub('0', $qty, 3), 'value_aed' => bcsub('0', $value, 2), 'reason' => $row->kind.': '.$row->reason, 'created_by' => $r->user()->id, 'created_at' => now()]);
                }
                $j = $ops->journal('material_adjustment', $d['date'], 'Material '.$row->kind.': '.$row->reason, $row->warehouse_id, $ops->pair($ops->account('abnormal_loss'), $ops->account('materials'), $value));
                DB::table('material_adjustments')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $r->user()->id, 'journal_entry_id' => $j, 'value_aed' => $value, 'updated_at' => now()]);
                Audit::record('material_adjustment_approved', 'material_adjustments', $id);

                return ['id' => $id];
            }

            $b = $ops->row('inventory_batches', $row->batch_id);
            $balance = Operations::balance($b->id);
            // Snapshot value protects against cost or quantity changes between request and approval.
            $ops->fail((int) (DB::table('stock_movements')->where('batch_id', $b->id)->max('id') ?? 0) !== (int) $row->last_movement_id, 'stock', 'Stock changed after the request. Create a new count.');
            $pieces = $row->kind === 'count' ? (int) $balance->pieces - $row->pieces : $row->pieces;
            $kg = $row->kind === 'count' ? bcsub((string) $balance->weight_kg, (string) $row->weight_kg, 3) : (string) $row->weight_kg;
            $value = '0.00';
            if ($pieces === 0 && bccomp($kg, '0', 3) > 0) {
                $reserved = (string) DB::table('stock_reservations')->where('batch_id', $b->id)->where('active', true)->sum('weight_kg');
                $ops->fail(bccomp($kg, bcsub((string) $balance->weight_kg, $reserved, 3), 3) > 0, 'stock', 'Count would reduce weight reserved for shipments.');
                $ops->movement($b->id, 0, bcsub('0', $kg, 3), '0.00', 'count_reweigh', 'adjustment-'.$id);
            } elseif ($pieces || bccomp($kg, '0', 3) !== 0) {
                $value = $ops->take($b->id, $pieces, $kg, $row->kind, 'adjustment-'.$id);
            }
            if ($row->kind === 'supplier_return') {
                abort_unless($r->user()->canDo('finance.post'), 403);
                $item = DB::table('goods_receipt_items')->find($b->receipt_item_id);
                $credit = Decimal::ratio((string) $item->purchase_cost, $pieces, $item->accepted_pieces);
                DB::table('stock_adjustments')->where('id', $id)->update(['supplier_credit' => $credit]);
                $ops->fail(bccomp($credit, $value, 2) > 0, 'stock', 'Return purchase credit exceeds remaining stock cost.');
                $lines = [['account_id' => $ops->account('payable'), 'debit' => $credit, 'credit' => '0'], ['account_id' => $ops->account('abnormal_loss'), 'debit' => bcsub($value, $credit, 2), 'credit' => '0'], ['account_id' => $ops->account('raw_inventory'), 'debit' => '0', 'credit' => $value]];

            } else {
                $lines = $ops->pair($ops->account('abnormal_loss'), $ops->account($b->status === 'raw' ? 'raw_inventory' : 'finished_inventory'), $value);
            }
            $j = $ops->journal('stock_adjustment', $d['date'], 'Stock '.$row->kind.': '.$row->reason, $row->warehouse_id, $lines);
            DB::table('stock_adjustments')->where('id', $id)->update(['status' => 'approved', 'approved_by' => $r->user()->id, 'journal_entry_id' => $j, 'value_aed' => $value, 'updated_at' => now()]);
            Audit::record('stock_adjustment_approved', 'stock_adjustments', $id);

            return ['id' => $id];
        });

        return response()->json($result);
    }

    public function cancelPayroll(Request $r, int $id)
    {
        $ops = $this->ops($r, 'hr.pay');
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'reason' => 'required|string|min:10|max:2000']);

        return response()->json($ops->execute('payroll:'.$id.':cancel', $d, function () use ($ops, $id, $d) {
            $run = $ops->row('payroll_runs', $id);
            $ops->warehouse($run->warehouse_id);
            $ops->fail($run->status !== 'draft', 'status', 'Only an unposted payroll draft can be cancelled.');
            $ops->fail($d['date'] < $run->date, 'date', 'Cancellation cannot precede preparation.');
            DB::table('payroll_line_earnings')->whereIn('payroll_line_id', DB::table('payroll_lines')->where('run_id', $id)->select('id'))->update(['active' => false]);
            DB::table('payroll_runs')->where('id', $id)->update(['status' => 'cancelled', 'updated_at' => now()]);
            Audit::record('payroll_cancelled', 'payroll_runs', $id, ['reason' => $d['reason']]);

            return ['id' => $id];
        }));
    }

    public function earnings(Request $r)
    {
        $this->ops($r, 'hr.view');

        return response()->json(['data' => DB::table('work_entries')->whereNotIn('id', DB::table('simple_events')->where('kind', 'cancel')->where('source_type', 'work')->select('source_id'))->where('company_id', $r->user()->company_id)->whereIn('warehouse_id', $r->user()->warehouseIds())->whereNotIn('id', DB::table('payroll_line_earnings')->where('active', true)->select('work_entry_id'))->orderByDesc('date')->limit(2000)->get()]);
    }

    public function options(Request $r)
    {
        $this->ops($r, 'finance.view');
        $c = $r->user()->company_id;
        $ids = $r->user()->warehouseIds();
        $receipts = DB::table('goods_receipt_items as i')->join('goods_receipts as g', 'g.id', '=', 'i.goods_receipt_id')->join('collection_items as c', 'c.id', '=', 'i.collection_item_id')->where('g.company_id', $c)->whereIn('g.warehouse_id', $ids)->whereNotIn('i.id', DB::table('supplier_invoice_matches')->whereNotNull('receipt_item_id')->select('receipt_item_id'))->select('i.id', 'g.reference', 'g.warehouse_id', 'c.supplier_id', 'i.purchase_cost')->get();

        foreach ($receipts as $receipt) {
            $credits = (string) DB::table('stock_adjustments as a')->join('inventory_batches as b', 'b.id', '=', 'a.batch_id')->where('b.receipt_item_id', $receipt->id)->where('a.status', 'approved')->sum('a.supplier_credit');
            $receipt->purchase_cost = bcsub((string) $receipt->purchase_cost, $credits, 2);
        }
        $lots = DB::table('material_lots as l')->join('journal_entry_lines as j', 'j.journal_entry_id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'j.account_id')->where('l.company_id', $c)->whereIn('l.warehouse_id', $ids)->where('a.system_key', 'payable')->where('j.credit', '>', 0)->whereNotIn('l.id', DB::table('supplier_invoice_matches')->whereNotNull('material_lot_id')->select('material_lot_id'))->select('l.id', 'l.reference', 'l.warehouse_id', 'l.supplier_id', 'j.credit as purchase_cost')->get();

        $invoices = DB::table('supplier_invoices')->where('company_id', $c)->whereIn('warehouse_id', $ids)->orderByDesc('id')->get();
        $ops = new Operations($r->user());
        foreach ($invoices as $invoice) {
            $invoice->outstanding = $ops->supplierInvoiceBalance($invoice->id)['outstanding'];
        }

        return response()->json(['receipts' => $receipts, 'material_lots' => $lots, 'invoices' => $invoices]);
    }
}
