<?php

namespace App\Http\Controllers\Concerns;

use App\Actions\Files\ListRecordFilesAction;
use App\Services\Audit;
use App\Services\Decimal;
use App\Services\DocumentExport;
use App\Services\InvoicePdf;
use App\Services\Numbering;
use App\Services\Operations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

trait DailyAccounts
{
    private function dates(Request $r): void
    {
        $r->validate(['from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from']);
    }

    private function inDates($query, Request $r, string $column = 'date')
    {
        return $query->when($r->filled('from'), fn ($q) => $q->where($column, '>=', $r->input('from')))->when($r->filled('to'), fn ($q) => $q->where($column, '<=', $r->input('to')));
    }

    private function event(Request $r, string $kind, string $type, int $id, int $w, array $d, array $payload, ?int $journal = null): int
    {
        $event = (new Operations($r->user()))->insert('simple_events', ['kind' => $kind, 'source_type' => $type, 'source_id' => $id, 'warehouse_id' => $w, 'date' => $d['date'], 'reason' => $d['reason'], 'payload' => json_encode($payload), 'journal_entry_id' => $journal, 'created_by' => $r->user()->id]);
        Audit::record($kind, $type, $id, ['event_id' => $event, 'reason' => $d['reason']]);

        return $event;
    }

    private function cancelled(string $type, int $id): bool
    {
        return DB::table('simple_events')->where('source_type', $type)->where('source_id', $id)->where('kind', 'cancel')->exists();
    }

    private function deliveryMoney(object $delivery): array
    {
        $events = DB::table('simple_events')->where('source_type', 'delivery')->where('source_id', $delivery->id)->get();
        $credit = '0.00';
        $refund = '0.00';
        foreach ($events as $e) {
            $p = json_decode($e->payload, true);
            $credit = bcadd($credit, $p['credit'] ?? '0', 2);
            $refund = bcadd($refund, $p['refund'] ?? '0', 2);
        }
        $paid = Decimal::money((string) DB::table('simple_delivery_receipts')->where('delivery_id', $delivery->id)->whereNotIn('id', DB::table('simple_events')->where('source_type', 'receipt')->where('kind', 'cancel')->select('source_id'))->sum('amount'));
        $netSale = bcsub((string) $delivery->sale_amount, $credit, 2);
        $netPaid = bcsub($paid, $refund, 2);

        return ['credit' => $credit, 'refund' => $refund, 'paid' => $netPaid, 'net_sale' => $netSale, 'due' => bcsub($netSale, $netPaid, 2)];
    }

    public function purchases(Request $r)
    {
        $ops = $this->ops($r, 'finance.view');
        $this->dates($r);
        $q = DB::table('simple_purchases as p')
            ->join('material_lots as l', 'l.id', '=', 'p.lot_id')
            ->join('material_items as i', 'i.id', '=', 'l.material_id')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'l.supplier_id')
            ->leftJoin('accounts as fa', 'fa.id', '=', 'p.funding_account_id')
            ->where('p.company_id', $r->user()->company_id)
            ->whereIn('p.warehouse_id', $this->warehouses($r))
            ->select('p.*', 'l.date', 'l.reference', 'l.supplier_id', 's.name as supplier', 'i.name', 'i.unit', 'w.name as warehouse', 'fa.name as funding_account');
        $rawRows = $this->inDates($q, $r, 'l.date')->orderByDesc('l.date')->orderByDesc('p.id')->get();
        $lotIds = $rawRows->pluck('lot_id')->all();
        $qtyMap = $lotIds ? DB::table('material_movements')->whereIn('lot_id', $lotIds)->where('reason', 'purchase')->selectRaw('lot_id, COALESCE(SUM(quantity),0) as quantity')->groupBy('lot_id')->get()->keyBy('lot_id') : collect();
        $purchaseIds = $rawRows->pluck('id')->all();
        $cancelledIds = $purchaseIds ? DB::table('simple_events')->where('source_type', 'purchase')->where('kind', 'cancel')->whereIn('source_id', $purchaseIds)->pluck('source_id')->all() : [];
        $cancelledLookup = array_flip($cancelledIds);

        $invoiceIds = $rawRows->pluck('supplier_invoice_id')->filter()->unique()->values()->all();
        $cancelledPayIds = DB::table('simple_events')->where('source_type', 'supplier-payment')->where('kind', 'cancel')->select('source_id');
        $invoicePayAccounts = $invoiceIds ? DB::table('supplier_payments as sp')
            ->join('accounts as a', 'a.id', '=', 'sp.funding_account_id')
            ->whereIn('sp.invoice_id', $invoiceIds)
            ->whereNotIn('sp.id', $cancelledPayIds)
            ->orderByDesc('sp.id')
            ->select('sp.invoice_id', 'a.name as account')
            ->get()
            ->groupBy('invoice_id') : collect();

