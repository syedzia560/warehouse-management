<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use App\Services\Decimal;
use App\Services\Operations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CustomerReturnController extends Controller
{
    private function ops(Request $r, string $permission): Operations
    {
        abort_unless($r->user()->company_id && $r->user()->canDo($permission), 403);

        return new Operations($r->user());
    }

    public function index(Request $r, string $resource)
    {
        $this->ops($r, 'finance.view');
        abort_unless(in_array($resource, ['returns', 'refunds']), 404);
        $q = DB::table($resource === 'returns' ? 'customer_returns' : 'customer_refunds')->where('company_id', $r->user()->company_id)->whereIn('warehouse_id', $r->user()->warehouseIds(true));
        if ($r->filled('warehouse_id')) {
            $q->where('warehouse_id', $r->integer('warehouse_id'));
        }

        return response()->json($q->orderByDesc('id')->paginate(20));
    }

    public function options(Request $r)
    {
        $ops = $this->ops($r, 'finance.view');
        $ids = $r->user()->warehouseIds();
        $reservations = DB::table('stock_reservations as r')->join('containers as c', 'c.id', '=', 'r.container_id')->join('inventory_batches as b', 'b.id', '=', 'r.batch_id')->where('c.company_id', $r->user()->company_id)->whereIn('c.warehouse_id', $ids)->where('c.status', 'delivered')->whereNotNull('r.dispatched_cost')->select('r.*', 'c.reference as container', 'c.warehouse_id', 'b.reference as batch')->get();
        $credits = DB::table('customer_returns')->where('company_id', $r->user()->company_id)->whereIn('warehouse_id', $ids)->where('customer_credit', '>', 0)->get();
        foreach ($credits as $credit) {
            $credit->remaining = bcsub((string) $credit->customer_credit, (string) DB::table('customer_refunds')->where('return_id', $credit->id)->sum('amount'), 2);
        }

        return response()->json(['reservations' => $reservations, 'credits' => $credits]);
    }

    public function store(Request $r, string $resource)
    {
        $ops = $this->ops($r, 'finance.post');
        abort_unless(in_array($resource, ['returns', 'refunds']), 404);
        if ($resource === 'returns') {
            abort_unless($r->user()->canDo('operations.approve'), 403);
        }
        $money = ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/', 'numeric', 'gt:0'];
        $base = ['idempotency_key' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'warehouse_id' => 'required|integer'];
        $d = $r->validate($resource === 'returns' ? [...$base, 'reservation_id' => 'required|integer', 'pieces' => 'required|integer|min:1|max:100000000', 'weight_kg' => 'required|numeric|gt:0|max:99999999|decimal:0,3', 'credit_original' => $money, 'reason' => 'required|string|min:10|max:2000', 'inspection_passed' => 'required|accepted'] : [...$base, 'return_id' => 'required|integer', 'amount' => $money, 'exchange_rate' => ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,8})?$/', 'numeric', 'gt:0'], 'funding_account_id' => 'required|integer']);
        foreach (['warehouse_id', 'reservation_id', 'return_id', 'funding_account_id', 'pieces'] as $field) {
            if (isset($d[$field])) {
                $d[$field] = (int) $d[$field];
            }
        }
        $result = $ops->execute($resource === 'returns' ? 'customer:return' : 'customer:refund', $d, function () use ($ops, $resource, $d, $r) {
            $ops->warehouse($d['warehouse_id']);
            if ($resource === 'returns') {
                $reservation = DB::table('stock_reservations')->find($d['reservation_id']);
                abort_unless($reservation, 404);
                $c = $ops->row('containers', $reservation->container_id);
                $ops->warehouse($c->warehouse_id);
                $ops->fail($c->warehouse_id !== $d['warehouse_id'] || $c->status !== 'delivered' || ! $c->recognized || $reservation->dispatched_cost === null, 'container', 'Returns require an inspected, delivered shipment in this warehouse, before final closure.');
                $latestPayment = DB::table('customer_receipts')->where('container_id', $c->id)->max('date') ?? $c->delivered_on;
                $ops->fail($d['date'] < $latestPayment, 'date', 'Return cannot precede the latest recorded customer payment.');
                $ops->fail($d['date'] < $c->delivered_on, 'date', 'Return cannot precede delivery.');
                $prior = DB::table('customer_returns')->where('reservation_id', $reservation->id)->selectRaw('COALESCE(SUM(pieces),0) as pieces, COALESCE(SUM(weight_kg),0) as kg, COALESCE(SUM(cost_aed),0) as cost')->first();
                $remainingPieces = $reservation->pieces - $prior->pieces;
                $remainingKg = bcsub((string) $reservation->weight_kg, (string) $prior->kg, 3);
                $ops->fail($d['pieces'] > $remainingPieces || bccomp((string) $d['weight_kg'], $remainingKg, 3) > 0, 'pieces', 'Return exceeds the quantities dispatched and not yet returned.');
                $ops->fail(($d['pieces'] === $remainingPieces) !== (bccomp((string) $d['weight_kg'], $remainingKg, 3) === 0), 'weight_kg', 'The final pieces and remaining weight must be returned together.');
                $totals = $ops->customerReturnTotals($c->id);
                $ops->fail(bccomp(bcadd($totals['credit'], $d['credit_original'], 2), (string) $c->revenue, 2) > 0, 'credit_original', 'Credit exceeds remaining shipment revenue.');
                $sale = $ops->row('confirmed_sales', $c->sale_id);
                $cost = $d['pieces'] === $remainingPieces ? bcsub((string) $reservation->dispatched_cost, (string) $prior->cost, 2) : Decimal::ratio((string) $reservation->dispatched_cost, $d['pieces'], $reservation->pieces);
                $paid = (string) DB::table('customer_receipts')->where('container_id', $c->id)->sum('amount');
                $due = bcsub(bcsub((string) $c->revenue, $totals['credit'], 2), $paid, 2);
                if (bccomp($due, '0', 2) < 0) {
                    $due = '0.00';
                }
                $ar = bccomp($d['credit_original'], $due, 2) > 0 ? $due : $d['credit_original'];
                $customerCredit = bcsub($d['credit_original'], $ar, 2);
                $creditAed = bccomp(bcadd($totals['credit'], $d['credit_original'], 2), (string) $c->revenue, 2) === 0 ? bcsub((string) $c->revenue_aed, $totals['credit_aed'], 2) : Decimal::multiply($d['credit_original'], $sale->exchange_rate);
                $arAed = bccomp($ar, $due, 2) === 0 ? (string) $c->receivable_aed : Decimal::multiply($ar, $sale->exchange_rate);
                $liabilityAed = bcsub($creditAed, $arAed, 2);
                $ops->movement($reservation->batch_id, $d['pieces'], (string) $d['weight_kg'], $cost, 'customer_return', 'customer-return');
                $ops->journal('customer_return_stock', $d['date'], 'Inspected customer return '.$c->reference, $c->warehouse_id, $ops->pair($ops->account('finished_inventory'), $ops->account('cogs'), $cost));
                $ops->journal('customer_credit_note', $d['date'], 'Customer credit note '.$c->reference, $c->warehouse_id, [['account_id' => $ops->account('sales'), 'debit' => $creditAed, 'credit' => '0'], ['account_id' => $ops->account('receivable'), 'debit' => '0', 'credit' => $arAed], ['account_id' => $ops->account('customer_advances'), 'debit' => '0', 'credit' => $liabilityAed]]);
                $id = $ops->insert('customer_returns', ['warehouse_id' => $c->warehouse_id, 'container_id' => $c->id, 'reservation_id' => $reservation->id, 'date' => $d['date'], 'pieces' => $d['pieces'], 'weight_kg' => $d['weight_kg'], 'cost_aed' => $cost, 'credit_original' => $d['credit_original'], 'credit_aed' => $creditAed, 'receivable_credit' => $ar, 'customer_credit' => $customerCredit, 'customer_credit_aed' => $liabilityAed, 'reason' => $d['reason'], 'approved_by' => $r->user()->id]);
                DB::table('containers')->where('id', $c->id)->update(['receivable_aed' => bcsub((string) $c->receivable_aed, $arAed, 2), 'updated_at' => now()]);
                Audit::record('customer_return_approved', 'customer_returns', $id);

                return ['id' => $id];
            }
            $return = $ops->row('customer_returns', $d['return_id']);
            $c = $ops->row('containers', $return->container_id);
            $sale = $ops->row('confirmed_sales', $c->sale_id);
            $ops->fail($return->warehouse_id !== $d['warehouse_id'] || $d['date'] < $return->date, 'return_id', 'Choose a return in this warehouse and a valid refund date.');
            $ops->fail($sale->currency === 'AED' && bccomp($d['exchange_rate'], '1', 8) !== 0, 'exchange_rate', 'AED refunds require rate 1.');
            $paid = (string) DB::table('customer_refunds')->where('return_id', $return->id)->sum('amount');
            $ops->fail(bccomp(bcadd($paid, $d['amount'], 2), (string) $return->customer_credit, 2) > 0, 'amount', 'Refund exceeds the customer credit balance.');
            $cash = Decimal::multiply($d['amount'], $d['exchange_rate']);
            $book = bccomp(bcadd($paid, $d['amount'], 2), (string) $return->customer_credit, 2) === 0 ? bcsub((string) $return->customer_credit_aed, (string) DB::table('customer_refunds')->where('return_id', $return->id)->sum('book_aed'), 2) : Decimal::ratio((string) $return->customer_credit_aed, $d['amount'], $return->customer_credit);
            $difference = bcsub($cash, $book, 2);
            $lines = [['account_id' => $ops->account('customer_advances'), 'debit' => $book, 'credit' => '0'], ['account_id' => $ops->funding($d['funding_account_id']), 'debit' => '0', 'credit' => $cash]];
            if (bccomp($difference, '0', 2) > 0) {
                $lines[] = ['account_id' => $ops->account('fx_loss'), 'debit' => $difference, 'credit' => '0'];
            }
            if (bccomp($difference, '0', 2) < 0) {
                $lines[] = ['account_id' => $ops->account('fx_gain'), 'debit' => '0', 'credit' => bcsub('0', $difference, 2)];
            }
            $j = $ops->journal('customer_refund', $d['date'], 'Customer credit refund '.$c->reference, $c->warehouse_id, $lines);
            $id = $ops->insert('customer_refunds', [...collect($d)->except('idempotency_key')->all(), 'amount_aed' => $cash, 'book_aed' => $book, 'journal_entry_id' => $j]);
            Audit::record('customer_refunded', 'customer_refunds', $id);

            return ['id' => $id];
        });

        return response()->json($result, 201);
    }
}
