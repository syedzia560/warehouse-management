<?php

namespace App\Http\Controllers;

use App\Services\BatchQr;
use App\Services\DocumentExport;
use App\Services\Operations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ExportController extends Controller
{
    public function labelAsset(string $asset)
    {
        abort_unless(in_array($asset, ['labels.css', 'labels.js']), 404);

        return response(file_get_contents(resource_path($asset)))->header('Content-Type', $asset === 'labels.css' ? 'text/css; charset=utf-8' : 'text/javascript; charset=utf-8')->header('X-Content-Type-Options', 'nosniff');
    }

    private function labelPage(string $title, string $cards): string
    {
        return '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'.htmlspecialchars($title, ENT_QUOTES, 'UTF-8').'</title><link rel="stylesheet" href="/api/labels/assets/labels.css?v=05"><script src="/api/labels/assets/labels.js?v=05" defer></script><div class="bar"><button data-print>Print labels / Save PDF</button><label>Label paper <select data-label-size><option value="sheet">Sheet</option><option value="thermal">64 × 80 mm thermal</option></select></label></div><main class="grid">'.$cards.'</main></html>';
    }

    public function labels(Request $r)
    {
        abort_unless($r->user()->canDo('operations.view'), 403);
        $d = $r->validate(['ids' => 'required|string|regex:/^[0-9]+(,[0-9]+){0,49}$/']);
        $ops = new Operations($r->user());
        $ids = array_values(array_unique(array_map('intval', explode(',', $d['ids']))));
        $cards = '';
        foreach ($ids as $id) {
            $b = $ops->row('inventory_batches', $id);
            $ops->warehouse($b->warehouse_id);
            $species = DB::table('species')->where('id', $b->species_id)->value('name');
            $svg = BatchQr::svg('HIDES:BATCH:'.$id);
            $ref = htmlspecialchars($b->reference, ENT_QUOTES, 'UTF-8');
            $meta = htmlspecialchars(trim(($species ?? '').($b->grade ? ' · Grade '.$b->grade : '')), ENT_QUOTES, 'UTF-8');
            $cards .= '<article class="card"><h2>'.$ref.'</h2><p class="meta">'.$meta.'</p>'.$svg.'<p class="code">HIDES:BATCH:'.$id.'</p></article>';
        }

        return response($this->labelPage('Batch labels ('.count($ids).')', $cards))->header('Cache-Control', 'private, no-store');
    }

    public function label(Request $r, int $id)
    {
        abort_unless($r->user()->canDo('operations.view'), 403);
        $ops = new Operations($r->user());
        $b = $ops->row('inventory_batches', $id);
        $ops->warehouse($b->warehouse_id);
        $svg = BatchQr::svg('HIDES:BATCH:'.$id);
        $text = htmlspecialchars($b->reference, ENT_QUOTES, 'UTF-8');

        return response($this->labelPage('Batch label '.$b->reference, '<article class="card single"><h2>'.$text.'</h2>'.$svg.'<p class="code">HIDES:BATCH:'.$id.'</p></article>'))->header('Cache-Control', 'private, no-store');
    }

    public function report(Request $r, string $format)
    {
        abort_unless($r->user()->canDo('finance.export'), 403);
        abort_unless(in_array($format, ['pdf', 'xlsx']), 404);
        $data = (new OperationsController)->report($r)->getData(true);
        $rows = [['Warehouse', 'Sales AED', 'COGS AED', 'Gross profit AED', 'Expenses AED', 'FX gain AED', 'FX loss AED', 'Net profit AED', 'Current inventory AED', 'Reconciliation difference']];
        foreach ($data['warehouses'] as $w) {
            $rows[] = [$w['warehouse'], $w['revenue'], $w['cogs'], $w['gross_profit'], $w['expenses'], $w['exchange_gain'], $w['exchange_loss'], $w['net_profit'], $w['subledger_inventory'], $w['reconciliation_difference']];
        }
        $rows[] = ['Income period', $data['from'] ?? 'All dates', $data['to'] ?? 'All dates'];
        $rows[] = ['Inventory reconciliation is current, regardless of income-period filters.'];
        $content = $format === 'pdf' ? DocumentExport::pdf('Warehouse profit and reconciliation', $rows) : DocumentExport::xlsx($rows);

        return response($content)->header('Content-Type', $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')->header('Content-Disposition', 'attachment; filename="warehouse-report.'.$format.'"')->header('Cache-Control', 'private, no-store');
    }

    public function document(Request $r, string $resource, int $id, string $format)
    {
        abort_unless(in_array($format, ['pdf', 'xlsx']), 404);
        $permission = $resource === 'payroll' ? 'hr.view' : (in_array($resource, ['packing', 'inventory']) ? 'operations.view' : 'finance.view');
        abort_unless($r->user()->canDo($permission), 403);
        if ($format === 'xlsx' && $resource !== 'payroll') {
            abort_unless($r->user()->canDo('finance.export'), 403);
        }
        $ops = new Operations($r->user());
        $rows = [];
        if ($resource === 'credit') {
            $credit = $ops->row('customer_returns', $id);
            $ops->warehouse($credit->warehouse_id);
            $c = $ops->row('containers', $credit->container_id);
            $sale = $ops->row('confirmed_sales', $c->sale_id);
            $title = 'Customer credit note #'.$credit->id;
            $rows = [['Container', $c->reference], ['Customer', DB::table('customers')->where('id', $sale->customer_id)->value('name')], ['Date', $credit->date], ['Returned pieces', $credit->pieces], ['Returned weight kg', $credit->weight_kg], ['Credit', $credit->credit_original, $sale->currency], ['Reason', $credit->reason]];
        } elseif ($resource === 'inventory') {
            $ops->warehouse($id);
            $title = 'Current skin inventory';
            $finance = $r->user()->canDo('finance.view');
            $rows[] = $finance ? ['Batch', 'Status', 'Grade', 'Pieces', 'Weight kg', 'Cost AED'] : ['Batch', 'Status', 'Grade', 'Pieces', 'Weight kg'];
            foreach (DB::table('inventory_batches')->where('company_id', $r->user()->company_id)->where('warehouse_id', $id)->orderBy('id')->get() as $b) {
                $balance = Operations::balance($b->id);
                $row = [$b->reference, $b->status, $b->grade ?? '', (string) $balance->pieces, (string) $balance->weight_kg];
                if ($finance) {
                    $row[] = (string) $balance->value_aed;
                }$rows[] = $row;
            }
        } elseif ($resource === 'payroll') {
            $run = $ops->row('payroll_runs', $id);
            $ops->warehouse($run->warehouse_id);
            $title = 'Payroll '.$run->reference.' ('.$run->status.')';
            $rows[] = ['Period', $run->period_from, $run->period_to];
            $rows[] = ['Employee', 'Gross AED', 'Deductions AED', 'Net AED', 'Deduction reason'];
            foreach (DB::table('payroll_lines as p')->join('employees as e', 'e.id', '=', 'p.employee_id')->where('run_id', $id)->when($r->filled('employee_id'), fn ($q) => $q->where('p.employee_id', $r->integer('employee_id')))->select('p.*', 'e.name')->get() as $p) {
                $rows[] = [$p->name, $p->gross, $p->deductions, $p->net, $p->deduction_note ?? ''];
            }
            $rows[] = ['Earnings accrued separately. Net amount is due before payments/advance recoveries.'];
        } elseif (in_array($resource, ['packing', 'invoice', 'proforma'])) {
            $c = $ops->row('containers', $id);
            $ops->warehouse($c->warehouse_id);
            $sale = $ops->row('confirmed_sales', $c->sale_id);
            $customer = $ops->row('customers', $sale->customer_id);
            $title = match ($resource) {
                'packing' => 'Packing list','proforma' => 'Proforma',default => 'Commercial invoice'
            }.' '.$c->reference;
            if ($resource === 'invoice') {
                abort_unless($c->recognized, 422, 'Invoice is available after revenue recognition. Use a proforma before dispatch.');
            }
            $rows[] = ['Company', DB::table('companies')->where('id', $c->company_id)->value('name')];
            $rows[] = ['Customer', $customer->name];
            $rows[] = ['Destination', $sale->destination];
            $rows[] = ['Container', $c->container_number, 'Seal', $c->seal_number ?? ''];
            $rows[] = ['Warehouse', DB::table('warehouses')->where('id', $c->warehouse_id)->value('name')];
            $rows[] = ['Batch', 'Grade', 'Pieces', 'Weight kg'];
            foreach (DB::table('stock_reservations as r')->join('inventory_batches as b', 'b.id', '=', 'r.batch_id')->where('r.container_id', $id)->select('b.reference', 'b.grade', 'r.pieces', 'r.weight_kg')->get() as $item) {
                $rows[] = (array) $item;
            }
            if ($format === 'pdf' && $resource !== 'packing') {
                $invoicePdf = (new \App\Services\InvoicePdf)->render(
                    $resource === 'invoice' ? 'COMMERCIAL INVOICE' : 'PROFORMA',
                    $c->reference, $c->date, $sale->currency,
                    ['FROM' => $rows[0][1], 'BILL TO' => $customer->name, 'DESTINATION' => $sale->destination,
                        'CONTAINER' => $c->container_number, 'SEAL' => $c->seal_number, 'WAREHOUSE' => $rows[4][1]],
                    [44 => 'BATCH', 269 => 'PIECES', 394 => 'WEIGHT KG'],
                    array_map(fn ($line) => [$line['reference'], $line['pieces'], '', $line['weight_kg'], '',
                        'Grade: '.($line['grade'] ?? '-')], array_slice($rows, 6)),
                    ['Shipment total ('.$sale->currency.')' => $c->revenue],
                    'Commercial document; tax invoice fields and authority certification are not implied.'
                );
            }
            if ($resource !== 'packing') {
                $rows[] = ['Agreed shipment amount', $c->revenue, $sale->currency];
                $rows[] = ['Reference date', $c->date];
                $rows[] = ['Commercial document; tax invoice fields and authority certification are not implied.'];
            }
        } else {
            abort(404);
        }
        $content = $format === 'pdf' ? ($invoicePdf ?? DocumentExport::pdf($title, $rows)) : DocumentExport::xlsx([[$title], ...$rows]);

        return response($content)->header('Content-Type', $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')->header('Content-Disposition', 'attachment; filename="'.$resource.'-'.$id.'.'.$format.'"')->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }
}