        $groups = [];
        foreach ($rawRows as $p) {
            $groupKey = $p->pickup_reference ? 'pkp:'.$p->pickup_reference : 'lot:'.$p->id;
            $qty = bcadd((string) ($qtyMap->get($p->lot_id)?->quantity ?? '0'), '0', 3);
            $unitPrice = $p->unit_price !== null ? Decimal::money((string) $p->unit_price) : (bccomp($qty, '0', 3) > 0 ? bcdiv((string) $p->amount, $qty, 2) : '0.00');
            $isCancelled = isset($cancelledLookup[$p->id]);
            $itemEntry = [
                'id' => $p->id,
                'lot_id' => $p->lot_id,
                'reference' => $p->reference,
                'name' => $p->name,
                'unit' => $p->unit,
                'quantity' => $qty,
                'unit_price' => $unitPrice,
                'amount' => Decimal::money((string) $p->amount),
                'note' => $p->line_note,
                'cancelled' => $isCancelled,
            ];
            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'row' => $p,
                    'items' => [$itemEntry],
                    'all_cancelled' => $isCancelled,
                ];
            } else {
                $groups[$groupKey]['items'][] = $itemEntry;
                $groups[$groupKey]['all_cancelled'] = $groups[$groupKey]['all_cancelled'] && $isCancelled;
                if ($p->id < $groups[$groupKey]['row']->id) {
                    $groups[$groupKey]['row'] = $p;
                }
            }
        }

        $result = [];
        foreach ($groups as $g) {
            $p = clone $g['row'];
            $items = array_reverse($g['items']);
            $p->items = $items;
            $p->is_pickup = (bool) $p->pickup_reference;
            $p->reference = $p->pickup_reference ?: $p->reference;
            $p->cancelled = $g['all_cancelled'];
            $p->amount = Decimal::sum(array_column($items, 'amount'));
            $units = array_values(array_unique(array_column($items, 'unit')));
            $sameUnit = count($units) === 1;
            $p->unit = $sameUnit ? $units[0] : 'item';
            $totalQty = $sameUnit ? Decimal::sum(array_column($items, 'quantity'), 3) : (string) count($items);
            $p->quantity = $totalQty;
            $p->unit_price = count($items) === 1
                ? $items[0]['unit_price']
                : ($sameUnit && bccomp($totalQty, '0', 3) > 0 ? bcdiv($p->amount, $totalQty, 2) : '0.00');
            if (count($items) > 1) {
                $byCat = [];
                foreach ($items as $it) {
                    $byCat[$it['name']] = bcadd($byCat[$it['name']] ?? '0', $it['quantity'], 3);
                }
                $parts = [];
                foreach ($byCat as $catName => $catQty) {
                    $cleanQty = rtrim(rtrim($catQty, '0'), '.') ?: '0';
                    $parts[] = $catName.' ('.$cleanQty.')';
                }
                $p->name = implode(', ', $parts);
            }
            $p->amount_due = '0.00';
            if ($p->supplier_invoice_id && ! $p->cancelled) {
                $b = $ops->supplierInvoiceBalance($p->supplier_invoice_id);
                $p->amount_due = $b['outstanding'];
            }
            $p->paid_amount = $p->cancelled ? '0.00' : bcsub($p->amount, $p->amount_due, 2);
            $invAccounts = $p->supplier_invoice_id ? $invoicePayAccounts->get($p->supplier_invoice_id) : null;
            $p->payment_account = $p->funding_account ?: ($invAccounts ? $invAccounts->pluck('account')->unique()->implode(', ') : null);
            $result[] = $p;
        }
        usort($result, fn ($a, $b) => strcmp((string) $b->date, (string) $a->date) ?: ($b->id <=> $a->id));
        $purchaseFileCounts = ListRecordFilesAction::countsFor($r->user()->company_id, 'purchase', array_map(fn ($p) => $p->id, $result));
        foreach ($result as $p) {
            $p->files_count = $purchaseFileCounts[$p->id] ?? 0;
        }

        return response()->json(['data' => $result]);
    }

    public function settlePurchase(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.post');
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'amount' => $this->money(true), 'funding_account_id' => 'required|integer']);

        return response()->json($ops->execute('simple:purchase-payment:'.$id, $d, function () use ($ops, $id, $d) {
            $p = $ops->row('simple_purchases', $id);
            $ops->warehouse($p->warehouse_id);
            $ops->fail($this->cancelled('purchase', $id) || ! $p->supplier_invoice_id, 'purchase', 'This purchase is cancelled or already paid.');
            $invoice = $ops->row('supplier_invoices', $p->supplier_invoice_id);
            $ops->fail($d['date'] < $invoice->date, 'date', 'Payment cannot precede purchase.');
            $b = $ops->supplierInvoiceBalance($invoice->id);
            $due = $b['outstanding'];
            $ops->fail(bccomp($d['amount'], $due, 2) > 0, 'amount', 'Payment exceeds the amount due.');
            $j = $ops->journal('supplier_payment', $d['date'], 'Payment for '.$invoice->reference, $p->warehouse_id, $ops->pair($ops->account('payable'), $ops->funding($d['funding_account_id']), $d['amount']));
            $payment = $ops->insert('supplier_payments', ['warehouse_id' => $p->warehouse_id, 'invoice_id' => $invoice->id, 'date' => $d['date'], 'amount' => $d['amount'], 'funding_account_id' => $d['funding_account_id'], 'journal_entry_id' => $j]);
            Audit::record('supplier_paid', 'supplier_payments', $payment);

            return ['id' => $payment];
        }), 201);
    }

    public function settleExpense(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.post');
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'amount' => $this->money(true), 'funding_account_id' => 'required|integer', 'paid_by_name' => 'nullable|string|max:120']);

        return response()->json($ops->execute('simple:expense-payment:'.$id, $d, function () use ($ops, $r, $id, $d) {
            $e = $ops->row('operation_costs', $id);
            $ops->warehouse($e->warehouse_id);
            $ops->fail($this->cancelled('expense', $id), 'expense', 'This expense is cancelled.');
            $ops->fail($e->employee_id || $e->trip_id || $e->processing_id || $e->container_id || $e->bill_id, 'expense', 'Only standalone warehouse expenses can be settled here.');
            $payableId = $ops->account('payable');
            $isPayableCredit = $e->journal_entry_id && DB::table('journal_entry_lines')
                ->where('journal_entry_id', $e->journal_entry_id)
                ->where('account_id', $payableId)
                ->where('credit', '>', 0)
                ->exists();
            $ops->fail(! $isPayableCredit, 'expense', 'This expense was not recorded on credit.');
            $ops->fail($d['date'] < $e->date, 'date', 'Payment cannot precede the expense date.');
            $cancelledPayIds = DB::table('simple_events')
                ->where('company_id', $r->user()->company_id)
                ->where('source_type', 'expense-payment')
                ->where('kind', 'cancel')
                ->select('source_id');
            $payments = DB::table('simple_events')
                ->where('company_id', $r->user()->company_id)
                ->where('source_type', 'expense')
                ->where('kind', 'expense-payment')
                ->where('source_id', $id)
                ->whereNotIn('id', $cancelledPayIds)
                ->get();
            $paid = '0.00';
            foreach ($payments as $ev) {
                $payload = json_decode($ev->payload, true) ?: [];
                $paid = bcadd($paid, Decimal::money((string) ($payload['amount'] ?? '0')), 2);
            }
            $due = bcsub(Decimal::money((string) $e->amount), $paid, 2);
            $ops->fail(bccomp($due, '0', 2) <= 0, 'expense', 'This expense is already paid.');
            $ops->fail(bccomp($d['amount'], $due, 2) > 0, 'amount', 'Payment exceeds the amount due.');
            $fundingId = $ops->funding((int) $d['funding_account_id']);
            $accountName = DB::table('accounts')->where('id', $fundingId)->value('name');
            $j = $ops->journal('expense_payment', $d['date'], 'Payment for '.$e->reference, $e->warehouse_id, $ops->pair($payableId, $fundingId, $d['amount']));
            $paidByName = isset($d['paid_by_name']) && trim((string) $d['paid_by_name']) !== ''
                ? trim((string) $d['paid_by_name'])
                : null;
            $eventId = $ops->insert('simple_events', [
                'kind' => 'expense-payment',
                'source_type' => 'expense',
                'source_id' => $id,
                'warehouse_id' => $e->warehouse_id,
                'date' => $d['date'],
                'reason' => 'Expense payment for '.$e->reference,
                'payload' => json_encode(['amount' => Decimal::money((string) $d['amount']), 'funding_account_id' => $fundingId, 'account' => $accountName, 'paid_by_name' => $paidByName]),
                'journal_entry_id' => $j,
                'created_by' => $r->user()->id,
            ]);
            Audit::record('expense_paid', 'operation_costs', $id, ['event_id' => $eventId, 'amount' => Decimal::money((string) $d['amount'])]);

            return ['id' => $eventId];
        }), 201);
    }

    public function returnDelivery(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.reverse');
        abort_unless($r->user()->canDo('operations.manage'), 403);
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'reason' => 'required|string|min:5|max:2000', 'quantity' => 'nullable|numeric|gt:0|max:99999999|decimal:0,3', 'funding_account_id' => 'nullable|integer', 'cancel' => 'sometimes|boolean']);

        return response()->json($ops->execute('simple:return:'.$id, $d, function () use ($r, $ops, $d, $id) {
            $delivery = $ops->row('simple_deliveries', $id);
            $ops->warehouse($delivery->warehouse_id);
            $ops->fail($this->cancelled('delivery', $id), 'delivery', 'Delivery is already cancelled.');
            $ops->fail($d['date'] < $delivery->date || $d['date'] < (DB::table('simple_delivery_receipts')->where('delivery_id', $id)->max('date') ?? $delivery->date) || $d['date'] < (DB::table('simple_events')->where('source_type', 'delivery')->where('source_id', $id)->max('date') ?? $delivery->date), 'date', 'Correction cannot precede this delivery or its payments/returns.');
            $lines = DB::table('simple_delivery_lines')->where('delivery_id', $id)->orderBy('id')->get();
            $total = Decimal::sum($lines->pluck('quantity')->all(), 3);
            $remaining = '0.000';
            $returned = '0.000';
            foreach ($lines as $l) {
                $l->returned = bcadd((string) DB::table('simple_return_lines')->where('delivery_line_id', $l->id)->sum('quantity'), '0', 3);
                $remaining = bcadd($remaining, bcsub($l->quantity, $l->returned, 3), 3);
                $returned = bcadd($returned, $l->returned, 3);
            }
            $quantity = ($d['cancel'] ?? false) ? $remaining : ($d['quantity'] ?? '0');
            $ops->fail(bccomp($quantity, '0', 3) <= 0 || bccomp($quantity, $remaining, 3) > 0, 'quantity', 'Return exceeds the remaining delivered quantity.');
            $money = $this->deliveryMoney($delivery);
            $all = bccomp($quantity, $remaining, 3) === 0;
            $credit = $all ? bcsub($delivery->sale_amount, $money['credit'], 2) : Decimal::ratio($delivery->sale_amount, $quantity, $total);
            $refund = bccomp($credit, $money['due'], 2) > 0 ? bcsub($credit, $money['due'], 2) : '0.00';
            $ar = bcsub($credit, $refund, 2);
            $journalLines = [];
            if (bccomp($credit, '0', 2) > 0) {
                $journalLines[] = ['account_id' => $ops->account('sales'), 'debit' => $credit, 'credit' => '0'];
                if (bccomp($ar, '0', 2) > 0) {
                    $journalLines[] = ['account_id' => $ops->account('receivable'), 'debit' => '0', 'credit' => $ar];
                }if (bccomp($refund, '0', 2) > 0) {
                    $ops->fail(empty($d['funding_account_id']), 'funding_account_id', 'Select the cash/bank account used to refund the customer.');
                    $journalLines[] = ['account_id' => $ops->funding($d['funding_account_id']), 'debit' => '0', 'credit' => $refund];
                }
            }
            $left = $quantity;
            $returnLines = [];
            $cost = '0.00';
            foreach ($lines as $l) {
                $available = bcsub($l->quantity, $l->returned, 3);
                if (bccomp($left, '0', 3) <= 0 || bccomp($available, '0', 3) <= 0) {
                    continue;
                }
                $take = bccomp($left, $available, 3) >= 0 ? $available : $left;
                $priorCost = Decimal::money((string) DB::table('simple_return_lines')->where('delivery_line_id', $l->id)->sum('cost'));
                $value = bccomp($take, $available, 3) === 0 ? bcsub($l->cost, $priorCost, 2) : Decimal::ratio($l->cost, $take, $l->quantity);
                $kg = null;
                if ($l->lot_id) {
                    $lot = $ops->row('material_lots', $l->lot_id);
                    $item = $ops->row('material_items', $lot->material_id);
                    $ops->fail($item->unit === 'piece' && bccomp($take, bcadd($take, '0', 0), 3) !== 0, 'quantity', 'Return whole pieces.');
                    $this->materialMove($r, $lot->id, $take, $value, 'customer_return');
                    $asset = $ops->account('materials');
                } else {
                    $ops->fail(bccomp($take, bcadd($take, '0', 0), 3) !== 0, 'quantity', 'Return whole pieces.');
                    $batch = $ops->row('inventory_batches', $l->batch_id);
                    $ops->fail(! in_array($batch->status, ['raw', 'preserved']), 'delivery', 'This batch is in processing; complete the warehouse workflow first.');
                    $priorKg = (string) DB::table('simple_return_lines')->where('delivery_line_id', $l->id)->sum('weight_kg');
                    $kg = bccomp($take, $available, 3) === 0 ? bcsub($l->weight_kg, $priorKg, 3) : bcdiv(bcmul($l->weight_kg, $take, 9), $l->quantity, 3);
                    $ops->movement($batch->id, (int) $take, $kg, $value, 'customer_return', 'return-'.$l->id);
                    $asset = $ops->account($batch->status === 'raw' ? 'raw_inventory' : 'finished_inventory');
                }
                $journalLines[] = ['account_id' => $asset, 'debit' => $value, 'credit' => '0'];
                $cost = bcadd($cost, $value, 2);
                $returnLines[] = ['delivery_line_id' => $l->id, 'quantity' => $take, 'weight_kg' => $kg, 'cost' => $value];
                $left = bcsub($left, $take, 3);
            }
            $journalLines[] = ['account_id' => $ops->account('cogs'), 'debit' => '0', 'credit' => $cost];
            $j = $ops->journal('delivery_return', $d['date'], 'Return for '.$delivery->reference, $delivery->warehouse_id, $journalLines);
            $event = $this->event($r, ($d['cancel'] ?? false) ? 'cancel' : 'return', 'delivery', $id, $delivery->warehouse_id, $d, ['quantity' => $quantity, 'credit' => $credit, 'refund' => $refund, 'cost' => $cost], $j);
            foreach ($returnLines as $line) {
                DB::table('simple_return_lines')->insert(['event_id' => $event, ...$line]);
            }

            return ['id' => $event];
        }), 201);
    }

    private function materialMove(Request $r, int $lot, string $quantity, string $value, string $reason): void
    {
        DB::table('material_movements')->insert(['company_id' => $r->user()->company_id, 'lot_id' => $lot, 'quantity' => $quantity, 'value_aed' => $value, 'reason' => $reason, 'created_by' => $r->user()->id, 'created_at' => now()]);
    }

    public function cancelRecord(Request $r, string $type, int $id)
    {
        $ops = $this->ops($r, 'finance.reverse');
        abort_unless(in_array($type, ['purchase', 'expense', 'expense-payment', 'work', 'employee-payment', 'receipt', 'supplier-payment']), 404);
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'reason' => 'required|string|min:5|max:2000']);

        return response()->json($ops->execute('simple:cancel:'.$type.':'.$id, $d, function () use ($ops, $r, $type, $id, $d) {
            $table = match ($type) {
                'purchase' => 'simple_purchases',
                'expense' => 'operation_costs',
                'expense-payment' => 'simple_events',
                'work' => 'work_entries',
                'employee-payment' => 'employee_payments',
                'receipt' => 'simple_delivery_receipts',
                'supplier-payment' => 'supplier_payments',
            };
            $source = $ops->row($table, $id);
            if ($type === 'expense-payment') {
                abort_unless($source->kind === 'expense-payment' && $source->source_type === 'expense', 404);
            }
            $ops->warehouse($source->warehouse_id);
            $ops->fail($this->cancelled($type, $id), 'record', 'This record is already cancelled.');
            $j = $source->journal_entry_id ?? null;
            $date = $source->date ?? null;
            $sourceAmount = $type === 'expense-payment'
                ? Decimal::money((string) ((json_decode($source->payload ?? '{}', true)['amount'] ?? null) ?? '0'))
                : ($source->amount ?? '0');
            if ($type === 'purchase') {
                abort_unless($r->user()->canDo('operations.manage'), 403);
                $siblings = $source->pickup_reference
                    ? DB::table('simple_purchases')->where('company_id', $r->user()->company_id)->where('pickup_reference', $source->pickup_reference)->orderBy('id')->get()
                    : collect([$source]);
                $ops->fail($siblings->contains(fn ($sp) => $this->cancelled('purchase', $sp->id)), 'record', 'This purchase is already cancelled.');
                $lots = DB::table('material_lots')->whereIn('id', $siblings->pluck('lot_id')->all())->get();
                $date = $lots->max('date') ?? $date;
                $ops->fail($d['date'] < $date, 'date', 'Correction cannot precede the original record.');
                foreach ($lots as $lot) {
                    $ops->fail(DB::table('material_movements')->where('lot_id', $lot->id)->count() !== 1, 'purchase', 'Stock has moved. Return the stock or reverse dependent actions before cancelling this purchase.');
                }
                $invoiceIds = $siblings->pluck('supplier_invoice_id')->filter()->unique()->values()->all();
                foreach ($invoiceIds as $invId) {
                    $ops->fail(DB::table('supplier_payments')->whereNotIn('id', DB::table('simple_events')->where('source_type', 'supplier-payment')->where('kind', 'cancel')->select('source_id'))->where('invoice_id', $invId)->exists() || DB::table('supplier_refunds')->where('invoice_id', $invId)->exists(), 'purchase', 'Supplier settlement exists; this purchase cannot be cancelled.');
                }
                foreach ($lots as $lot) {
                    $b = Operations::materialBalance($lot->id);
                    $this->materialMove($r, $lot->id, bcsub('0', $b->quantity, 3), bcsub('0', $b->value_aed, 2), 'purchase_cancel');
                }
                $journalIds = $lots->pluck('journal_entry_id')->filter()->unique()->values()->all();
                $firstReverse = null;
                foreach ($journalIds as $jIdx => $jId) {
                    $ops->fail(DB::table('journal_entries')->where('reverses_id', $jId)->exists(), 'record', 'The original journal is already reversed.');
                    $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $jId)->get()->map(fn ($l) => ['account_id' => $l->account_id, 'warehouse_id' => $l->warehouse_id, 'debit' => (string) $l->credit, 'credit' => (string) $l->debit])->all();
                    $rev = $ops->journal('correction_'.$type.($jIdx > 0 ? '_'.$jIdx : ''), $d['date'], 'Correction: '.$d['reason'], $source->warehouse_id, $lines);
                    $firstReverse ??= $rev;
                }
                $firstEvent = null;
                foreach ($siblings as $sp) {
                    $ev = $this->event($r, 'cancel', 'purchase', $sp->id, $sp->warehouse_id, $d, ['original_journal_id' => $lots->firstWhere('id', $sp->lot_id)?->journal_entry_id, 'amount' => $sp->amount ?? '0'], $firstReverse);
                    $firstEvent ??= $ev;
                }

                return ['id' => $firstEvent];
            }
            if ($type === 'expense') {
                $ops->fail($source->employee_id || $source->trip_id || $source->processing_id || $source->container_id || $source->bill_id, 'expense', 'Use the original workflow to correct allocated costs or payroll.');
                $hasActivePayments = DB::table('simple_events')
                    ->where('company_id', $r->user()->company_id)
                    ->where('source_type', 'expense')
                    ->where('kind', 'expense-payment')
                    ->where('source_id', $id)
                    ->whereNotIn('id', DB::table('simple_events')->where('company_id', $r->user()->company_id)->where('source_type', 'expense-payment')->where('kind', 'cancel')->select('source_id'))
                    ->exists();
                $ops->fail($hasActivePayments, 'expense', 'Cancel the expense payment(s) first before cancelling this expense.');
            }
            if (in_array($type, ['work', 'employee-payment'])) {
                abort_unless($r->user()->canDo('hr.pay'), 403);
                if ($type === 'work') {
                    $ops->fail(DB::table('payroll_line_earnings')->where('work_entry_id', $source->id)->where('active', true)->exists(), 'salary', 'This earning belongs to a payroll run. Cancel that payroll run before correcting the earning.');
                    $cost = $ops->row('operation_costs', $source->cost_id);
                    $ops->fail($cost->trip_id || $cost->processing_id || $cost->container_id, 'salary', 'Use the original workflow for allocated labour.');
                    $j = $cost->journal_entry_id;
                    $balance = $ops->employeeBalance($source->employee_id, $source->warehouse_id);
                    $ops->fail(bccomp($source->amount, $balance['payable'], 2) > 0, 'salary', 'Cancel the associated salary payments first.');
                } elseif ($source->kind === 'advance') {
                    $balance = $ops->employeeBalance($source->employee_id, $source->warehouse_id);
                    $ops->fail(bccomp($source->amount, $balance['advances'], 2) > 0, 'salary', 'This advance has been recovered; reverse its recovery first.');
                }
            }
            if ($type === 'supplier-payment') {
                $ops->fail(! DB::table('simple_purchases')->where('supplier_invoice_id', $source->invoice_id)->exists(), 'payment', 'Use supplier controls for this legacy invoice.');
                $ops->fail(DB::table('supplier_refunds')->where('invoice_id', $source->invoice_id)->exists(), 'payment', 'Supplier refunds exist; reconcile the invoice before cancelling this payment.');
            }
            if ($type === 'receipt') {
                $delivery = $ops->row('simple_deliveries', $source->delivery_id);
                $ops->fail(DB::table('simple_events')->where('source_type', 'delivery')->where('source_id', $delivery->id)->exists(), 'receipt', 'This delivery has returns/cancellation. Correct the return/refund before changing its payment.');
            }
            if (in_array($type, ['work', 'employee-payment'])) {
                $date = max($date, DB::table('employee_payments')->where('employee_id', $source->employee_id)->max('date') ?? $date);
            }
            $ops->fail($d['date'] < $date, 'date', 'Correction cannot precede the original record.');
            $reverse = null;
            if ($j) {
                $original = $ops->row('journal_entries', $j);
                $ops->fail(DB::table('journal_entries')->where('reverses_id', $j)->exists(), 'record', 'The original journal is already reversed.');
                $lines = DB::table('journal_entry_lines')->where('journal_entry_id', $j)->get()->map(fn ($l) => ['account_id' => $l->account_id, 'warehouse_id' => $l->warehouse_id, 'debit' => (string) $l->credit, 'credit' => (string) $l->debit])->all();
                $reverse = $ops->journal('correction_'.$type, $d['date'], 'Correction: '.$d['reason'], $source->warehouse_id, $lines);
            }
            $event = $this->event($r, 'cancel', $type, $id, $source->warehouse_id, $d, ['original_journal_id' => $j, 'amount' => $sourceAmount], $reverse);

            return ['id' => $event];
        }), 201);
    }

    public function stockAction(Request $r)
    {
        $ops = $this->ops($r, 'operations.manage');
        $d = $r->validate([...$this->common(), 'stock_key' => ['required', 'regex:/^material:[1-9][0-9]*$/'], 'kind' => 'required|in:usage,loss,transfer,count', 'quantity' => 'required|numeric|min:0|max:99999999|decimal:0,3', 'total_cost' => $this->money(), 'reason' => 'required|string|min:5|max:2000', 'destination_warehouse_id' => 'nullable|integer']);
        $d['warehouse_id'] = (int) $d['warehouse_id'];

        return response()->json($ops->execute('simple:stock-action', $d, function () use ($r, $ops, $d) {
            $w = $d['warehouse_id'];
            $ops->warehouse($w);
            if (in_array($d['kind'], ['count', 'loss'])) {
                abort_unless($r->user()->canDo('operations.approve'), 403);
            }
            $item = $ops->row('material_items', (int) substr($d['stock_key'], 9));
            $ops->fail($item->unit === 'piece' && bccomp((string) $d['quantity'], bcadd((string) $d['quantity'], '0', 0), 3) !== 0, 'quantity', 'Pieces must be whole numbers.');
            $lots = DB::table('material_lots')->where('company_id', $r->user()->company_id)->where('warehouse_id', $w)->where('material_id', $item->id)->orderBy('date')->orderBy('id')->get();
            $balances = [];
            $total = '0.000';
            foreach ($lots as $lot) {
                $b = Operations::materialBalance($lot->id);
                $balances[$lot->id] = $b;
                $total = bcadd($total, $b->quantity, 3);
            }
            $qty = $d['kind'] === 'count' ? bcsub($total, (string) $d['quantity'], 3) : (string) $d['quantity'];
            $ops->fail(bccomp($qty, '0', 3) === 0, 'quantity', 'No stock change to record.');
            $cost = '0.00';
            $lines = [];
            $destination = $d['destination_warehouse_id'] ?? null;
            if ($d['kind'] === 'transfer') {
                $ops->fail(! $destination || (int) $destination === $w, 'destination_warehouse_id', 'Select a different warehouse.');
                $ops->warehouse((int) $destination);
            }
            $ops->fail($d['date'] < ($lots->max('date') ?? $d['date']), 'date', 'Stock action cannot precede receiving.');
            if (bccomp($qty, '0', 3) < 0) {
                abort_unless($r->user()->canDo('finance.post'), 403);
                $positive = bcsub('0', $qty, 3);
                $cost = $d['total_cost'];
                $lot = $ops->insert('material_lots', ['warehouse_id' => $w, 'material_id' => $item->id, 'reference' => Numbering::next($r->user()->company_id, 'STK'), 'date' => $d['date'], 'journal_entry_id' => null]);
                $this->materialMove($r, $lot, $positive, $cost, 'stock_count_gain');
                $lines = $ops->pair($ops->account('materials'), $ops->account('operating_expense'), $cost);
            } else {
                $ops->fail(bccomp($qty, $total, 3) > 0, 'quantity', 'Not enough stock available.');
                $left = $qty;
                foreach ($lots as $lot) {
                    $b = $balances[$lot->id];
                    if (bccomp($left, '0', 3) <= 0) {
                        break;
                    }if (bccomp($b->quantity, '0', 3) <= 0) {
                        continue;
                    }
                    $ops->fail($d['date'] < $lot->date, 'date', 'Stock action cannot precede receiving.');
                    $take = bccomp($left, $b->quantity, 3) >= 0 ? $b->quantity : $left;
                    $value = bccomp($take, $b->quantity, 3) === 0 ? $b->value_aed : Decimal::ratio($b->value_aed, $take, $b->quantity);
                    $this->materialMove($r, $lot->id, bcsub('0', $take, 3), bcsub('0', $value, 2), 'stock_'.$d['kind']);
                    if ($d['kind'] === 'transfer') {
                        $child = $ops->insert('material_lots', ['warehouse_id' => (int) $destination, 'material_id' => $item->id, 'supplier_id' => $lot->supplier_id, 'reference' => Numbering::next($r->user()->company_id, 'STK'), 'date' => $d['date'], 'journal_entry_id' => null]);
                        $this->materialMove($r, $child, $take, $value, 'warehouse_transfer');
                    }
                    $cost = bcadd($cost, $value, 2);
                    $left = bcsub($left, $take, 3);
                }
                $lines = $ops->pair($ops->account('operating_expense'), $ops->account('materials'), $cost);
                if ($d['kind'] === 'transfer') {
                    $asset = $ops->account('materials');
                    $clearing = $ops->account('warehouse_clearing');
                    $lines = [['account_id' => $asset, 'warehouse_id' => $w, 'debit' => '0', 'credit' => $cost], ['account_id' => $clearing, 'warehouse_id' => $w, 'debit' => $cost, 'credit' => '0'], ['account_id' => $asset, 'warehouse_id' => (int) $destination, 'debit' => $cost, 'credit' => '0'], ['account_id' => $clearing, 'warehouse_id' => (int) $destination, 'debit' => '0', 'credit' => $cost]];
                }
            }
            $j = $ops->journal('stock_'.$d['kind'], $d['date'], $d['reason'], $w, $lines);

            return ['id' => $this->event($r, $d['kind'], 'material', $item->id, $w, $d, ['quantity' => $qty, 'cost' => $cost, 'destination_warehouse_id' => $destination], $j)];
        }), 201);
    }

    public function history(Request $r)
    {
        $ops = $this->ops($r, 'finance.view');
        $this->dates($r);
        $ids = $this->warehouses($r);
        $rows = $this->inDates(DB::table('simple_events')->where('company_id', $r->user()->company_id)->where(fn ($q) => $q->whereIn('warehouse_id', $ids)->when($r->user()->isSuperAdmin() && ! $r->filled('warehouse_id'), fn ($q) => $q->orWhereNull('warehouse_id'))), $r)->when(! $r->user()->canDo('hr.view'), fn ($q) => $q->whereNotIn('source_type', ['work', 'employee-payment']))->orderByDesc('id')->get();
        $eventFileCounts = ListRecordFilesAction::countsFor($r->user()->company_id, 'simple_event', $rows->pluck('id')->all());
        foreach ($rows as $row) {
            $row->files_count = $eventFileCounts[$row->id] ?? 0;
        }

        return response()->json(['data' => $rows]);
    }

    public function salaryHistory(Request $r, int $id)
    {
        $ops = $this->ops($r, 'hr.view');
        $e = $ops->row('employees', $id);
        $ops->warehouse($e->warehouse_id);
        $this->dates($r);
        $rows = [];
        foreach (['work_entries' => 'work', 'employee_payments' => 'employee-payment'] as $table => $type) {
            $entries = $this->inDates(DB::table($table)->where('employee_id', $id), $r)->orderBy('date')->get();
            $fileType = $type === 'work' ? 'work' : 'employee_payment';
            $counts = ListRecordFilesAction::countsFor($r->user()->company_id, $fileType, $entries->pluck('id')->all());
            foreach ($entries as $x) {
                $rows[] = ['id' => $x->id, 'source' => $type, 'date' => $x->date, 'description' => $type === 'work' ? $x->job_type : $x->kind, 'amount' => Decimal::money($x->amount), 'cancelled' => $this->cancelled($type, $x->id), 'files_count' => $counts[$x->id] ?? 0];
            }
        }
        usort($rows, fn ($a, $b) => strcmp($b['date'], $a['date']));

        return response()->json(['employee' => $e->name, 'data' => $rows]);
    }

    public function cashbook(Request $r)
    {
        $this->ops($r, 'finance.view');
        $this->dates($r);
        $ids = $this->warehouses($r);
        $q = DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('j.company_id', $r->user()->company_id)->whereIn('a.system_key', ['cash', 'bank'])->where(fn ($q) => $q->whereIn('l.warehouse_id', $ids)->when($r->user()->isSuperAdmin() && ! $r->filled('warehouse_id'), fn ($q) => $q->orWhereNull('l.warehouse_id')));
        $balances = (clone $q)->when($r->filled('to'), fn ($q) => $q->where('j.date', '<=', $r->input('to')))->selectRaw('a.id,a.name,ROUND(SUM(l.debit-l.credit),2) as balance')->groupBy('a.id', 'a.name')->get();
        $balanceMap = $balances->keyBy('id');
        $balances = DB::table('accounts')->where('company_id', $r->user()->company_id)->whereIn('system_key', ['cash', 'bank'])->get()->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'balance' => Decimal::money((string) ($balanceMap->get($a->id)?->balance ?? '0'))]);
        $opening = (clone $q)->where('j.date', '<', $r->input('from', '0001-01-01'))->selectRaw('a.id,a.name,ROUND(SUM(l.debit-l.credit),2) as balance')->groupBy('a.id', 'a.name')->get();
        $rows = $this->inDates($q, $r, 'j.date')->select('l.id', 'j.date', 'j.description', 'j.reference', 'a.name as account', 'l.account_id', 'l.warehouse_id', 'l.debit', 'l.credit')->orderByDesc('j.date')->orderByDesc('l.id')->get();
        $matches = DB::table('simple_events')->where('company_id', $r->user()->company_id)->where('source_type', 'bank-line')->orderBy('id')->get()->keyBy('source_id');
        foreach ($rows as $x) {
            $x->statement_reference = isset($matches[$x->id]) && $matches[$x->id]->kind === 'bank-match' ? json_decode($matches[$x->id]->payload, true)['reference'] : null;
        }

        return response()->json(['balances' => $balances, 'opening' => $opening, 'data' => $rows]);
    }

    public function matchBank(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.post');
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'reference' => 'required|string|max:100', 'amount' => $this->money(true)]);

        return response()->json($ops->execute('simple:bank-match:'.$id, $d, function () use ($r, $ops, $id, $d) {
            $line = DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('l.id', $id)->where('j.company_id', $r->user()->company_id)->whereIn('a.system_key', ['cash', 'bank'])->select('l.*', 'j.date')->first();
            abort_unless($line, 404);
            if ($line->warehouse_id) {
                $ops->warehouse($line->warehouse_id);
            } else {
                abort_unless($r->user()->isSuperAdmin(), 403);
            }
            $ops->fail(DB::table('simple_events')->where('source_type', 'bank-line')->where('source_id', $id)->orderByDesc('id')->value('kind') === 'bank-match', 'record', 'This ledger line is already matched.');
            $ops->fail(bccomp($d['amount'], bcadd($line->debit, $line->credit, 2), 2) !== 0, 'amount', 'Statement amount must match the ledger line.');
            $ops->fail($d['date'] < $line->date, 'date', 'Statement date cannot precede the book entry.');
            $event = $ops->insert('simple_events', ['kind' => 'bank-match', 'source_type' => 'bank-line', 'source_id' => $id, 'warehouse_id' => $line->warehouse_id, 'date' => $d['date'], 'reason' => 'Statement match', 'payload' => json_encode(['reference' => $d['reference'], 'amount' => $d['amount']]), 'created_by' => $r->user()->id]);
            Audit::record('bank_matched', 'journal_entry_lines', $id);

            return ['id' => $event];
        }), 201);
    }

    public function dailyExport(Request $r, string $resource, string $format)
    {
        abort_unless(in_array($format, ['pdf', 'xlsx']), 404);
        $this->dates($r);
        $permission = in_array($resource, ['stock', 'supplies', 'collections', 'assets']) ? 'operations.view' : ($resource === 'salary' ? 'hr.view' : 'finance.view');
        $this->ops($r, $permission);
        if ($format === 'xlsx' && $resource !== 'salary') {
            abort_unless($r->user()->canDo('finance.export'), 403);
        }
        $rows = [];
        $title = '';
        if ($resource === 'stock') {
            $title = 'Current warehouse stock';
            $rows[] = ['Item', 'Warehouse', 'Unit', 'Received', 'Delivered', 'Available', ...($r->user()->canDo('finance.view') ? ['Value AED'] : [])];
            foreach ($this->stock($r)->getData(true)['data'] as $x) {
                $rows[] = [$x['name'], $x['warehouse'], $x['unit'], $x['received'], $x['delivered'], $x['available'], ...($r->user()->canDo('finance.view') ? [$x['value_aed']] : [])];
            }
        } elseif ($resource === 'collections') {
            $payload = $this->collections($r)->getData(true);
            $finance = $r->user()->canDo('finance.view');
            $supplierLabel = 'All slaughterhouses';
            if ($r->input('supplier_id') === 'unassigned') {
                $supplierLabel = 'Direct / Unassigned';
            } elseif ($r->filled('supplier_id')) {
                $match = collect($payload['suppliers'] ?? [])->firstWhere('id', (int) $r->input('supplier_id'));
                $supplierLabel = $match['name'] ?? ('Slaughterhouse #'.$r->input('supplier_id'));
            }
            $periodLabel = ($r->filled('from') || $r->filled('to'))
                ? $r->input('from', 'Start').' to '.$r->input('to', 'Present')
                : 'All dates';
            $title = 'Slaughterhouse collections — '.$supplierLabel.' ('.$periodLabel.')';
            $rows[] = ['Date', 'Slaughterhouse', 'Reference', 'Invoice ref', 'Warehouse', 'Goat', 'Cow', 'Sheep', 'Camel', 'Total pieces', ...($finance ? ['Value AED', 'Paid AED', 'Due AED'] : [])];
            $catSums = ['Goat' => '0.000', 'Cow' => '0.000', 'Sheep' => '0.000', 'Camel' => '0.000'];
            foreach ($payload['data'] as $x) {
                $cats = $x['categories'] ?? [];
                foreach (array_keys($catSums) as $k) {
                    $catSums[$k] = bcadd($catSums[$k], (string) ($cats[$k] ?? '0'), 3);
                }
                $rows[] = [
                    $x['date'],
                    $x['supplier'],
                    $x['reference'],
                    $x['invoice_reference'] ?? '',
                    $x['warehouse'],
                    rtrim(rtrim((string) ($cats['Goat'] ?? '0'), '0'), '.') ?: '0',
                    rtrim(rtrim((string) ($cats['Cow'] ?? '0'), '0'), '.') ?: '0',
                    rtrim(rtrim((string) ($cats['Sheep'] ?? '0'), '0'), '.') ?: '0',
                    rtrim(rtrim((string) ($cats['Camel'] ?? '0'), '0'), '.') ?: '0',
                    rtrim(rtrim((string) $x['quantity'], '0'), '.') ?: '0',
                    ...($finance ? [$x['amount'] ?? '0.00', $x['paid_amount'] ?? '0.00', $x['amount_due'] ?? '0.00'] : []),
                ];
            }
            $t = $payload['totals'] ?? [];
            $rows[] = [
                'TOTAL',
                ($t['pickups_count'] ?? 0).' pickups',
                '',
                '',
                '',
                rtrim(rtrim($catSums['Goat'], '0'), '.') ?: '0',
                rtrim(rtrim($catSums['Cow'], '0'), '.') ?: '0',
                rtrim(rtrim($catSums['Sheep'], '0'), '.') ?: '0',
                rtrim(rtrim($catSums['Camel'], '0'), '.') ?: '0',
                rtrim(rtrim((string) ($t['pieces'] ?? '0'), '0'), '.') ?: '0',
                ...($finance ? [$t['amount'] ?? '0.00', $t['paid_amount'] ?? '0.00', $t['amount_due'] ?? '0.00'] : []),
            ];
        } elseif ($resource === 'assets') {
            $payload = (new \App\Http\Controllers\AssetController)->index($r)->getData(true);
            $finance = $r->user()->canDo('finance.view');
            $title = 'Company assets register';
            $rows[] = ['Date', 'Reference', 'Asset', 'Category', 'Warehouse', 'Qty', 'Serial / Plate', 'Location', 'Vendor', 'Status', ...($finance ? ['Purchase cost AED', 'Monthly depr. AED', 'Accum. depr. AED', 'Net book value AED', 'Paid AED', 'Due AED', 'Paid via'] : [])];
            foreach ($payload['data'] as $x) {
                $rows[] = [
                    $x['purchase_date'],
                    $x['reference'],
                    $x['name'],
                    $x['category'],
                    $x['warehouse'],
                    $x['quantity'],
                    $x['serial_number'] ?? '',
                    $x['location'] ?? '',
                    $x['vendor'] ?? '',
                    $x['cancelled'] ? 'Cancelled' : ucfirst((string) $x['status']),
                    ...($finance ? [$x['purchase_cost'] ?? '0.00', $x['depreciation_amount'] ?? '0.00', $x['accumulated_depreciation'] ?? '0.00', $x['current_value'] ?? '0.00', $x['paid_amount'] ?? '0.00', $x['amount_due'] ?? '0.00', $x['payment_account'] ?? ''] : []),
                ];
            }
            $s = $payload['summary'] ?? [];
            $rows[] = [
                'TOTAL',
                ($s['count'] ?? 0).' assets',
                '',
                '',
                '',
                $s['units'] ?? 0,
                '',
                '',
                '',
                '',
                ...($finance ? [$s['total_cost'] ?? '0.00', '', $s['total_accumulated_depreciation'] ?? '0.00', $s['total_value'] ?? '0.00', '', $s['total_due'] ?? '0.00', ''] : []),
            ];
        } elseif ($resource === 'supplies') {
            $title = 'Warehouse supplies inventory';
            $rows[] = ['Supply', 'Category', 'Warehouse', 'Unit', 'Received', 'Used', 'Available', ...($r->user()->canDo('finance.view') ? ['Value AED'] : [])];
            foreach ($this->supplies($r)->getData(true)['data'] as $x) {
                $rows[] = [$x['name'], ucfirst($x['kind']), $x['warehouse'], $x['unit'], $x['received'], $x['used'], $x['available'], ...($r->user()->canDo('finance.view') ? [$x['value_aed']] : [])];
            }
        } elseif ($resource === 'invoice') {
            $ops = new Operations($r->user());
            $delivery = $ops->row('simple_deliveries', $r->integer('id'));
            $ops->warehouse($delivery->warehouse_id);
            $m = $this->deliveryMoney($delivery);
            $title = 'Invoice '.$delivery->reference;
            $company = DB::table('companies')->where('id', $r->user()->company_id)->first();
            $rows = [[$company->name], ['Date', $delivery->date], ['Customer', $delivery->customer_id ? DB::table('customers')->where('id', $delivery->customer_id)->value('name') : 'Unregistered customer'], ['Destination', $delivery->destination], ['Item', 'Quantity', 'Unit', 'Sale / unit AED', 'Line sale AED', 'Note']];
            foreach (DB::table('simple_delivery_lines as x')->leftJoin('material_lots as l', 'l.id', '=', 'x.lot_id')->leftJoin('material_items as i', 'i.id', '=', 'l.material_id')->leftJoin('inventory_batches as b', 'b.id', '=', 'x.batch_id')->where('delivery_id', $delivery->id)->select('i.name', 'i.unit', 'b.reference', 'x.quantity', 'x.unit_sale_price', 'x.sale_amount', 'x.line_note')->get() as $x) {
                $rows[] = [$x->name ?? $x->reference, $x->quantity, $x->unit ?? 'piece', $x->unit_sale_price ?? '', $x->sale_amount ?? '', $x->line_note ?? ''];
            }
            if ($format === 'pdf') {
                $status = $this->cancelled('delivery', $delivery->id) ? 'CANCELLED'
                    : (bccomp($m['due'], '0', 2) > 0 ? (bccomp($m['paid'], '0', 2) > 0 ? 'PART PAID' : 'UNPAID')
                        : (bccomp($m['net_sale'], '0', 2) === 0 ? 'NO BALANCE' : 'PAID'));
                $items = array_slice($rows, 5);
                foreach ($items as &$line) {
                    foreach ([3, 4] as $column) {
                        $line[$column] = $line[$column] === '' ? '-' : Decimal::money((string) $line[$column]);
                    }
                }
                unset($line);
                $invoicePdf = (new InvoicePdf)->render(
                    'INVOICE', $delivery->reference, $delivery->date, $status,
                    ['FROM' => $company->name, 'ADDRESS' => $company->address,
                        'CONTACT' => implode('  /  ', array_filter([$company->phone, $company->email])),
                        'BILL TO' => $rows[2][1], 'DESTINATION' => $delivery->destination,
                        'WAREHOUSE' => DB::table('warehouses')->where('id', $delivery->warehouse_id)->value('name')],
                    [44 => 'ITEM / NOTES', 260 => 'QUANTITY', 345 => 'UNIT', 408 => 'RATE', 493 => 'AMOUNT'],
                    $items,
                    ['Original sale' => Decimal::money((string) $delivery->sale_amount), 'Credits' => $m['credit'],
                        'Net sale' => $m['net_sale'], 'Net paid' => $m['paid'], 'Balance due (AED)' => $m['due']],
                    'All amounts in AED. Please quote the invoice reference with your payment.'
                );
            }
            $rows[] = ['Original sale AED', $delivery->sale_amount];
            $rows[] = ['Credits AED', $m['credit']];
            $rows[] = ['Net sale AED', $m['net_sale']];
            $rows[] = ['Net paid AED', $m['paid']];
            $rows[] = ['Due AED', $m['due']];
        } elseif ($resource === 'salary') {
            $ops = new Operations($r->user());
            $employee = $ops->row('employees', $r->integer('id'));
            $ops->warehouse($employee->warehouse_id);
            $title = 'Salary statement: '.$employee->name;
            $rows = [['Period', $r->input('from', 'All dates'), $r->input('to', 'Present')], ['Date', 'Entry', 'Amount AED', 'Status']];
            foreach ($this->salaryHistory($r, $employee->id)->getData(true)['data'] as $x) {
                $rows[] = [$x['date'], $x['description'], $x['amount'], $x['cancelled'] ? 'Cancelled' : 'Recorded'];
            }$b = $ops->employeeBalance($employee->id, $employee->warehouse_id);
            $rows[] = ['Current outstanding AED', $b['payable']];
            $rows[] = ['Current advances AED', $b['advances']];
        } elseif ($resource === 'period-summary') {
            abort_unless($r->user()->canDo('operations.view'), 403);
            $summary = $this->summary($r)->getData(true);
            $title = 'Period summary — '.$r->input('from', 'all dates').' to '.$r->input('to', 'present');
            $f = $summary['finance'] ?? ['income' => '0.00', 'stock_cost' => '0.00', 'expenses' => '0.00', 'profit' => '0.00'];
            $rows = [
                ['Period from', $r->input('from', 'All dates'), 'Period to', $r->input('to', 'Present')],
                ['Sales / Exports AED', $f['income'], 'Cost of sold skins AED', $f['stock_cost']],
                ['Total expenses AED', $f['expenses'], 'Net profit / loss AED', $f['profit']],
                [],
                ['Skin category', 'Unit', 'Purchased', 'Purchase AED', 'Avg buy AED', 'Exported', 'Sales AED', 'Avg sale AED', 'COGS AED', 'Gross profit AED', 'On hand'],
            ];
            foreach ($summary['category_breakdown'] ?? [] as $cat) {
                $rows[] = [$cat['name'], $cat['unit'], $cat['pieces_in'], $cat['purchase_total'] ?? '0.00', $cat['avg_purchase_price'] ?? '0.00', $cat['pieces_out'], $cat['sales_total'] ?? '0.00', $cat['avg_sale_price'] ?? '0.00', $cat['cogs'] ?? '0.00', $cat['gross_profit'] ?? '0.00', $cat['on_hand']];
            }
            $rows[] = [];
            $rows[] = ['Expense type', 'Entries', 'Total AED'];
            foreach ($summary['expense_breakdown'] ?? [] as $exp) {
                $rows[] = [$exp['category'], $exp['count'], $exp['amount']];
            }
            $rows[] = [];
            $rows[] = ['Facility / Slaughterhouse', 'Pickups', 'Pieces in', 'Purchase total AED'];
            foreach ($summary['facility_breakdown'] ?? [] as $fac) {
                $rows[] = [$fac['facility'], $fac['pickups_count'], $fac['pieces_in'], $fac['purchase_total'] ?? '0.00'];
            }
        } elseif (in_array($resource, ['expenses', 'deliveries', 'purchases', 'cashbook', 'customer-balances', 'supplier-balances'])) {
            $title = ucfirst(str_replace('-', ' ', $resource)).' — '.$r->input('from', 'all dates').' to '.$r->input('to', 'present');
            $data = ($resource === 'customer-balances' ? $this->customerBalances($r) : ($resource === 'supplier-balances' ? $this->supplierBalances($r) : $this->$resource($r)))->getData(true)['data'];
            $cols = match ($resource) {
                'expenses' => ['date', 'reference', 'description', 'category', 'warehouse', 'paid_by_name', 'payment_account', 'amount', 'cancelled'],'deliveries' => ['date', 'reference', 'customer', 'warehouse', 'destination', 'sale_amount', 'amount_due', 'cancelled'],'customer-balances' => ['customer', 'net_sales', 'net_paid', 'amount_due'],
                'supplier-balances' => ['supplier', 'pickups_count', 'total_purchased', 'total_paid', 'amount_due'],
                'purchases' => ['date', 'reference', 'supplier', 'name', 'invoice_reference', 'amount', 'paid_amount', 'amount_due', 'cancelled'],default => ['date', 'reference', 'account', 'description', 'debit', 'credit', 'statement_reference']
            };
            $rows[] = $cols;
            foreach ($data as $x) {
                $rows[] = array_map(fn ($col) => is_bool($x[$col] ?? null) ? ($x[$col] ? 'Yes' : 'No') : ($x[$col] ?? ''), $cols);
            }
        } else {
            abort(404);
        }
        $content = $format === 'pdf' ? ($invoicePdf ?? DocumentExport::pdf($title, $rows)) : DocumentExport::xlsx($rows);

        return response($content)->header('Content-Type', $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')->header('Content-Disposition', 'attachment; filename="'.$resource.'.'.$format.'"')->header('Cache-Control', 'private, no-store');
    }

    public function paymentHistory(Request $r, string $type, int $id)
    {
        $ops = $this->ops($r, 'finance.view');
        abort_unless(in_array($type, ['delivery', 'purchase', 'expense']), 404);
        $this->dates($r);
        $table = match ($type) {
            'delivery' => 'simple_deliveries',
            'purchase' => 'simple_purchases',
            'expense' => 'operation_costs',
        };
        $source = $ops->row($table, $id);
        $ops->warehouse($source->warehouse_id);
        if ($type === 'expense') {
            $payableId = $ops->account('payable');
            $isCredit = $source->journal_entry_id && DB::table('journal_entry_lines')
                ->where('journal_entry_id', $source->journal_entry_id)
                ->where('account_id', $payableId)
                ->where('credit', '>', 0)
                ->exists();
            if ($isCredit) {
                $q = DB::table('simple_events')
                    ->where('company_id', $r->user()->company_id)
                    ->where('source_type', 'expense')
                    ->where('kind', 'expense-payment')
                    ->where('source_id', $id);
                $events = $this->inDates($q, $r, 'date')->orderByDesc('date')->orderByDesc('id')->get();
                $counts = ListRecordFilesAction::countsFor($r->user()->company_id, 'expense_payment', $events->pluck('id')->all());
                $rows = [];
                foreach ($events as $ev) {
                    $payload = json_decode($ev->payload, true) ?: [];
                    $rows[] = [
                        'id' => $ev->id,
                        'date' => $ev->date,
                        'amount' => Decimal::money((string) ($payload['amount'] ?? '0')),
                        'account' => $payload['account'] ?? null,
                        'paid_by_name' => $payload['paid_by_name'] ?? null,
                        'source' => 'expense-payment',
                        'description' => 'Expense payment',
                        'cancelled' => $this->cancelled('expense-payment', $ev->id),
                        'can_cancel' => true,
                        'files_count' => $counts[$ev->id] ?? 0,
                    ];
                }

                return response()->json(['data' => $rows]);
            }

            $rows = [];
            $inRange = (! $r->filled('from') || $source->date >= $r->input('from')) && (! $r->filled('to') || $source->date <= $r->input('to'));
            if ($inRange && $source->journal_entry_id) {
                $accountName = DB::table('journal_entry_lines as l')
                    ->join('accounts as a', 'a.id', '=', 'l.account_id')
                    ->where('l.journal_entry_id', $source->journal_entry_id)
                    ->where('l.credit', '>', 0)
                    ->whereIn('a.system_key', ['cash', 'bank'])
                    ->value('a.name');
                if ($accountName) {
                    $rows[] = [
                        'id' => 'initial-'.$source->id,
                        'date' => $source->date,
                        'amount' => Decimal::money((string) $source->amount),
                        'account' => $accountName,
                        'paid_by_name' => $source->paid_by_name ?? null,
                        'source' => 'expense-initial',
                        'description' => 'Paid when recorded',
                        'cancelled' => $this->cancelled('expense', $source->id),
                        'can_cancel' => false,
                    ];
                }
            }

            return response()->json(['data' => $rows]);
        }
        if ($type === 'delivery') {
            $q = DB::table('simple_delivery_receipts as p')
                ->leftJoin('accounts as a', 'a.id', '=', 'p.funding_account_id')
                ->where('p.delivery_id', $id)
                ->select('p.*', 'a.name as account');
            $rows = $this->inDates($q, $r, 'p.date')->orderByDesc('p.date')->get();
            $counts = ListRecordFilesAction::countsFor($r->user()->company_id, 'delivery_receipt', $rows->pluck('id')->all());
            foreach ($rows as $x) {
                $x->source = 'receipt';
                $x->cancelled = $this->cancelled('receipt', $x->id);
                $x->description = 'Customer payment';
                $x->can_cancel = true;
                $x->files_count = $counts[$x->id] ?? 0;
            }

            return response()->json(['data' => $rows]);
        }

        if ($source->supplier_invoice_id) {
            $q = DB::table('supplier_payments as p')
                ->leftJoin('accounts as a', 'a.id', '=', 'p.funding_account_id')
                ->where('p.invoice_id', $source->supplier_invoice_id)
                ->select('p.*', 'a.name as account');
            $rows = $this->inDates($q, $r, 'p.date')->orderByDesc('p.date')->get();
            $counts = ListRecordFilesAction::countsFor($r->user()->company_id, 'supplier_payment', $rows->pluck('id')->all());
            foreach ($rows as $x) {
                $x->source = 'supplier-payment';
                $x->cancelled = $this->cancelled('supplier-payment', $x->id);
                $x->description = 'Supplier payment';
                $x->can_cancel = true;
                $x->files_count = $counts[$x->id] ?? 0;
            }

            return response()->json(['data' => $rows]);
        }

        $rows = [];
        if ($source->funding_account_id) {
            $lot = $ops->row('material_lots', $source->lot_id);
            $siblings = $source->pickup_reference
                ? DB::table('simple_purchases')->where('company_id', $r->user()->company_id)->where('pickup_reference', $source->pickup_reference)->get()
                : collect([$source]);
            $totalAmount = Decimal::sum($siblings->pluck('amount')->all());
            $inRange = (! $r->filled('from') || $lot->date >= $r->input('from')) && (! $r->filled('to') || $lot->date <= $r->input('to'));
            if ($inRange && bccomp($totalAmount, '0', 2) > 0) {
                $accountName = DB::table('accounts')->where('id', $source->funding_account_id)->value('name');
                $rows[] = [
                    'id' => 'initial-'.$source->id,
                    'date' => $lot->date,
                    'amount' => $totalAmount,
                    'account' => $accountName,
                    'source' => 'purchase-initial',
                    'description' => 'Paid at pickup / receipt',
                    'cancelled' => $siblings->every(fn ($sp) => $this->cancelled('purchase', $sp->id)),
                    'can_cancel' => false,
                ];
            }
        }

        return response()->json(['data' => $rows]);
    }

    public function supplierBalances(Request $r)
    {
        $purchases = $this->purchases($r)->getData(true)['data'];
        $groups = [];
        foreach ($purchases as $p) {
            if (! empty($p['cancelled'])) {
                continue;
            }
            $key = (int) ($p['supplier_id'] ?? 0);
            $groups[$key] ??= [
                'id' => $key,
                'supplier' => $p['supplier'] ?? 'Unassigned facility',
                'pickups_count' => 0,
                'total_purchased' => '0.00',
                'total_paid' => '0.00',
                'amount_due' => '0.00',
            ];
            $groups[$key]['pickups_count']++;
            $groups[$key]['total_purchased'] = bcadd($groups[$key]['total_purchased'], Decimal::money((string) ($p['amount'] ?? '0')), 2);
            $groups[$key]['total_paid'] = bcadd($groups[$key]['total_paid'], Decimal::money((string) ($p['paid_amount'] ?? '0')), 2);
            $groups[$key]['amount_due'] = bcadd($groups[$key]['amount_due'], Decimal::money((string) ($p['amount_due'] ?? '0')), 2);
        }

        return response()->json(['data' => array_values($groups)]);
    }

    public function customerBalances(Request $r)
    {
        $this->ops($r, 'finance.view');
        $ids = $this->warehouses($r);
        $company = $r->user()->company_id;
        $groups = [];
        foreach (DB::table('simple_deliveries')->where('company_id', $company)->whereIn('warehouse_id', $ids)->get() as $d) {
            $key = $d->customer_id ?? 0;
            $groups[$key] ??= ['id' => $key, 'customer' => $key ? DB::table('customers')->where('id', $key)->value('name') : 'Unregistered customer', 'net_sales' => '0.00', 'net_paid' => '0.00', 'amount_due' => '0.00'];
            $m = $this->deliveryMoney($d);
            $groups[$key]['net_sales'] = bcadd($groups[$key]['net_sales'], $m['net_sale'], 2);
            $groups[$key]['net_paid'] = bcadd($groups[$key]['net_paid'], $m['paid'], 2);
            $groups[$key]['amount_due'] = bcadd($groups[$key]['amount_due'], $m['due'], 2);
        }

        return response()->json(['data' => array_values($groups), 'scope' => 'Daily deliveries only; container sales remain in Full ERP.']);
    }

    public function statementCheck(Request $r)
    {
        $ops = $this->ops($r, 'finance.post');
        abort_unless($r->user()->isSuperAdmin(), 403);
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'account_id' => 'required|integer', 'reference' => 'required|string|max:100', 'statement_balance' => ['required', 'string', 'regex:/^-?(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/']]);

        return response()->json($ops->execute('simple:statement-check', $d, function () use ($r, $ops, $d) {
            $a = $ops->row('accounts', $d['account_id']);
            $ops->fail(! in_array($a->system_key, ['cash', 'bank']), 'account_id', 'Choose cash or bank.');
            $book = Decimal::money((string) (DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')->where('j.company_id', $r->user()->company_id)->where('l.account_id', $a->id)->where('j.date', '<=', $d['date'])->selectRaw('ROUND(COALESCE(SUM(l.debit-l.credit),0),2) as balance')->value('balance') ?? '0'));
            $difference = bcsub($d['statement_balance'], $book, 2);
            $payload = ['reference' => $d['reference'], 'account' => $a->name, 'book_balance' => $book, 'statement_balance' => $d['statement_balance'], 'difference' => $difference];
            $id = $ops->insert('simple_events', ['kind' => 'statement-check', 'source_type' => 'account', 'source_id' => $a->id, 'warehouse_id' => null, 'date' => $d['date'], 'reason' => 'Statement '.$d['reference'].'; difference AED '.$difference, 'payload' => json_encode($payload), 'created_by' => $r->user()->id]);
            Audit::record('statement_checked', 'accounts', $a->id, $payload);

            return ['id' => $id, ...$payload];
        }), 201);
    }

    public function unmatchBank(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.post');
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'reason' => 'required|string|min:5|max:2000']);

        return response()->json($ops->execute('simple:bank-unmatch:'.$id, $d, function () use ($ops, $r, $id, $d) {
            $line = DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')->where('l.id', $id)->where('j.company_id', $r->user()->company_id)->select('l.*', 'j.date')->first();
            abort_unless($line, 404);
            if ($line->warehouse_id) {
                $ops->warehouse($line->warehouse_id);
            } else {
                abort_unless($r->user()->isSuperAdmin(), 403);
            }
            $latest = DB::table('simple_events')->where('source_type', 'bank-line')->where('source_id', $id)->orderByDesc('id')->first();
            $ops->fail(! $latest || $latest->kind !== 'bank-match', 'record', 'This ledger line is not currently matched.');
            $ops->fail($d['date'] < $latest->date, 'date', 'Unmatching cannot precede statement matching.');
            $event = $ops->insert('simple_events', ['kind' => 'bank-unmatch', 'source_type' => 'bank-line', 'source_id' => $id, 'warehouse_id' => $line->warehouse_id, 'date' => $d['date'], 'reason' => $d['reason'], 'payload' => json_encode(['match_id' => $latest->id]), 'created_by' => $r->user()->id]);
            Audit::record('bank_unmatched', 'journal_entry_lines', $id);

            return ['id' => $event];
        }), 201);
    }
}
