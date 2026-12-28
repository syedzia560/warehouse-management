<?php

namespace App\Http\Controllers;

use App\Actions\Files\ListRecordFilesAction;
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

    public const SKIN_CATEGORIES = ['Goat', 'Cow', 'Sheep', 'Camel'];

    public const SUPPLY_KINDS = ['salt', 'chemical', 'packing', 'supply'];

    public const EXPENSE_CATEGORIES = ['Warehouse', 'Vehicle', 'Driver', 'Fuel / Petrol', 'Maintenance', 'Salt', 'Chemicals', 'Packing & bags', 'Supplies', 'Depreciation', 'Salaries', 'Electricity', 'Miscellaneous'];

    private function isSupplyItem(?string $kind, ?string $name): bool
    {
        $k = mb_strtolower(trim((string) $kind));
        if (in_array($k, self::SUPPLY_KINDS, true)) {
            return true;
        }
        if ($k === 'skin') {
            return false;
        }
        $n = mb_strtolower(trim((string) $name));
        foreach (['salt', 'chemical', 'acid', 'lime', 'bag', 'sack', 'packing', 'packaging', 'pallet', 'twine', 'rope', 'glove', 'soap', 'detergent', 'preservative', 'supply', 'supplies'] as $kw) {
            if (str_contains($n, $kw)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeSupplyKind(?string $kind, ?string $name): string
    {
        $k = mb_strtolower(trim((string) $kind));
        if (in_array($k, self::SUPPLY_KINDS, true)) {
            return $k;
        }
        $n = mb_strtolower(trim((string) $name));
        if (str_contains($n, 'salt')) {
            return 'salt';
        }
        if (str_contains($n, 'chemical') || str_contains($n, 'acid') || str_contains($n, 'lime') || str_contains($n, 'preservative')) {
            return 'chemical';
        }
        if (str_contains($n, 'bag') || str_contains($n, 'sack') || str_contains($n, 'pack') || str_contains($n, 'pallet') || str_contains($n, 'twine') || str_contains($n, 'rope')) {
            return 'packing';
        }

        return 'supply';
    }

    private function supplyExpenseCategory(?string $kind, ?string $name): string
    {
        return match ($this->normalizeSupplyKind($kind, $name)) {
            'salt' => 'Salt',
            'chemical' => 'Chemicals',
            'packing' => 'Packing & bags',
            default => 'Supplies',
        };
    }

    private function canonicalSkin(?string $name): string
    {
        $trimmed = trim((string) $name);

        return match (mb_strtolower($trimmed)) {
            'goat' => 'Goat',
            'cow' => 'Cow',
            'sheep' => 'Sheep',
            'camel' => 'Camel',
            default => $trimmed,
        };
    }

    private function normalizeExpenseCategory(?string $category, bool $isEmployee = false): string
    {
        $raw = trim((string) $category);
        $lower = mb_strtolower($raw);
        if ($isEmployee || in_array($lower, ['labour', 'salary', 'salaries'], true)) {
            return 'Salaries';
        }

        return match (true) {
            in_array($lower, ['fuel / petrol', 'fuel', 'petrol'], true) => 'Fuel / Petrol',
            in_array($lower, ['maintenance', 'repairs', 'repair'], true) => 'Maintenance',
            in_array($lower, ['salt', 'salt & chemicals'], true) => 'Salt',
            in_array($lower, ['chemical', 'chemicals'], true) => 'Chemicals',
            in_array($lower, ['packing', 'packing & bags', 'packaging'], true) => 'Packing & bags',
            in_array($lower, ['supply', 'supplies', 'other supplies'], true) => 'Supplies',
            in_array($lower, ['depreciation', 'asset depreciation'], true) => 'Depreciation',
            in_array($lower, ['warehouse', 'rent'], true) => 'Warehouse',
            in_array($lower, ['vehicle', 'transport'], true) => 'Vehicle',
            $lower === 'driver' => 'Driver',
            $lower === 'electricity' => 'Electricity',
            in_array($lower, ['other', 'general', 'miscellaneous', ''], true) => 'Miscellaneous',
            default => $raw,
        };
    }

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
        $material = DB::table('material_lots as l')->join('material_items as i', 'i.id', '=', 'l.material_id')->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')->leftJoin('material_movements as m', 'm.lot_id', '=', 'l.id')->where('l.company_id', $company)->whereIn('l.warehouse_id', $ids)->selectRaw('i.id as item_id,i.name,i.kind,i.unit,l.warehouse_id,w.name as warehouse,ROUND(COALESCE(SUM(m.quantity),0),3) as available,ROUND(COALESCE(SUM(m.value_aed),0),2) as value_aed,COALESCE(SUM(CASE WHEN m.reason=\'purchase_cancel\' OR (m.quantity>0 AND m.reason!=\'customer_return\') THEN m.quantity ELSE 0 END),0) as received')->groupBy('i.id', 'i.name', 'i.kind', 'i.unit', 'l.warehouse_id', 'w.name')->get();
        $delivered = DB::table('simple_delivery_lines as x')->join('simple_deliveries as d', 'd.id', '=', 'x.delivery_id')->join('material_lots as l', 'l.id', '=', 'x.lot_id')->where('d.company_id', $company)->whereIn('d.warehouse_id', $ids)->selectRaw('l.material_id,d.warehouse_id,SUM(x.quantity) as quantity')->groupBy('l.material_id', 'd.warehouse_id')->get()->keyBy(fn ($x) => $x->warehouse_id.':'.$x->material_id);
        $rows = [];
        foreach ($material as $m) {
            if ($this->isSupplyItem($m->kind, $m->name)) {
                continue;
            }
            $row = ['key' => 'material:'.$m->item_id, 'item_id' => $m->item_id, 'kind' => 'skin', 'warehouse_id' => $m->warehouse_id, 'warehouse' => $m->warehouse, 'name' => $m->name, 'unit' => $m->unit, 'received' => bcadd((string) $m->received, '0', 3), 'available' => bcadd((string) $m->available, '0', 3), 'delivered' => bcadd((string) ($delivered->get($m->warehouse_id.':'.$m->item_id)?->quantity ?? 0), '0', 3)];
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

    public function collections(Request $r)
    {
        $ops = $this->ops($r, 'operations.view');
        $this->dates($r);
        $r->validate([
            'supplier_id' => ['nullable', 'string', 'max:32', 'regex:/^(?:unassigned|[1-9][0-9]*)$/'],
            'category' => 'nullable|string|max:100',
        ]);
        $ids = $this->warehouses($r);
        $company = $r->user()->company_id;
        $finance = $r->user()->canDo('finance.view');

        $cancelledPurchaseIds = DB::table('simple_events')
            ->where('company_id', $company)
            ->where('source_type', 'purchase')
            ->where('kind', 'cancel')
            ->pluck('source_id')
            ->all();

        $baseQuery = DB::table('material_lots as l')
            ->join('material_items as i', 'i.id', '=', 'l.material_id')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->join('material_movements as m', fn ($j) => $j->on('m.lot_id', '=', 'l.id')->where('m.reason', '=', 'purchase'))
            ->leftJoin('suppliers as s', 's.id', '=', 'l.supplier_id')
            ->leftJoin('simple_purchases as p', 'p.lot_id', '=', 'l.id')
            ->where('l.company_id', $company)
            ->whereIn('l.warehouse_id', $ids)
            ->when($cancelledPurchaseIds, fn ($q) => $q->where(fn ($sub) => $sub->whereNull('p.id')->orWhereNotIn('p.id', $cancelledPurchaseIds)))
            ->select(
                'l.id as lot_id',
                'l.date',
                'l.reference as lot_reference',
                'l.warehouse_id',
                'l.supplier_id',
                'w.name as warehouse',
                's.name as supplier',
                'i.id as item_id',
                'i.name as item_name',
                'i.kind as item_kind',
                'i.unit',
                'p.id as purchase_id',
                'p.pickup_reference',
                'p.invoice_reference',
                'p.supplier_invoice_id',
                'p.unit_price',
                'p.amount as purchase_amount',
                'p.line_note',
                'm.quantity',
                'm.value_aed'
            );

        $allSkinLots = (clone $baseQuery)->get()->filter(fn ($row) => ! $this->isSupplyItem($row->item_kind ?? null, $row->item_name))->values();
        $hasUnassigned = $allSkinLots->contains(fn ($row) => $row->supplier_id === null);

        $supplierMap = DB::table('suppliers')
            ->where('company_id', $company)
            ->where('active', true)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->all();
        foreach ($allSkinLots as $row) {
            if ($row->supplier_id && $row->supplier && ! isset($supplierMap[$row->supplier_id])) {
                $supplierMap[$row->supplier_id] = $row->supplier;
            }
        }
        asort($supplierMap, SORT_NATURAL | SORT_FLAG_CASE);
        $suppliers = [];
        foreach ($supplierMap as $sid => $sname) {
            $suppliers[] = ['id' => (int) $sid, 'name' => $sname];
        }

        $supplierFilter = $r->filled('supplier_id') ? (string) $r->input('supplier_id') : null;
        $categoryFilter = $r->filled('category') ? $this->canonicalSkin((string) $r->input('category')) : null;
        $from = $r->input('from');
        $to = $r->input('to');

        $filteredLots = $allSkinLots->filter(function ($row) use ($from, $to, $supplierFilter, $categoryFilter) {
            if ($from && $row->date < $from) {
                return false;
            }
            if ($to && $row->date > $to) {
                return false;
            }
            if ($supplierFilter === 'unassigned') {
                if ($row->supplier_id !== null) {
                    return false;
                }
            } elseif ($supplierFilter !== null) {
                if ((string) ($row->supplier_id ?? '') !== $supplierFilter) {
                    return false;
                }
            }
            if ($categoryFilter !== null && mb_strtolower($this->canonicalSkin($row->item_name)) !== mb_strtolower($categoryFilter)) {
                return false;
            }

            return true;
        })->values();

        $lotIds = $filteredLots->pluck('lot_id')->unique()->values()->all();
        $lotBalances = $lotIds
            ? DB::table('material_movements')
                ->whereIn('lot_id', $lotIds)
                ->selectRaw('lot_id, ROUND(COALESCE(SUM(quantity),0),3) as available')
                ->groupBy('lot_id')
                ->get()
                ->keyBy('lot_id')
            : collect();

        $invoiceBalanceCache = [];
        $byCategory = [];
        foreach (self::SKIN_CATEGORIES as $skin) {
            $entry = ['name' => $skin, 'unit' => 'piece', 'pieces_in' => '0.000', 'available' => '0.000'];
            if ($finance) {
                $entry['purchase_total'] = '0.00';
                $entry['avg_purchase_price'] = '0.00';
            }
            $byCategory[$skin] = $entry;
        }

        $groups = [];
        foreach ($filteredLots as $row) {
            $cat = $this->canonicalSkin($row->item_name);
            $qty = bcadd((string) $row->quantity, '0', 3);
            $avail = bcadd((string) ($lotBalances->get($row->lot_id)?->available ?? '0'), '0', 3);
            if (bccomp($avail, '0', 3) < 0) {
                $avail = '0.000';
            }
            $val = Decimal::money((string) ($row->purchase_amount ?? $row->value_aed ?? '0'));
            $unitPrice = $row->unit_price !== null
                ? Decimal::money((string) $row->unit_price)
                : (bccomp($qty, '0', 3) > 0 ? bcdiv($val, $qty, 2) : '0.00');

            if (! isset($byCategory[$cat])) {
                $byCategory[$cat] = ['name' => $cat, 'unit' => $row->unit, 'pieces_in' => '0.000', 'available' => '0.000'];
                if ($finance) {
                    $byCategory[$cat]['purchase_total'] = '0.00';
                    $byCategory[$cat]['avg_purchase_price'] = '0.00';
                }
            }
            $byCategory[$cat]['pieces_in'] = bcadd($byCategory[$cat]['pieces_in'], $qty, 3);
            $byCategory[$cat]['available'] = bcadd($byCategory[$cat]['available'], $avail, 3);
            if ($finance) {
                $byCategory[$cat]['purchase_total'] = bcadd($byCategory[$cat]['purchase_total'], $val, 2);
            }

            $itemEntry = [
                'lot_id' => (int) $row->lot_id,
                'reference' => $row->lot_reference,
                'name' => $cat,
                'unit' => $row->unit,
                'quantity' => $qty,
                'available' => $avail,
                'note' => $row->line_note,
            ];
            if ($finance) {
                $itemEntry['unit_price'] = $unitPrice;
                $itemEntry['amount'] = $val;
            }

            $groupKey = $row->pickup_reference ? 'pkp:'.$row->pickup_reference : 'lot:'.$row->lot_id;
            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'id' => (int) ($row->purchase_id ?? $row->lot_id),
                    'sort_id' => (int) $row->lot_id,
                    'reference' => $row->pickup_reference ?: $row->lot_reference,
                    'is_pickup' => (bool) $row->pickup_reference,
                    'date' => $row->date,
                    'warehouse_id' => (int) $row->warehouse_id,
                    'warehouse' => $row->warehouse,
                    'supplier_id' => $row->supplier_id ? (int) $row->supplier_id : null,
                    'supplier' => $row->supplier ?: 'Direct / Unassigned',
                    'invoice_reference' => $row->invoice_reference,
                    'supplier_invoice_id' => $row->supplier_invoice_id ? (int) $row->supplier_invoice_id : null,
                    'items' => [$itemEntry],
                    'categories' => ['Goat' => '0.000', 'Cow' => '0.000', 'Sheep' => '0.000', 'Camel' => '0.000', 'Other' => '0.000'],
                ];
            } else {
                $groups[$groupKey]['items'][] = $itemEntry;
                if ((int) $row->lot_id > $groups[$groupKey]['sort_id']) {
                    $groups[$groupKey]['sort_id'] = (int) $row->lot_id;
                }
            }
            $bucket = in_array($cat, self::SKIN_CATEGORIES, true) ? $cat : 'Other';
            $groups[$groupKey]['categories'][$bucket] = bcadd($groups[$groupKey]['categories'][$bucket], $qty, 3);
        }

        $totalPieces = '0.000';
        $totalAvailable = '0.000';
        $totalAmount = '0.00';
        $totalPaid = '0.00';
        $totalDue = '0.00';
        $seenInvoiceIds = [];

        $rows = [];
        foreach ($groups as $g) {
            $qty = Decimal::sum(array_column($g['items'], 'quantity'), 3);
            $avail = Decimal::sum(array_column($g['items'], 'available'), 3);
            $units = array_values(array_unique(array_column($g['items'], 'unit')));
            $unitLabel = count($units) === 1 ? $units[0] : 'piece';

            $totalPieces = bcadd($totalPieces, $qty, 3);
            $totalAvailable = bcadd($totalAvailable, $avail, 3);

            $out = [
                'id' => $g['id'],
                'source' => 'collection',
                'reference' => $g['reference'],
                'is_pickup' => $g['is_pickup'],
                'date' => $g['date'],
                'warehouse_id' => $g['warehouse_id'],
                'warehouse' => $g['warehouse'],
                'supplier_id' => $g['supplier_id'],
                'supplier' => $g['supplier'],
                'invoice_reference' => $g['invoice_reference'],
                'quantity' => $qty,
                'available' => $avail,
                'unit' => $unitLabel,
                'categories' => $g['categories'],
                'items' => $g['items'],
                '_sort_id' => $g['sort_id'],
            ];

            if ($finance) {
                $amount = Decimal::sum(array_column($g['items'], 'amount'));
                $due = '0.00';
                if ($g['supplier_invoice_id'] && $categoryFilter === null) {
                    $invId = $g['supplier_invoice_id'];
                    if (! isset($invoiceBalanceCache[$invId])) {
                        $invoiceBalanceCache[$invId] = $ops->supplierInvoiceBalance($invId)['outstanding'];
                    }
                    $due = ! isset($seenInvoiceIds[$invId]) ? $invoiceBalanceCache[$invId] : '0.00';
                    $seenInvoiceIds[$invId] = true;
                    if (bccomp($due, $amount, 2) > 0) {
                        $due = $amount;
                    }
                }
                $paid = bcsub($amount, $due, 2);
                $out['amount'] = $amount;
                $out['paid_amount'] = $paid;
                $out['amount_due'] = $due;
                $out['payment_status'] = bccomp($due, '0', 2) <= 0
                    ? 'paid'
                    : (bccomp($paid, '0', 2) > 0 ? 'partial' : 'unpaid');
                $totalAmount = bcadd($totalAmount, $amount, 2);
                $totalPaid = bcadd($totalPaid, $paid, 2);
                $totalDue = bcadd($totalDue, $due, 2);
            }

            $rows[] = $out;
        }

        usort($rows, fn ($a, $b) => strcmp((string) $b['date'], (string) $a['date']) ?: ($b['_sort_id'] <=> $a['_sort_id']));
        foreach ($rows as &$row) {
            unset($row['_sort_id']);
        }
        unset($row);

        if ($finance) {
            foreach ($byCategory as &$cat) {
                $cat['avg_purchase_price'] = bccomp($cat['pieces_in'], '0', 3) > 0
                    ? bcdiv($cat['purchase_total'], $cat['pieces_in'], 2)
                    : '0.00';
            }
            unset($cat);
        }

        $totals = [
            'pickups_count' => count($rows),
            'pieces' => $totalPieces,
            'available' => $totalAvailable,
            'by_category' => array_values($byCategory),
        ];
        if ($finance) {
            $totals['amount'] = $totalAmount;
            $totals['paid_amount'] = $totalPaid;
            $totals['amount_due'] = $totalDue;
        }

        return response()->json([
            'data' => $rows,
            'suppliers' => $suppliers,
            'has_unassigned' => $hasUnassigned,
            'totals' => $totals,
        ]);
    }

    public function supplies(Request $r)
    {
        $this->ops($r, 'operations.view');
        $ids = $this->warehouses($r);
        $company = $r->user()->company_id;
        $finance = $r->user()->canDo('finance.view');
        $material = DB::table('material_lots as l')
            ->join('material_items as i', 'i.id', '=', 'l.material_id')
            ->join('warehouses as w', 'w.id', '=', 'l.warehouse_id')
            ->leftJoin('material_movements as m', 'm.lot_id', '=', 'l.id')
            ->where('l.company_id', $company)
            ->whereIn('l.warehouse_id', $ids)
            ->selectRaw("i.id as item_id, i.name, i.kind, i.unit, l.warehouse_id, w.name as warehouse, ROUND(COALESCE(SUM(m.quantity),0),3) as available, ROUND(COALESCE(SUM(m.value_aed),0),2) as value_aed, COALESCE(SUM(CASE WHEN m.reason='purchase_cancel' OR (m.quantity>0 AND m.reason!='customer_return') THEN m.quantity ELSE 0 END),0) as received, COALESCE(SUM(CASE WHEN m.quantity<0 AND m.reason IN ('stock_usage','stock_loss','processing_issue','material_issue') THEN -m.quantity ELSE 0 END),0) as used")
            ->groupBy('i.id', 'i.name', 'i.kind', 'i.unit', 'l.warehouse_id', 'w.name')
            ->orderBy('i.name')
            ->get();

        $rows = [];
        foreach ($material as $m) {
            if (! $this->isSupplyItem($m->kind, $m->name)) {
                continue;
            }
            $row = [
                'key' => 'material:'.$m->item_id,
                'item_id' => $m->item_id,
                'warehouse_id' => $m->warehouse_id,
                'warehouse' => $m->warehouse,
                'name' => $m->name,
                'kind' => $this->normalizeSupplyKind($m->kind, $m->name),
                'unit' => $m->unit,
                'received' => bcadd((string) $m->received, '0', 3),
                'used' => bcadd((string) $m->used, '0', 3),
                'available' => bcadd((string) $m->available, '0', 3),
            ];
            if ($finance) {
                $row['value_aed'] = Decimal::money((string) $m->value_aed);
            }
            $rows[] = $row;
        }

        return response()->json(['data' => $rows]);
    }

    public function summary(Request $r)
    {
        $this->dates($r);
        $this->ops($r, 'dashboard.view');
        $ids = $this->warehouses($r);
        $company = $r->user()->company_id;
        $finance = $r->user()->canDo('finance.view');
        $result = ['stock' => [], 'finance' => null, 'salary_paid' => null, 'salary_due' => null, 'period' => ['from' => $r->input('from'), 'to' => $r->input('to')], 'category_breakdown' => [], 'facility_breakdown' => [], 'expense_breakdown' => [], 'expense_total' => '0.00'];
        if ($r->user()->canDo('operations.view')) {
            $rows = $this->stock($r)->getData(true)['data'];
            $units = [];
            $onHandByCat = [];
            $valueByCat = [];
            foreach ($rows as $row) {
                $unit = $row['unit'];
                $units[$unit] ??= ['unit' => $unit, 'available' => '0.000', 'delivered' => '0.000'];
                foreach (['available', 'delivered'] as $key) {
                    $units[$unit][$key] = bcadd($units[$unit][$key], (string) $row[$key], 3);
                }
                if (str_starts_with((string) $row['key'], 'material:')) {
                    $cat = $this->canonicalSkin($row['name']);
                    $onHandByCat[$cat] = bcadd($onHandByCat[$cat] ?? '0.000', (string) $row['available'], 3);
                    if ($finance) {
                        $valueByCat[$cat] = bcadd($valueByCat[$cat] ?? '0.00', (string) ($row['value_aed'] ?? '0.00'), 2);
                    }
                }
            }
            $result['stock'] = array_values($units);

            $cancelledPurchaseIds = DB::table('simple_events')->where('company_id', $company)->where('source_type', 'purchase')->where('kind', 'cancel')->pluck('source_id')->all();
            $purchaseRows = $this->inDates(
                DB::table('material_lots as l')
                    ->join('material_items as i', 'i.id', '=', 'l.material_id')
                    ->join('material_movements as m', fn ($j) => $j->on('m.lot_id', '=', 'l.id')->where('m.reason', '=', 'purchase'))
                    ->leftJoin('suppliers as s', 's.id', '=', 'l.supplier_id')
                    ->leftJoin('simple_purchases as p', 'p.lot_id', '=', 'l.id')
                    ->where('l.company_id', $company)
                    ->whereIn('l.warehouse_id', $ids)
                    ->when($cancelledPurchaseIds, fn ($q) => $q->where(fn ($sub) => $sub->whereNull('p.id')->orWhereNotIn('p.id', $cancelledPurchaseIds)))
                    ->select('l.id as lot_id', 'l.date', 'l.supplier_id', 's.name as supplier', 'i.name as item_name', 'i.kind as item_kind', 'i.unit', 'p.invoice_reference', 'm.quantity', 'm.value_aed'),
                $r,
                'l.date'
            )->get();

            $cats = [];
            $ensureCat = function (string $name, string $unit = 'piece') use (&$cats, $finance, $onHandByCat, $valueByCat) {
                if (! isset($cats[$name])) {
                    $entry = ['name' => $name, 'unit' => $unit, 'pieces_in' => '0.000', 'pieces_out' => '0.000', 'on_hand' => $onHandByCat[$name] ?? '0.000'];
                    if ($finance) {
                        $entry['purchase_total'] = '0.00';
                        $entry['avg_purchase_price'] = '0.00';
                        $entry['sales_total'] = '0.00';
                        $entry['avg_sale_price'] = '0.00';
                        $entry['cogs'] = '0.00';
                        $entry['gross_profit'] = '0.00';
                        $entry['stock_value'] = $valueByCat[$name] ?? '0.00';
                    }
                    $cats[$name] = $entry;
                }
            };
            foreach (self::SKIN_CATEGORIES as $skin) {
                $ensureCat($skin, 'piece');
            }
            foreach (array_keys($onHandByCat) as $catName) {
                $ensureCat($catName, 'piece');
            }

            $pickupLotGroup = [];
            foreach (DB::table('simple_events')->where('company_id', $company)->where('source_type', 'supplier')->where('kind', 'pickup')->get() as $pe) {
                $payload = json_decode($pe->payload, true);
                foreach ($payload['lot_ids'] ?? [] as $lid) {
                    $pickupLotGroup[(int) $lid] = 'pickup-'.$pe->id;
                }
            }

            $facilities = [];
            $seenPickups = [];
            foreach ($purchaseRows as $pr) {
                if ($this->isSupplyItem($pr->item_kind ?? null, $pr->item_name)) {
                    continue;
                }
                $cat = $this->canonicalSkin($pr->item_name);
                $ensureCat($cat, $pr->unit);
                $qty = bcadd((string) $pr->quantity, '0', 3);
                $val = Decimal::money((string) $pr->value_aed);
                $cats[$cat]['pieces_in'] = bcadd($cats[$cat]['pieces_in'], $qty, 3);
                if ($finance) {
                    $cats[$cat]['purchase_total'] = bcadd($cats[$cat]['purchase_total'], $val, 2);
                }
                $fid = (int) ($pr->supplier_id ?? 0);
                if (! isset($facilities[$fid])) {
                    $facilities[$fid] = ['supplier_id' => $fid ?: null, 'facility' => $pr->supplier ?? 'Unassigned facility', 'pickups_count' => 0, 'pieces_in' => '0.000', 'categories' => ['Goat' => '0.000', 'Cow' => '0.000', 'Sheep' => '0.000', 'Camel' => '0.000', 'Other' => '0.000']];
                    if ($finance) {
                        $facilities[$fid]['purchase_total'] = '0.00';
                    }
                }
                $pickupGroup = $pickupLotGroup[(int) $pr->lot_id] ?? ($fid.':'.$pr->date.':'.($pr->invoice_reference ?: 'lot-'.$pr->lot_id));
                if (! isset($seenPickups[$pickupGroup])) {
                    $seenPickups[$pickupGroup] = true;
                    $facilities[$fid]['pickups_count']++;
                }
                $facilities[$fid]['pieces_in'] = bcadd($facilities[$fid]['pieces_in'], $qty, 3);
                $bucket = in_array($cat, self::SKIN_CATEGORIES, true) ? $cat : 'Other';
                $facilities[$fid]['categories'][$bucket] = bcadd($facilities[$fid]['categories'][$bucket], $qty, 3);
                if ($finance) {
                    $facilities[$fid]['purchase_total'] = bcadd($facilities[$fid]['purchase_total'], $val, 2);
                }
            }

            $deliveryRows = $this->inDates(
                DB::table('simple_deliveries as d')
                    ->where('d.company_id', $company)
                    ->whereIn('d.warehouse_id', $ids)
                    ->select('d.id', 'd.sale_amount'),
                $r,
                'd.date'
            )->get();
            if ($deliveryRows->isNotEmpty()) {
                $dIds = $deliveryRows->pluck('id')->all();
                $dLines = DB::table('simple_delivery_lines as x')
                    ->leftJoin('material_lots as l', 'l.id', '=', 'x.lot_id')
                    ->leftJoin('material_items as i', 'i.id', '=', 'l.material_id')
                    ->leftJoin('inventory_batches as b', 'b.id', '=', 'x.batch_id')
                    ->leftJoin('species as sp', 'sp.id', '=', 'b.species_id')
                    ->whereIn('x.delivery_id', $dIds)
                    ->select('x.id', 'x.delivery_id', 'x.quantity', 'x.cost', 'x.sale_amount', 'i.name as item_name', 'i.unit', 'sp.name as species_name')
                    ->get();
                $lineIds = $dLines->pluck('id')->all();
                $retByLine = $lineIds ? DB::table('simple_return_lines')->whereIn('delivery_line_id', $lineIds)->selectRaw('delivery_line_id, COALESCE(SUM(quantity),0) as quantity, COALESCE(SUM(cost),0) as cost')->groupBy('delivery_line_id')->get()->keyBy('delivery_line_id') : collect();
                $creditEvents = DB::table('simple_events')->where('source_type', 'delivery')->whereIn('source_id', $dIds)->get()->groupBy('source_id');
                $linesByDelivery = $dLines->groupBy('delivery_id');

                foreach ($deliveryRows as $del) {
                    $credit = '0.00';
                    foreach ($creditEvents->get($del->id, collect()) as $ce) {
                        $payload = json_decode($ce->payload, true);
                        $credit = bcadd($credit, (string) ($payload['credit'] ?? '0'), 2);
                    }
                    $netSale = bcsub((string) $del->sale_amount, $credit, 2);
                    $catQtyInDelivery = [];
                    $catCostInDelivery = [];
                    $catExplicitSale = [];
                    $catUnit = [];
                    $totalNetQty = '0.000';
                    $hasExplicitLineSales = true;
                    $sumExplicitSale = '0.00';
                    foreach ($linesByDelivery->get($del->id, collect()) as $dl) {
                        $ret = $retByLine->get($dl->id);
                        $nq = bcsub((string) $dl->quantity, (string) ($ret?->quantity ?? '0'), 3);
                        $nc = bcsub((string) $dl->cost, (string) ($ret?->cost ?? '0'), 2);
                        $rawCat = $dl->item_name ?? $dl->species_name ?? 'Other';
                        $cat = $this->canonicalSkin($rawCat);
                        $catUnit[$cat] = $dl->unit ?? 'piece';
                        $catQtyInDelivery[$cat] = bcadd($catQtyInDelivery[$cat] ?? '0.000', $nq, 3);
                        $catCostInDelivery[$cat] = bcadd($catCostInDelivery[$cat] ?? '0.00', $nc, 2);
                        $totalNetQty = bcadd($totalNetQty, $nq, 3);
                        if ($dl->sale_amount === null) {
                            $hasExplicitLineSales = false;
                        } else {
                            $lineNetSale = bccomp($nq, '0', 3) <= 0
                                ? '0.00'
                                : (bccomp($nq, (string) $dl->quantity, 3) === 0
                                    ? Decimal::money((string) $dl->sale_amount)
                                    : Decimal::ratio((string) $dl->sale_amount, $nq, (string) $dl->quantity));
                            $catExplicitSale[$cat] = bcadd($catExplicitSale[$cat] ?? '0.00', $lineNetSale, 2);
                            $sumExplicitSale = bcadd($sumExplicitSale, $lineNetSale, 2);
                        }
                    }
                    $catNames = array_keys($catQtyInDelivery);
                    $lastCatIdx = count($catNames) - 1;
                    $allocatedSoFar = '0.00';
                    foreach ($catNames as $idx => $cat) {
                        $cq = $catQtyInDelivery[$cat];
                        $ensureCat($cat, $catUnit[$cat] ?? 'piece');
                        $cats[$cat]['pieces_out'] = bcadd($cats[$cat]['pieces_out'], $cq, 3);
                        if ($finance) {
                            $cats[$cat]['cogs'] = bcadd($cats[$cat]['cogs'], $catCostInDelivery[$cat], 2);
                            if (bccomp($netSale, '0', 2) !== 0) {
                                if ($hasExplicitLineSales && bccomp($sumExplicitSale, '0', 2) > 0) {
                                    $allocSale = $idx === $lastCatIdx
                                        ? bcsub($netSale, $allocatedSoFar, 2)
                                        : (bccomp($sumExplicitSale, $netSale, 2) === 0
                                            ? $catExplicitSale[$cat]
                                            : Decimal::ratio($netSale, $catExplicitSale[$cat], $sumExplicitSale));
                                    $allocatedSoFar = bcadd($allocatedSoFar, $allocSale, 2);
                                    $cats[$cat]['sales_total'] = bcadd($cats[$cat]['sales_total'], $allocSale, 2);
                                } elseif (bccomp($totalNetQty, '0', 3) > 0) {
                                    $allocSale = $idx === $lastCatIdx
                                        ? bcsub($netSale, $allocatedSoFar, 2)
                                        : Decimal::ratio($netSale, $cq, $totalNetQty);
                                    $allocatedSoFar = bcadd($allocatedSoFar, $allocSale, 2);
                                    $cats[$cat]['sales_total'] = bcadd($cats[$cat]['sales_total'], $allocSale, 2);
                                }
                            }
                        }
                    }
                }
            }

            if ($finance) {
                foreach ($cats as &$cat) {
                    $cat['avg_purchase_price'] = bccomp($cat['pieces_in'], '0', 3) > 0 ? bcdiv($cat['purchase_total'], $cat['pieces_in'], 2) : '0.00';
                    $cat['avg_sale_price'] = bccomp($cat['pieces_out'], '0', 3) > 0 ? bcdiv($cat['sales_total'], $cat['pieces_out'], 2) : '0.00';
                    $cat['gross_profit'] = bcsub($cat['sales_total'], $cat['cogs'], 2);
                }
                unset($cat);
            }
            $result['category_breakdown'] = array_values($cats);
            $result['facility_breakdown'] = array_values($facilities);
        }
        if ($finance) {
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

            $expBuckets = [];
            foreach (['Warehouse', 'Vehicle', 'Driver', 'Fuel / Petrol', 'Maintenance', 'Salt', 'Salaries', 'Miscellaneous'] as $coreExp) {
                $expBuckets[$coreExp] = ['category' => $coreExp, 'count' => 0, 'amount' => '0.00'];
            }
            $expenseTotal = '0.00';
            foreach ($this->expenses($r)->getData(true)['data'] as $exp) {
                if (! empty($exp['cancelled'])) {
                    continue;
                }
                $bucket = $this->normalizeExpenseCategory($exp['category'] ?? null, ! empty($exp['employee_id']));
                $expBuckets[$bucket] ??= ['category' => $bucket, 'count' => 0, 'amount' => '0.00'];
                $expBuckets[$bucket]['count']++;
                $expBuckets[$bucket]['amount'] = bcadd($expBuckets[$bucket]['amount'], Decimal::money((string) $exp['amount']), 2);
                $expenseTotal = bcadd($expenseTotal, Decimal::money((string) $exp['amount']), 2);
            }
            $result['expense_breakdown'] = array_values($expBuckets);
            $result['expense_total'] = $expenseTotal;
        }
        if ($r->user()->canDo('hr.view')) {
            $salary = $this->salaries($r)->getData(true)['data'];
            $result['salary_paid'] = Decimal::sum(array_column($salary, 'paid'));
            $result['salary_due'] = Decimal::sum(array_column($salary, 'payable'));
        }

        return response()->json($result);
    }

    private function createLotReceipt(Operations $ops, Request $r, int $warehouseId, string $date, ?int $supplierId, string $name, string $unit, string $quantity, string $totalCost, ?int $fundingId, ?string $invoiceRef, ?string $dueOn, ?int $invoiceId, string $suffix = '', ?string $pickupRef = null, ?string $unitPrice = null, ?string $lineNote = null, ?int $existingJournalId = null, bool $useSharedJournal = false, string $kind = 'skin'): array
    {
        $name = $this->canonicalSkin($name);
        $item = DB::table('material_items')->where('company_id', $r->user()->company_id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        $ops->fail($item && ($item->unit !== $unit || ! $item->active), 'unit', 'Use the existing item’s unit, or choose a different item name.');
        $ops->fail($unit === 'piece' && bccomp($quantity, bcadd($quantity, '0', 0), 3) !== 0, 'quantity', 'Pieces must be whole numbers.');
        $itemId = $item?->id ?? $ops->insert('material_items', ['name' => $name, 'unit' => $unit, 'kind' => $kind, 'reorder_level' => '0', 'active' => true]);
        $j = $useSharedJournal ? $existingJournalId : $ops->journal('simple_stock_in'.$suffix, $date, 'Stock received: '.$name, $warehouseId, $ops->pair($ops->account('materials'), $ops->funding($fundingId), $totalCost));
        $id = $ops->insert('material_lots', ['warehouse_id' => $warehouseId, 'supplier_id' => $supplierId, 'material_id' => $itemId, 'reference' => Numbering::next($r->user()->company_id, 'STK'), 'date' => $date, 'journal_entry_id' => $j]);
        DB::table('material_movements')->insert(['company_id' => $r->user()->company_id, 'lot_id' => $id, 'quantity' => $quantity, 'value_aed' => $totalCost, 'reason' => 'purchase', 'created_by' => $r->user()->id, 'created_at' => now()]);
        if ($invoiceId && bccomp($totalCost, '0', 2) > 0) {
            DB::table('supplier_invoice_matches')->insert(['invoice_id' => $invoiceId, 'material_lot_id' => $id, 'amount' => $totalCost]);
        }
        $computedUnitPrice = $unitPrice !== null && $unitPrice !== '' ? Decimal::money($unitPrice) : (bccomp($quantity, '0', 3) > 0 ? bcdiv($totalCost, $quantity, 2) : '0.00');
        $purchaseId = $ops->insert('simple_purchases', ['warehouse_id' => $warehouseId, 'lot_id' => $id, 'supplier_invoice_id' => $invoiceId, 'invoice_reference' => $invoiceRef, 'pickup_reference' => $pickupRef, 'due_on' => $dueOn, 'funding_account_id' => $fundingId, 'amount' => $totalCost, 'unit_price' => $computedUnitPrice, 'line_note' => $lineNote, 'created_by' => $r->user()->id]);
        Audit::record('stock_received', 'material_lots', $id);

        return ['lot_id' => $id, 'purchase_id' => $purchaseId];
    }

    private function receiveLot(Request $r, string $namespace, string $defaultKind)
    {
        $ops = $this->ops($r, 'operations.manage');
        $d = $r->validate([
            ...$this->common(),
            'supplier_id' => 'nullable|integer',
            'invoice_reference' => 'nullable|string|max:100',
            'due_on' => 'nullable|date_format:Y-m-d|after_or_equal:date',
            'name' => 'required|string|max:255',
            'kind' => 'nullable|in:skin,salt,chemical,packing,supply,other',
            'unit' => 'required|in:piece,kg,bag,litre',
            'quantity' => 'required|numeric|gt:0|max:99999999|decimal:0,3',
            'unit_price' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/'],
            'total_cost' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/', 'numeric', 'min:0'],
            'funding_account_id' => 'nullable|integer',
        ]);
        $d['warehouse_id'] = (int) $d['warehouse_id'];
        if (($d['total_cost'] ?? null) === null || $d['total_cost'] === '') {
            $d['total_cost'] = ! empty($d['unit_price']) ? Decimal::multiply($d['unit_price'], (string) $d['quantity']) : '0.00';
        }
        $resolvedKind = $d['kind'] ?? null;
        if (! $resolvedKind || $resolvedKind === 'other') {
            $resolvedKind = $defaultKind === 'supply'
                ? $this->normalizeSupplyKind(null, $d['name'])
                : ($this->isSupplyItem('other', $d['name']) ? $this->normalizeSupplyKind(null, $d['name']) : 'skin');
        }

        return response()->json($ops->execute($namespace, $d, function () use ($ops, $d, $r, $resolvedKind) {
            $ops->warehouse($d['warehouse_id']);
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
            $invoice = null;
            if (! $funding && bccomp($d['total_cost'], '0', 2) > 0) {
                $invoice = $ops->insert('supplier_invoices', ['warehouse_id' => $d['warehouse_id'], 'supplier_id' => $supplier, 'reference' => $d['invoice_reference'], 'date' => $d['date'], 'due_on' => $d['due_on'] ?? $d['date'], 'amount' => $d['total_cost']]);
            }
            $created = $this->createLotReceipt($ops, $r, $d['warehouse_id'], $d['date'], $supplier ? (int) $supplier : null, $d['name'], $d['unit'], (string) $d['quantity'], (string) $d['total_cost'], $funding ? (int) $funding : null, $d['invoice_reference'] ?? null, $d['due_on'] ?? null, $invoice, '', null, $d['unit_price'] ?? null, null, null, false, $resolvedKind);

            return ['id' => $created['lot_id'], 'purchase_id' => $created['purchase_id']];
        }), 201);
    }

    public function receive(Request $r)
    {
        return $this->receiveLot($r, 'simple:receive', 'skin');
    }

    public function receiveSupply(Request $r)
    {
        $r->validate(['kind' => 'required|in:salt,chemical,packing,supply']);

        return $this->receiveLot($r, 'simple:receive-supply', 'supply');
    }

    public function pickup(Request $r)
    {
        $ops = $this->ops($r, 'operations.manage');
        $d = $r->validate([
            ...$this->common(),
            'supplier_id' => 'required|integer',
            'invoice_reference' => 'nullable|string|max:100',
            'due_on' => 'nullable|date_format:Y-m-d|after_or_equal:date',
            'funding_account_id' => 'nullable|integer',
            'paid_amount' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/', 'numeric', 'min:0'],
            'items' => 'required|array|min:1|max:50',
            'items.*.name' => 'required|string|max:255',
            'items.*.unit' => 'sometimes|in:piece,kg,bag,litre',
            'items.*.quantity' => 'required|numeric|gt:0|max:99999999|decimal:0,3',
            'items.*.unit_price' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/'],
            'items.*.total_cost' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/', 'numeric', 'min:0'],
            'items.*.note' => 'nullable|string|max:255',
        ]);
        $d['warehouse_id'] = (int) $d['warehouse_id'];

        return response()->json($ops->execute('simple:pickup', $d, function () use ($ops, $d, $r) {
            $ops->warehouse($d['warehouse_id']);
            $partner = $ops->row('suppliers', (int) $d['supplier_id']);
            $ops->fail(! $partner->active, 'supplier_id', 'Choose an active facility / slaughterhouse.');
            $funding = $d['funding_account_id'] ?? null;

            $normalized = [];
            foreach ($d['items'] as $item) {
                $qty = (string) $item['quantity'];
                $unitPrice = $item['unit_price'] ?? null;
                $lineTotal = ($item['total_cost'] ?? null) !== null && $item['total_cost'] !== ''
                    ? Decimal::money((string) $item['total_cost'])
                    : (! empty($unitPrice) ? Decimal::multiply($unitPrice, $qty) : '0.00');
                $lineUnitPrice = ($unitPrice !== null && $unitPrice !== '')
                    ? Decimal::money($unitPrice)
                    : (bccomp($qty, '0', 3) > 0 ? bcdiv($lineTotal, $qty, 2) : '0.00');
                $note = isset($item['note']) && trim((string) $item['note']) !== '' ? trim((string) $item['note']) : null;
                $normalized[] = [
                    'name' => trim((string) $item['name']),
                    'unit' => $item['unit'] ?? 'piece',
                    'quantity' => $qty,
                    'unit_price' => $lineUnitPrice,
                    'total_cost' => $lineTotal,
                    'note' => $note,
                ];
            }

            $grandTotal = Decimal::sum(array_column($normalized, 'total_cost'));
            if ($funding || bccomp($grandTotal, '0', 2) > 0) {
                abort_unless($r->user()->canDo('finance.post'), 403);
            }

            $hasPaidAmount = array_key_exists('paid_amount', $d) && $d['paid_amount'] !== null && $d['paid_amount'] !== '';
            $paidNow = $hasPaidAmount
                ? Decimal::money((string) $d['paid_amount'])
                : ($funding && bccomp($grandTotal, '0', 2) > 0 ? $grandTotal : '0.00');
            $ops->fail(bccomp($paidNow, $grandTotal, 2) > 0, 'paid_amount', 'Paid amount cannot exceed the total pickup cost.');
            $ops->fail(bccomp($paidNow, '0', 2) > 0 && empty($funding), 'funding_account_id', 'Select cash or bank.');

            $invoiceRefInput = isset($d['invoice_reference']) && trim((string) $d['invoice_reference']) !== '' ? trim((string) $d['invoice_reference']) : null;
            if ($invoiceRefInput !== null) {
                $ops->fail(DB::table('simple_purchases as p')->join('material_lots as l', 'l.id', '=', 'p.lot_id')->where('p.company_id', $r->user()->company_id)->where('l.supplier_id', $partner->id)->where('p.invoice_reference', $invoiceRefInput)->exists() || DB::table('supplier_invoices')->where('company_id', $r->user()->company_id)->where('supplier_id', $partner->id)->where('reference', $invoiceRefInput)->exists(), 'invoice_reference', 'This supplier invoice is already recorded.');
            }

            $pickupRef = Numbering::next($r->user()->company_id, 'PKP');
            $fullyPaid = bccomp($grandTotal, '0', 2) > 0 && bccomp($paidNow, $grandTotal, 2) === 0;
            $hasCredit = bccomp($grandTotal, '0', 2) > 0 && bccomp($paidNow, $grandTotal, 2) < 0;

            $invoice = null;
            $journalId = null;
            $lineFundingId = null;

            if ($hasCredit) {
                $effectiveInvoiceRef = $invoiceRefInput ?? $pickupRef;
                $invoice = $ops->insert('supplier_invoices', ['warehouse_id' => $d['warehouse_id'], 'supplier_id' => $partner->id, 'reference' => $effectiveInvoiceRef, 'date' => $d['date'], 'due_on' => $d['due_on'] ?? $d['date'], 'amount' => $grandTotal]);
                $journalId = $ops->journal('simple_pickup', $d['date'], 'Facility pickup '.$pickupRef.' · '.$partner->name, $d['warehouse_id'], $ops->pair($ops->account('materials'), $ops->account('payable'), $grandTotal));
                if (bccomp($paidNow, '0', 2) > 0) {
                    $payJournal = $ops->journal('simple_pickup_payment', $d['date'], 'Initial payment for '.$pickupRef, $d['warehouse_id'], $ops->pair($ops->account('payable'), $ops->funding((int) $funding), $paidNow));
                    $paymentId = $ops->insert('supplier_payments', ['warehouse_id' => $d['warehouse_id'], 'invoice_id' => $invoice, 'date' => $d['date'], 'amount' => $paidNow, 'funding_account_id' => (int) $funding, 'journal_entry_id' => $payJournal]);
                    Audit::record('supplier_paid', 'supplier_payments', $paymentId);
                }
            } elseif ($fullyPaid) {
                $lineFundingId = (int) $funding;
                $journalId = $ops->journal('simple_pickup', $d['date'], 'Facility pickup '.$pickupRef.' · '.$partner->name, $d['warehouse_id'], $ops->pair($ops->account('materials'), $ops->funding($lineFundingId), $grandTotal));
            }

            $ids = [];
            $firstPurchaseId = null;
            foreach ($normalized as $idx => $item) {
                $created = $this->createLotReceipt(
                    $ops,
                    $r,
                    $d['warehouse_id'],
                    $d['date'],
                    $partner->id,
                    $item['name'],
                    $item['unit'],
                    $item['quantity'],
                    $item['total_cost'],
                    $lineFundingId,
                    $invoiceRefInput,
                    $d['due_on'] ?? null,
                    $invoice,
                    '_'.$idx,
                    $pickupRef,
                    $item['unit_price'],
                    $item['note'],
                    $journalId,
                    true,
                );
                $ids[] = $created['lot_id'];
                $firstPurchaseId ??= $created['purchase_id'];
            }
            $ops->insert('simple_events', ['kind' => 'pickup', 'source_type' => 'supplier', 'source_id' => $partner->id, 'warehouse_id' => $d['warehouse_id'], 'date' => $d['date'], 'reason' => 'Facility pickup '.$pickupRef.': '.$partner->name, 'payload' => json_encode(['pickup_reference' => $pickupRef, 'lot_ids' => $ids, 'total_cost' => $grandTotal, 'paid_amount' => $paidNow]), 'journal_entry_id' => $journalId, 'created_by' => $r->user()->id]);

            return ['reference' => $pickupRef, 'count' => count($ids), 'ids' => $ids, 'purchase_id' => $firstPurchaseId, 'total_cost' => $grandTotal, 'paid_amount' => $paidNow, 'amount_due' => bcsub($grandTotal, $paidNow, 2)];
        }), 201);
    }

    public function deliver(Request $r)
    {
        $ops = $this->ops($r, 'operations.manage');
        $d = $r->validate([
            ...$this->common(),
            'stock_key' => ['required_without:items', 'nullable', 'string', 'regex:/^(material|batch):[1-9][0-9]*$/'],
            'quantity' => 'required_without:items|nullable|numeric|gt:0|max:99999999|decimal:0,3',
            'weight_kg' => 'nullable|numeric|gt:0|max:99999999|decimal:0,3',
            'sale_amount' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/', 'numeric', 'min:0'],
            'paid' => 'sometimes|boolean',
            'paid_amount' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/', 'numeric', 'min:0'],
            'items' => 'required_without:stock_key|nullable|array|min:1|max:50',
            'items.*.stock_key' => ['required', 'string', 'regex:/^(material|batch):[1-9][0-9]*$/'],
            'items.*.quantity' => 'required|numeric|gt:0|max:99999999|decimal:0,3',
            'items.*.weight_kg' => 'nullable|numeric|gt:0|max:99999999|decimal:0,3',
            'items.*.unit_sale_price' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/'],
            'items.*.sale_amount' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/', 'numeric', 'min:0'],
            'items.*.note' => 'nullable|string|max:255',
            'customer_id' => 'nullable|integer',
            'destination' => 'required|string|max:255',
            'notes' => 'nullable|string|max:2000',
            'funding_account_id' => 'nullable|integer',
        ]);
        $d['warehouse_id'] = (int) $d['warehouse_id'];

        return response()->json($ops->execute('simple:deliver', $d, function () use ($ops, $d, $r) {
            $w = $d['warehouse_id'];
            $ops->warehouse($w);
            if (! empty($d['customer_id'])) {
                $partner = $ops->row('customers', (int) $d['customer_id']);
                $ops->fail(! $partner->active, 'customer_id', 'Choose an active customer.');
            }

            $requestItems = $d['items'] ?? [[
                'stock_key' => $d['stock_key'],
                'quantity' => $d['quantity'],
                'weight_kg' => $d['weight_kg'] ?? null,
                'sale_amount' => $d['sale_amount'] ?? '0.00',
            ]];

            $lines = [];
            $totalCost = '0.00';
            $totalSale = '0.00';
            $cogsByAccount = [];

            foreach ($requestItems as $itemIdx => $reqItem) {
                [$kind, $source] = explode(':', $reqItem['stock_key']);
                $reqQty = bcadd((string) $reqItem['quantity'], '0', 3);
                $lineSale = ($reqItem['sale_amount'] ?? null) !== null && $reqItem['sale_amount'] !== ''
                    ? Decimal::money((string) $reqItem['sale_amount'])
                    : (! empty($reqItem['unit_sale_price']) ? Decimal::multiply((string) $reqItem['unit_sale_price'], $reqQty) : '0.00');
                $lineUnitSale = ($reqItem['unit_sale_price'] ?? null) !== null && $reqItem['unit_sale_price'] !== ''
                    ? Decimal::money((string) $reqItem['unit_sale_price'])
                    : (bccomp($reqQty, '0', 3) > 0 ? bcdiv($lineSale, $reqQty, 2) : '0.00');
                $lineNote = isset($reqItem['note']) && trim((string) $reqItem['note']) !== '' ? trim((string) $reqItem['note']) : null;
                $totalSale = bcadd($totalSale, $lineSale, 2);

                if ($kind === 'batch') {
                    $b = $ops->row('inventory_batches', (int) $source);
                    $ops->fail($d['date'] < substr($b->received_at, 0, 10), 'date', 'Delivery cannot precede receiving.');
                    $ops->fail($b->warehouse_id !== $w, 'stock_key', 'Select stock from this warehouse.');
                    $ops->fail(bccomp($reqQty, bcadd($reqQty, '0', 0), 3) !== 0, 'quantity', 'Pieces must be whole numbers.');
                    $ops->fail(empty($reqItem['weight_kg']), 'weight_kg', 'Confirm the delivered weight for this existing batch.');
                    $cost = $ops->take($b->id, (int) $reqQty, (string) $reqItem['weight_kg'], 'simple_delivery', 'delivery_'.$itemIdx);
                    $account = $ops->account($b->status === 'raw' ? 'raw_inventory' : 'finished_inventory');
                    $cogsByAccount[$account] = bcadd($cogsByAccount[$account] ?? '0.00', $cost, 2);
                    $totalCost = bcadd($totalCost, $cost, 2);
                    $lines[] = [
                        'batch_id' => $b->id,
                        'quantity' => $reqQty,
                        'weight_kg' => $reqItem['weight_kg'],
                        'cost' => $cost,
                        'sale_amount' => $lineSale,
                        'unit_sale_price' => $lineUnitSale,
                        'line_note' => $lineNote,
                    ];
                } else {
                    $item = $ops->row('material_items', (int) $source);
                    $ops->fail($this->isSupplyItem($item->kind, $item->name), 'stock_key', 'Warehouse supplies cannot be delivered as customer sales. Record usage on the Supplies page instead.');
                    $remaining = $reqQty;
                    $ops->fail($item->unit === 'piece' && bccomp($remaining, bcadd($remaining, '0', 0), 3) !== 0, 'quantity', 'Pieces must be whole numbers.');
                    $lots = DB::table('material_lots')->where('company_id', $r->user()->company_id)->where('warehouse_id', $w)->where('material_id', $item->id)->orderBy('date')->orderBy('id')->get();
                    $itemLotLines = [];
                    foreach ($lots as $lot) {
                        if (bccomp($remaining, '0', 3) <= 0) {
                            break;
                        }
                        $balance = Operations::materialBalance($lot->id);
                        if (bccomp((string) $balance->quantity, '0', 3) <= 0) {
                            continue;
                        }
                        $ops->fail($d['date'] < $lot->date, 'date', 'Delivery cannot precede receiving.');
                        $qty = bccomp($remaining, (string) $balance->quantity, 3) >= 0 ? (string) $balance->quantity : $remaining;
                        $value = bccomp($qty, (string) $balance->quantity, 3) === 0 ? (string) $balance->value_aed : Decimal::ratio((string) $balance->value_aed, $qty, $balance->quantity);
                        DB::table('material_movements')->insert(['company_id' => $r->user()->company_id, 'lot_id' => $lot->id, 'quantity' => bcsub('0', $qty, 3), 'value_aed' => bcsub('0', $value, 2), 'reason' => 'simple_delivery', 'created_by' => $r->user()->id, 'created_at' => now()]);
                        $itemLotLines[] = ['lot_id' => $lot->id, 'quantity' => $qty, 'cost' => $value];
                        $totalCost = bcadd($totalCost, $value, 2);
                        $account = $ops->account('materials');
                        $cogsByAccount[$account] = bcadd($cogsByAccount[$account] ?? '0.00', $value, 2);
                        $remaining = bcsub($remaining, $qty, 3);
                    }
                    $ops->fail(bccomp($remaining, '0', 3) > 0, 'quantity', 'Not enough stock available.');
                    $allocSaleSoFar = '0.00';
                    $lastLotIdx = count($itemLotLines) - 1;
                    foreach ($itemLotLines as $lotIdx => $lotLine) {
                        $partSale = $lotIdx === $lastLotIdx
                            ? bcsub($lineSale, $allocSaleSoFar, 2)
                            : Decimal::ratio($lineSale, $lotLine['quantity'], $reqQty);
                        $allocSaleSoFar = bcadd($allocSaleSoFar, $partSale, 2);
                        $lines[] = [
                            ...$lotLine,
                            'sale_amount' => $partSale,
                            'unit_sale_price' => $lineUnitSale,
                            'line_note' => $lineNote,
                        ];
                    }
                }
            }

            $hasPaidAmount = array_key_exists('paid_amount', $d) && $d['paid_amount'] !== null && $d['paid_amount'] !== '';
            $paidNow = $hasPaidAmount
                ? Decimal::money((string) $d['paid_amount'])
                : (($d['paid'] ?? false) && bccomp($totalSale, '0', 2) > 0 ? $totalSale : '0.00');
            $ops->fail(bccomp($paidNow, $totalSale, 2) > 0, 'paid_amount', 'Payment received cannot exceed total sale amount.');

            $id = $ops->insert('simple_deliveries', ['warehouse_id' => $w, 'reference' => Numbering::next($r->user()->company_id, 'DEL'), 'date' => $d['date'], 'customer_id' => $d['customer_id'] ?? null, 'destination' => $d['destination'], 'notes' => $d['notes'] ?? null, 'sale_amount' => $totalSale, 'stock_cost' => $totalCost, 'created_by' => $r->user()->id]);
            foreach ($lines as $line) {
                DB::table('simple_delivery_lines')->insert(['delivery_id' => $id, ...$line]);
            }
            if (bccomp($totalCost, '0', 2) > 0) {
                $cogsJournalLines = [['account_id' => $ops->account('cogs'), 'debit' => $totalCost, 'credit' => '0']];
                foreach ($cogsByAccount as $accId => $amt) {
                    if (bccomp($amt, '0', 2) > 0) {
                        $cogsJournalLines[] = ['account_id' => (int) $accId, 'debit' => '0', 'credit' => $amt];
                    }
                }
                $ops->journal('simple_delivery_stock', $d['date'], 'Stock delivered #'.$id, $w, $cogsJournalLines);
            }
            if (bccomp($totalSale, '0', 2) > 0) {
                abort_unless($r->user()->canDo('finance.post'), 403);
                $ops->journal('simple_delivery_sale', $d['date'], 'Sale on delivery #'.$id, $w, $ops->pair($ops->account('receivable'), $ops->account('sales'), $totalSale));
                if (bccomp($paidNow, '0', 2) > 0) {
                    $this->receipt($ops, $r, $id, ['date' => $d['date'], 'amount' => $paidNow, 'funding_account_id' => $d['funding_account_id'] ?? null]);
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
            $deliveryReturns = DB::table('simple_return_lines as r')->join('simple_delivery_lines as x', 'x.id', '=', 'r.delivery_line_id')->whereIn('x.delivery_id', $deliveryIds)->selectRaw('x.delivery_id, COALESCE(SUM(r.quantity),0) as quantity, COALESCE(SUM(r.cost),0) as cost')->groupBy('x.delivery_id')->get()->keyBy('delivery_id');
            $customerIds = $simpleDeliveries->pluck('customer_id')->filter()->unique()->values()->all();
            $customerNames = $customerIds ? DB::table('customers')->whereIn('id', $customerIds)->pluck('name', 'id') : collect();
            foreach ($simpleDeliveries as $d) {
                $lines = $deliveryLines->get($d->id, collect());
                $d->items = $lines->map(fn ($l) => [
                    'name' => $l->name ?? $l->batch,
                    'quantity' => (string) $l->quantity,
                    'unit' => $l->unit ?? 'piece',
                    'unit_sale_price' => $l->unit_sale_price !== null ? Decimal::money((string) $l->unit_sale_price) : null,
                    'sale_amount' => $l->sale_amount !== null ? Decimal::money((string) $l->sale_amount) : null,
                    'note' => $l->line_note,
                ]);
                $d->source = 'simple';
                $d->sale_amount = Decimal::money((string) $d->sale_amount);
                $d->customer = $d->customer_id ? $customerNames->get($d->customer_id) : null;
                $d->cancelled = $this->cancelled('delivery', $d->id);
                $ret = $deliveryReturns->get($d->id);
                $origQty = Decimal::sum($lines->pluck('quantity')->all(), 3);
                $netQty = bcsub($origQty, (string) ($ret?->quantity ?? '0'), 3);
                $netCost = bcsub((string) $d->stock_cost, (string) ($ret?->cost ?? '0'), 2);
                $money = $this->deliveryMoney($d);
                $d->quantity_total = $netQty;
                $d->net_stock_cost = $netCost;
                $d->paid_amount = $money['paid'];
                $d->amount_due = $money['due'];
                $d->credited = $money['credit'];
                $d->net_sale = $money['net_sale'];
                $d->unit_sale_price = bccomp($netQty, '0', 3) > 0 ? bcdiv($money['net_sale'], $netQty, 2) : '0.00';
                $d->gross_profit = bcsub($money['net_sale'], $netCost, 2);
                if (! $finance) {
                    unset($d->sale_amount,$d->stock_cost,$d->net_stock_cost,$d->paid_amount,$d->amount_due,$d->credited,$d->net_sale,$d->unit_sale_price,$d->gross_profit);
                    $d->items = $d->items->map(fn ($item) => ['name' => $item['name'], 'quantity' => $item['quantity'], 'unit' => $item['unit'], 'note' => $item['note']]);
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
        $simpleDelIds = array_map(fn ($x) => $x->id, array_filter($rows, fn ($x) => ($x->source ?? '') === 'simple'));
        $delFileCounts = ListRecordFilesAction::countsFor($r->user()->company_id, 'delivery', $simpleDelIds);
        foreach ($rows as $x) {
            $x->files_count = ($x->source ?? '') === 'simple' ? ($delFileCounts[$x->id] ?? 0) : 0;
        }

        return response()->json(['data' => $rows]);
    }

    public function expenses(Request $r)
    {
        $this->ops($r, 'finance.view');
        $ids = $this->warehouses($r);
        $rows = DB::table('operation_costs as c')->leftJoin('warehouses as w', 'w.id', '=', 'c.warehouse_id')->where('c.company_id', $r->user()->company_id)->whereIn('c.warehouse_id', $ids)->select('c.id', 'c.warehouse_id', 'c.employee_id', 'c.trip_id', 'c.processing_id', 'c.container_id', 'c.bill_id', 'c.journal_entry_id', 'c.reference', 'c.date', 'c.description', 'c.paid_by_name', 'c.category', 'c.amount', 'w.name as warehouse')->get()->all();
        foreach ($rows as $x) {
            $x->source = 'expense';
            $x->category = $this->normalizeExpenseCategory($x->category, ! empty($x->employee_id));
            $x->cancelled = $this->cancelled('expense', $x->id) || DB::table('work_entries as w')->join('simple_events as e', 'e.source_id', '=', 'w.id')->where('w.cost_id', $x->id)->where('e.source_type', 'work')->where('e.kind', 'cancel')->exists();
            $x->can_cancel = ! $x->employee_id && ! $x->trip_id && ! $x->processing_id && ! $x->container_id && ! $x->bill_id;
        }
        foreach (DB::table('expenses as e')->join('journal_entries as j', 'j.id', '=', 'e.journal_entry_id')->leftJoin('warehouses as w', 'w.id', '=', 'j.warehouse_id')->where('e.company_id', $r->user()->company_id)->where(fn ($q) => $q->whereIn('j.warehouse_id', $ids)->when($r->user()->isSuperAdmin() && ! $r->filled('warehouse_id'), fn ($q) => $q->orWhereNull('j.warehouse_id')))->select('e.id', 'e.journal_entry_id', 'j.date', 'e.description', 'e.amount', 'w.name as warehouse')->get() as $e) {
            $e->reference = 'EXP-'.$e->id;
            $e->category = 'General';
            $e->paid_by_name = null;
            $e->source = 'legacy-expense';
            $e->can_cancel = false;
            $e->cancelled = false;
            $rows[] = $e;
        }
        $usageEvents = DB::table('simple_events as ev')
            ->join('material_items as i', 'i.id', '=', 'ev.source_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'ev.warehouse_id')
            ->leftJoin('journal_entries as j', 'j.id', '=', 'ev.journal_entry_id')
            ->where('ev.company_id', $r->user()->company_id)
            ->where('ev.source_type', 'material')
            ->where('ev.kind', 'usage')
            ->whereIn('ev.warehouse_id', $ids)
            ->select('ev.id', 'ev.warehouse_id', 'ev.journal_entry_id', 'ev.date', 'ev.reason', 'ev.payload', 'i.name as item_name', 'i.kind as item_kind', 'i.unit as item_unit', 'w.name as warehouse', 'j.reference as journal_reference')
            ->get();
        foreach ($usageEvents as $ev) {
            $payload = json_decode((string) $ev->payload, true) ?: [];
            $cost = Decimal::money((string) ($payload['cost'] ?? '0'));
            if (bccomp($cost, '0', 2) <= 0) {
                continue;
            }
            $qtyRaw = bcadd((string) ($payload['quantity'] ?? '0'), '0', 3);
            $qtyClean = rtrim(rtrim($qtyRaw, '0'), '.') ?: '0';
            $unitLabel = $ev->item_unit === 'piece' ? ($qtyClean === '1' ? 'piece' : 'pieces') : (string) $ev->item_unit;
            $reason = trim((string) ($ev->reason ?? ''));
            $summaryText = 'Used '.$qtyClean.' '.$unitLabel.' '.$ev->item_name;
            $description = $reason !== '' ? $summaryText.' · '.$reason : $summaryText;
            $category = $this->isSupplyItem($ev->item_kind, $ev->item_name)
                ? $this->supplyExpenseCategory($ev->item_kind, $ev->item_name)
                : 'Warehouse';
            $rows[] = (object) [
                'id' => $ev->id,
                'warehouse_id' => $ev->warehouse_id,
                'employee_id' => null,
                'journal_entry_id' => $ev->journal_entry_id,
                'reference' => $ev->journal_reference ?: 'SUP-USE-'.$ev->id,
                'date' => $ev->date,
                'description' => mb_substr($description, 0, 255),
                'paid_by_name' => null,
                'category' => $category,
                'amount' => $cost,
                'warehouse' => $ev->warehouse,
                'source' => 'supply-usage',
                'supply_name' => $ev->item_name,
                'supply_quantity' => $qtyClean,
                'supply_unit' => $unitLabel,
                'cancelled' => false,
                'can_cancel' => false,
            ];
        }
        $cancelledDeprIds = DB::table('simple_events')
            ->where('company_id', $r->user()->company_id)
            ->where('source_type', 'asset-depreciation')
            ->where('kind', 'cancel')
            ->pluck('source_id')
            ->all();
        $cancelledDeprLookup = array_flip($cancelledDeprIds);
        $deprEvents = DB::table('simple_events as ev')
            ->leftJoin('company_assets as a', 'a.id', '=', 'ev.source_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'ev.warehouse_id')
            ->leftJoin('journal_entries as j', 'j.id', '=', 'ev.journal_entry_id')
            ->where('ev.company_id', $r->user()->company_id)
            ->where('ev.source_type', 'asset')
            ->where('ev.kind', 'asset-depreciation')
            ->where(function ($q) use ($ids, $r) {
                $q->whereIn('ev.warehouse_id', $ids);
                if ($r->user()->isSuperAdmin() && ! $r->filled('warehouse_id')) {
                    $q->orWhereNull('ev.warehouse_id');
                }
            })
            ->select('ev.id', 'ev.warehouse_id', 'ev.journal_entry_id', 'ev.date', 'ev.reason', 'ev.payload', 'a.name as asset_name', 'a.reference as asset_reference', 'w.name as warehouse', 'j.reference as journal_reference')
            ->get();
        foreach ($deprEvents as $ev) {
            $payload = json_decode((string) $ev->payload, true) ?: [];
            $amount = Decimal::money((string) ($payload['amount'] ?? '0'));
            if (bccomp($amount, '0', 2) <= 0) {
                continue;
            }
            $assetName = $ev->asset_name ?: ($payload['asset_name'] ?? 'Fixed asset');
            $period = ! empty($payload['period_month']) ? ' ('.$payload['period_month'].')' : '';
            $reason = trim((string) ($payload['notes'] ?? $ev->reason ?? ''));
            $desc = 'Depreciation: '.$assetName.$period.($reason !== '' ? ' · '.$reason : '');
            $rows[] = (object) [
                'id' => $ev->id,
                'warehouse_id' => $ev->warehouse_id,
                'employee_id' => null,
                'journal_entry_id' => $ev->journal_entry_id,
                'reference' => $ev->journal_reference ?: 'DEP-'.$ev->id,
                'date' => $ev->date,
                'description' => mb_substr($desc, 0, 255),
                'paid_by_name' => null,
                'category' => 'Depreciation',
                'amount' => $amount,
                'warehouse' => $ev->warehouse ?: 'Company-wide',
                'source' => 'asset-depreciation',
                'cancelled' => isset($cancelledDeprLookup[$ev->id]),
                'can_cancel' => false,
            ];
        }
        $jIds = array_values(array_unique(array_filter(array_map(fn ($x) => $x->journal_entry_id ?? null, $rows))));
        $payAccounts = $jIds ? DB::table('journal_entry_lines as l')
            ->join('accounts as a', 'a.id', '=', 'l.account_id')
            ->whereIn('l.journal_entry_id', $jIds)
            ->where('l.credit', '>', 0)
            ->select('l.journal_entry_id', 'a.name', 'a.system_key')
            ->get()
            ->groupBy('journal_entry_id') : collect();
        $expIds = array_values(array_map(fn ($x) => $x->id, array_filter($rows, fn ($x) => $x->source === 'expense')));
        $cancelledExpPayIds = DB::table('simple_events')
            ->where('company_id', $r->user()->company_id)
            ->where('source_type', 'expense-payment')
            ->where('kind', 'cancel')
            ->select('source_id');
        $expPayments = $expIds ? DB::table('simple_events')
            ->where('company_id', $r->user()->company_id)
            ->where('source_type', 'expense')
            ->where('kind', 'expense-payment')
            ->whereIn('source_id', $expIds)
            ->whereNotIn('id', $cancelledExpPayIds)
            ->orderBy('id')
            ->get()
            ->groupBy('source_id') : collect();
        foreach ($rows as $x) {
            $creditLines = $x->journal_entry_id ? $payAccounts->get($x->journal_entry_id, collect()) : collect();
            $creditKeys = $creditLines->pluck('system_key')->filter();
            $isCredit = $x->source === 'expense' && $x->can_cancel && $creditKeys->contains('payable');
            $x->is_credit = $isCredit;
            if ($isCredit) {
                $payments = $expPayments->get($x->id, collect());
                $paid = '0.00';
                $settlementAccounts = [];
                $settlementPayers = [];
                foreach ($payments as $ev) {
                    $payload = json_decode($ev->payload, true) ?: [];
                    $paid = bcadd($paid, Decimal::money((string) ($payload['amount'] ?? '0')), 2);
                    if (! empty($payload['account'])) {
                        $settlementAccounts[] = $payload['account'];
                    }
                    if (! empty($payload['paid_by_name'])) {
                        $settlementPayers[] = $payload['paid_by_name'];
                    }
                }
                $x->paid_amount = $x->cancelled ? '0.00' : $paid;
                $due = $x->cancelled ? '0.00' : bcsub(Decimal::money((string) $x->amount), $paid, 2);
                $x->amount_due = bccomp($due, '0', 2) > 0 ? $due : '0.00';
                $uniqueAccounts = array_values(array_unique($settlementAccounts));
                $x->payment_account = $uniqueAccounts ? implode(', ', $uniqueAccounts) : 'Accounts payable (Unpaid)';
                if (empty($x->paid_by_name)) {
                    $uniquePayers = array_values(array_unique($settlementPayers));
                    $x->paid_by_name = $uniquePayers ? implode(', ', $uniquePayers) : null;
                }
            } else {
                $x->paid_amount = $x->cancelled ? '0.00' : Decimal::money((string) $x->amount);
                $x->amount_due = '0.00';
                $x->payment_account = $x->source === 'supply-usage'
                    ? 'Supplies inventory'
                    : ($x->source === 'asset-depreciation'
                        ? 'Fixed asset depreciation (Non-cash)'
                        : ($creditLines->isNotEmpty()
                            ? $creditLines->pluck('name')->unique()->implode(', ')
                            : null));
            }
        }
        $this->dates($r);
        $rows = array_values(array_filter($rows, fn ($x) => (! $r->filled('from') || $x->date >= $r->input('from')) && (! $r->filled('to') || $x->date <= $r->input('to'))));
        usort($rows, fn ($a, $b) => strcmp((string) ($b->date ?? ''), (string) ($a->date ?? '')));
        $expFileIds = array_map(fn ($x) => $x->id, array_filter($rows, fn ($x) => ($x->source ?? '') === 'expense'));
        $expFileCounts = ListRecordFilesAction::countsFor($r->user()->company_id, 'expense', $expFileIds);
        foreach ($rows as $x) {
            $x->files_count = ($x->source ?? '') === 'expense' ? ($expFileCounts[$x->id] ?? 0) : 0;
        }

        return response()->json(['data' => $rows]);
    }

    public function expense(Request $r)
    {
        $ops = $this->ops($r, 'finance.post');
        $d = $r->validate([...$this->common(), 'category' => 'required|string|max:100', 'description' => 'required|string|max:255', 'vendor' => 'nullable|string|max:120', 'receipt_reference' => 'nullable|string|max:80', 'paid_by_name' => 'nullable|string|max:120', 'amount' => $this->money(true), 'funding_account_id' => 'nullable|integer']);
        $d['warehouse_id'] = (int) $d['warehouse_id'];
        $d['paid_by_name'] = isset($d['paid_by_name']) && trim((string) $d['paid_by_name']) !== ''
            ? trim((string) $d['paid_by_name'])
            : null;
        $parts = array_filter([
            trim((string) $d['description']),
            ! empty($d['vendor']) ? trim((string) $d['vendor']) : null,
            ! empty($d['receipt_reference']) ? 'Ref '.trim((string) $d['receipt_reference']) : null,
        ]);
        $d['description'] = mb_substr(implode(' · ', $parts), 0, 255);
        unset($d['vendor'], $d['receipt_reference']);

        return response()->json($ops->execute('simple:expense', $d, fn () => $ops->cost($d)), 201);
    }

    public function updateExpense(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.post');
        $expense = $ops->row('operation_costs', $id);
        $ops->warehouse((int) $expense->warehouse_id);
        $ops->fail($this->cancelled('expense', $id), 'expense', 'Cancelled expenses cannot be edited.');
        $ops->fail(
            (bool) ($expense->employee_id || $expense->trip_id || $expense->processing_id || $expense->container_id || $expense->bill_id),
            'expense',
            'Only standalone warehouse expenses can be edited here.'
        );

        $d = $r->validate([
            'category' => 'required|string|max:100',
            'description' => 'required|string|max:255',
            'paid_by_name' => 'nullable|string|max:120',
        ]);

        $paidBy = isset($d['paid_by_name']) && trim((string) $d['paid_by_name']) !== ''
            ? trim((string) $d['paid_by_name'])
            : null;

        DB::table('operation_costs')
            ->where('company_id', $r->user()->company_id)
            ->where('id', $id)
            ->update([
                'category' => trim($d['category']),
                'description' => trim($d['description']),
                'paid_by_name' => $paidBy,
                'updated_at' => now(),
            ]);

        Audit::record('expense_updated', 'operation_costs', $id, [
            'category' => trim($d['category']),
            'paid_by_name' => $paidBy,
        ]);

        return response()->json(['id' => $id]);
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
            $rows[] = ['id' => $e->id, 'name' => $e->name, 'job_title' => $e->job_title, 'notes' => $e->notes, 'warehouse' => $e->warehouse, 'warehouse_id' => $e->warehouse_id, 'payment_basis' => $e->payment_basis, 'rate' => Decimal::money((string) $e->rate), 'phone' => $e->phone, 'active' => (bool) $e->active, 'accrued' => $accrued, 'paid' => Decimal::money($wagesPaid), 'deductions' => $deductions, 'payable' => $payable, 'advances' => $advance];
        }
        $empFileCounts = ListRecordFilesAction::countsFor($r->user()->company_id, 'employee', array_column($rows, 'id'));
        foreach ($rows as &$row) {
            $row['files_count'] = $empFileCounts[$row['id']] ?? 0;
        }
        unset($row);

        return response()->json(['data' => $rows]);
    }

    public function salary(Request $r)
    {
        $ops = $this->ops($r, 'hr.pay');
        $d = $r->validate([...$this->common(), 'employee_id' => 'required|integer', 'kind' => 'required|in:salary,payment,advance,advance_recovery', 'salary_amount' => $this->money(), 'paid_amount' => $this->money(), 'funding_account_id' => 'nullable|integer']);
        $d['warehouse_id'] = (int) $d['warehouse_id'];
        $d['employee_id'] = (int) $d['employee_id'];

        return response()->json($ops->execute('simple:salary', $d, function () use ($ops, $d) {
            $e = $ops->row('employees', $d['employee_id']);
            $ops->warehouse($d['warehouse_id']);
            $ops->fail($e->warehouse_id !== $d['warehouse_id'] || ! $e->active, 'employee_id', 'Choose an active employee in this warehouse.');
            $result = [];
            if ($d['kind'] === 'advance') {
                $ops->fail(bccomp($d['paid_amount'], '0', 2) <= 0, 'paid_amount', 'Enter an advance amount.');
                $ops->fail(empty($d['funding_account_id']), 'funding_account_id', 'Select cash or bank.');

                return $ops->employeePayment([...$d, 'kind' => 'advance', 'amount' => $d['paid_amount']]);
            }
            if ($d['kind'] === 'advance_recovery') {
                $ops->fail(bccomp($d['paid_amount'], '0', 2) <= 0, 'paid_amount', 'Enter an advance deduction amount.');

                return $ops->employeePayment([...$d, 'kind' => 'advance_recovery', 'amount' => $d['paid_amount']]);
            }
            if ($d['kind'] === 'payment') {
                $ops->fail(bccomp($d['paid_amount'], '0', 2) <= 0, 'paid_amount', 'Enter a payment amount.');
                $ops->fail(empty($d['funding_account_id']), 'funding_account_id', 'Select cash or bank.');

                return $ops->employeePayment([...$d, 'kind' => 'wages', 'amount' => $d['paid_amount']]);
            }
            $month = substr($d['date'], 0, 7);
            $has = DB::table('work_entries')->whereNotIn('id', DB::table('simple_events')->where('kind', 'cancel')->where('source_type', 'work')->select('source_id'))->where('employee_id', $e->id)->where('warehouse_id', $e->warehouse_id)->where('basis', 'monthly')->whereBetween('date', [$month.'-01', Carbon::parse($d['date'])->endOfMonth()->toDateString()])->exists();
            if (! $has) {
                $ops->fail(bccomp($d['salary_amount'], '0', 2) <= 0, 'salary_amount', 'Enter the salary for this month.');
                $result['work_id'] = $ops->work([...$d, 'job_type' => 'Salary', 'basis' => 'monthly', 'quantity' => '1', 'rate' => $d['salary_amount']])['id'];
            }
            if (bccomp($d['paid_amount'], '0', 2) > 0) {
                $ops->fail(empty($d['funding_account_id']), 'funding_account_id', 'Select cash or bank.');
                $result['payment_id'] = $ops->employeePayment([...$d, 'kind' => 'wages', 'amount' => $d['paid_amount']])['id'];
            }
            $ops->fail(! $result, 'salary_amount', 'This month’s salary is already recorded. Enter a payment amount to pay the balance.');

            return $result;
        }), 201);
    }
}
