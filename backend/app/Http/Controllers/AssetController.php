<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use App\Services\Decimal;
use App\Services\Numbering;
use App\Services\Operations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AssetController extends Controller
{
    public const CATEGORIES = [
        'Vehicles',
        'Machinery & Equipment',
        'Warehouse Fixtures',
        'Cold Storage & Processing',
        'Furniture',
        'IT & Electronics',
        'Land & Building',
        'Other',
    ];

    public const STATUSES = ['active', 'maintenance', 'disposed'];

    public const ACQUISITION_MODES = ['paid', 'credit', 'existing'];

    private function money(bool $positive = false): array
    {
        return ['required', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/', 'numeric', $positive ? 'gt:0' : 'min:0'];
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

    private function ops(Request $r, string $permission): Operations
    {
        abort_unless($r->user()->company_id && $r->user()->canDo($permission), 403);

        return new Operations($r->user());
    }

    public function index(Request $r)
    {
        abort_unless($r->user()->company_id && ($r->user()->canDo('operations.view') || $r->user()->canDo('finance.view')), 403);
        $r->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'category' => 'nullable|string|max:80',
            'status' => 'nullable|in:active,maintenance,disposed',
        ]);
        $ids = $this->warehouses($r);
        $company = $r->user()->company_id;
        $finance = $r->user()->canDo('finance.view');

        $raw = DB::table('company_assets as a')
            ->leftJoin('warehouses as w', 'w.id', '=', 'a.warehouse_id')
            ->leftJoin('accounts as fa', 'fa.id', '=', 'a.funding_account_id')
            ->where('a.company_id', $company)
            ->where(function ($q) use ($ids, $r) {
                $q->whereIn('a.warehouse_id', $ids);
                if (! $r->filled('warehouse_id')) {
                    $q->orWhereNull('a.warehouse_id');
                }
            })
            ->when($r->filled('from'), fn ($q) => $q->where('a.purchase_date', '>=', $r->input('from')))
            ->when($r->filled('to'), fn ($q) => $q->where('a.purchase_date', '<=', $r->input('to')))
            ->when($r->filled('category'), fn ($q) => $q->where('a.category', $r->input('category')))
            ->when($r->filled('status'), fn ($q) => $q->where('a.status', $r->input('status')))
            ->select('a.*', 'w.name as warehouse', 'fa.name as funding_account')
            ->orderByDesc('a.purchase_date')
            ->orderByDesc('a.id')
            ->get();

        $assetIds = $raw->pluck('id')->all();
        $cancelledIds = $assetIds
            ? DB::table('simple_events')
                ->where('company_id', $company)
                ->where('source_type', 'asset')
                ->where('kind', 'cancel')
                ->whereIn('source_id', $assetIds)
                ->pluck('source_id')
                ->all()
            : [];
        $cancelledLookup = array_flip($cancelledIds);

        $cancelledPayIds = DB::table('simple_events')
            ->where('company_id', $company)
            ->where('source_type', 'asset-payment')
            ->where('kind', 'cancel')
            ->select('source_id');
        $paymentsByAsset = $assetIds
            ? DB::table('simple_events')
                ->where('company_id', $company)
                ->where('source_type', 'asset')
                ->where('kind', 'asset-payment')
                ->whereIn('source_id', $assetIds)
                ->whereNotIn('id', $cancelledPayIds)
                ->orderBy('id')
                ->get()
                ->groupBy('source_id')
            : collect();

        $rows = [];
        $totalCount = 0;
        $totalUnits = 0;
        $totalCost = '0.00';
        $totalValue = '0.00';
        $totalDue = '0.00';
        $byCategory = [];

        foreach ($raw as $a) {
            $isCancelled = isset($cancelledLookup[$a->id]);
            $cost = Decimal::money((string) $a->purchase_cost);
            $val = Decimal::money((string) $a->current_value);
            $isCredit = $a->acquisition_mode === 'credit';

            if ($isCredit) {
                $paid = '0.00';
                $accounts = [];
                foreach ($paymentsByAsset->get($a->id, collect()) as $ev) {
                    $p = json_decode((string) $ev->payload, true) ?: [];
                    $paid = bcadd($paid, Decimal::money((string) ($p['amount'] ?? '0')), 2);
                    if (! empty($p['account'])) {
                        $accounts[] = $p['account'];
                    }
                }
                $paidAmount = $isCancelled ? '0.00' : $paid;
                $due = $isCancelled ? '0.00' : bcsub($cost, $paid, 2);
                $amountDue = bccomp($due, '0', 2) > 0 ? $due : '0.00';
                $uniqueAccounts = array_values(array_unique($accounts));
                $paymentAccount = $uniqueAccounts ? implode(', ', $uniqueAccounts) : 'Accounts payable (Unpaid)';
            } elseif ($a->acquisition_mode === 'existing') {
                $paidAmount = $isCancelled ? '0.00' : $cost;
                $amountDue = '0.00';
                $paymentAccount = 'Owner capital (Already owned)';
            } else {
                $paidAmount = $isCancelled ? '0.00' : $cost;
                $amountDue = '0.00';
                $paymentAccount = $a->funding_account ?: 'Cash / Bank';
            }

            $item = [
                'id' => (int) $a->id,
                'source' => 'asset',
                'reference' => $a->reference,
                'name' => $a->name,
                'category' => $a->category,
                'warehouse_id' => $a->warehouse_id ? (int) $a->warehouse_id : null,
                'warehouse' => $a->warehouse ?: 'Company-wide',
                'purchase_date' => $a->purchase_date,
                'quantity' => (int) $a->quantity,
                'acquisition_mode' => $a->acquisition_mode,
                'vendor' => $a->vendor,
                'serial_number' => $a->serial_number,
                'location' => $a->location,
                'status' => $a->status,
                'notes' => $a->notes,
                'cancelled' => $isCancelled,
                'can_cancel' => ! $isCancelled,
            ];

            if ($finance) {
                $item['purchase_cost'] = $cost;
                $item['current_value'] = $val;
                $item['paid_amount'] = $paidAmount;
                $item['amount_due'] = $amountDue;
                $item['payment_account'] = $paymentAccount;
                $item['is_credit'] = $isCredit;
            }

            $rows[] = $item;

            if (! $isCancelled) {
                $totalCount++;
                $totalUnits += (int) $a->quantity;
                if ($finance) {
                    $totalCost = bcadd($totalCost, $cost, 2);
                    $totalValue = bcadd($totalValue, $val, 2);
                    $totalDue = bcadd($totalDue, $amountDue, 2);
                }
                if (! isset($byCategory[$a->category])) {
                    $byCategory[$a->category] = ['category' => $a->category, 'count' => 0, 'units' => 0, 'value' => '0.00'];
                }
                $byCategory[$a->category]['count']++;
                $byCategory[$a->category]['units'] += (int) $a->quantity;
                if ($finance) {
                    $byCategory[$a->category]['value'] = bcadd($byCategory[$a->category]['value'], $val, 2);
                }
            }
        }

        $summary = [
            'count' => $totalCount,
            'units' => $totalUnits,
            'by_category' => array_values($byCategory),
        ];
        if ($finance) {
            $summary['total_cost'] = $totalCost;
            $summary['total_value'] = $totalValue;
            $summary['total_due'] = $totalDue;
        }

        return response()->json([
            'data' => $rows,
            'summary' => $summary,
            'categories' => self::CATEGORIES,
        ]);
    }

    public function store(Request $r)
    {
        $ops = $this->ops($r, 'finance.post');
        $d = $r->validate([
            'idempotency_key' => 'required|uuid',
            'date' => 'required|date_format:Y-m-d',
            'warehouse_id' => 'nullable|integer',
            'name' => 'required|string|max:255',
            'category' => 'required|string|max:80',
            'quantity' => 'nullable|integer|min:1|max:100000',
            'purchase_cost' => $this->money(true),
            'current_value' => ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/', 'numeric', 'min:0'],
            'acquisition_mode' => 'required|in:paid,credit,existing',
            'funding_account_id' => 'nullable|integer',
            'vendor' => 'nullable|string|max:150',
            'serial_number' => 'nullable|string|max:120',
            'location' => 'nullable|string|max:150',
            'status' => 'nullable|in:active,maintenance,disposed',
            'notes' => 'nullable|string|max:2000',
        ]);

        return response()->json($ops->execute('simple:asset', $d, function () use ($r, $ops, $d) {
            $warehouseId = ! empty($d['warehouse_id']) ? (int) $d['warehouse_id'] : null;
            if ($warehouseId !== null) {
                $ops->warehouse($warehouseId);
            } else {
                abort_unless($r->user()->isSuperAdmin(), 403, 'Select your assigned warehouse.');
            }

            $cost = Decimal::money((string) $d['purchase_cost']);
            $currentValue = isset($d['current_value']) && $d['current_value'] !== ''
                ? Decimal::money((string) $d['current_value'])
                : $cost;
            $mode = $d['acquisition_mode'];
            $fundingId = null;

            if ($mode === 'paid') {
                $ops->fail(empty($d['funding_account_id']), 'funding_account_id', 'Select the cash or bank account used to pay for this asset.');
                $fundingId = $ops->funding((int) $d['funding_account_id']);
                $creditAccount = $fundingId;
            } elseif ($mode === 'credit') {
                $creditAccount = $ops->account('payable');
            } else {
                $creditAccount = $ops->account('owner_capital');
            }

            $reference = Numbering::next($r->user()->company_id, 'AST');
            $journalId = $ops->journal(
                'company_asset',
                $d['date'],
                'Asset recorded: '.$d['name'].' ('.$reference.')',
                $warehouseId,
                $ops->pair($ops->account('equipment'), $creditAccount, $cost)
            );

            $id = $ops->insert('company_assets', [
                'warehouse_id' => $warehouseId,
                'reference' => $reference,
                'name' => trim($d['name']),
                'category' => trim($d['category']),
                'purchase_date' => $d['date'],
                'quantity' => (int) ($d['quantity'] ?? 1),
                'purchase_cost' => $cost,
                'current_value' => $currentValue,
                'acquisition_mode' => $mode,
                'vendor' => isset($d['vendor']) && trim((string) $d['vendor']) !== '' ? trim((string) $d['vendor']) : null,
                'serial_number' => isset($d['serial_number']) && trim((string) $d['serial_number']) !== '' ? trim((string) $d['serial_number']) : null,
                'location' => isset($d['location']) && trim((string) $d['location']) !== '' ? trim((string) $d['location']) : null,
                'status' => $d['status'] ?? 'active',
                'funding_account_id' => $fundingId,
                'journal_entry_id' => $journalId,
                'notes' => isset($d['notes']) && trim((string) $d['notes']) !== '' ? trim((string) $d['notes']) : null,
                'created_by' => $r->user()->id,
            ]);

            Audit::record('asset_created', 'company_assets', $id, ['reference' => $reference, 'cost' => $cost, 'mode' => $mode]);

            return ['id' => $id, 'reference' => $reference];
        }), 201);
    }

    public function update(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.post');
        $asset = $ops->row('company_assets', $id);
        if ($asset->warehouse_id) {
            $ops->warehouse((int) $asset->warehouse_id);
        } else {
            abort_unless($r->user()->isSuperAdmin(), 403);
        }
        $isCancelled = DB::table('simple_events')
            ->where('company_id', $r->user()->company_id)
            ->where('source_type', 'asset')
            ->where('source_id', $id)
            ->where('kind', 'cancel')
            ->exists();
        $ops->fail($isCancelled, 'asset', 'Cancelled assets cannot be edited.');

        $d = $r->validate([
            'name' => 'required|string|max:255',
            'category' => 'required|string|max:80',
            'warehouse_id' => 'nullable|integer',
            'quantity' => 'required|integer|min:1|max:100000',
            'current_value' => $this->money(false),
            'status' => 'required|in:active,maintenance,disposed',
            'vendor' => 'nullable|string|max:150',
            'serial_number' => 'nullable|string|max:120',
            'location' => 'nullable|string|max:150',
            'notes' => 'nullable|string|max:2000',
        ]);

        $warehouseId = ! empty($d['warehouse_id']) ? (int) $d['warehouse_id'] : null;
        if ($warehouseId !== null) {
            $ops->warehouse($warehouseId);
        } else {
            abort_unless($r->user()->isSuperAdmin(), 403, 'Select your assigned warehouse.');
        }

        DB::table('company_assets')
            ->where('company_id', $r->user()->company_id)
            ->where('id', $id)
            ->update([
                'name' => trim($d['name']),
                'category' => trim($d['category']),
                'warehouse_id' => $warehouseId,
                'quantity' => (int) $d['quantity'],
                'current_value' => Decimal::money((string) $d['current_value']),
                'status' => $d['status'],
                'vendor' => isset($d['vendor']) && trim((string) $d['vendor']) !== '' ? trim((string) $d['vendor']) : null,
                'serial_number' => isset($d['serial_number']) && trim((string) $d['serial_number']) !== '' ? trim((string) $d['serial_number']) : null,
                'location' => isset($d['location']) && trim((string) $d['location']) !== '' ? trim((string) $d['location']) : null,
                'notes' => isset($d['notes']) && trim((string) $d['notes']) !== '' ? trim((string) $d['notes']) : null,
                'updated_at' => now(),
            ]);

        Audit::record('asset_updated', 'company_assets', $id, ['status' => $d['status'], 'current_value' => Decimal::money((string) $d['current_value'])]);

        return response()->json(['id' => $id]);
    }

    public function settle(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.post');
        $d = $r->validate([
            'idempotency_key' => 'required|uuid',
            'date' => 'required|date_format:Y-m-d',
            'amount' => $this->money(true),
            'funding_account_id' => 'required|integer',
        ]);

        return response()->json($ops->execute('simple:asset-payment:'.$id, $d, function () use ($r, $ops, $id, $d) {
            $asset = $ops->row('company_assets', $id);
            if ($asset->warehouse_id) {
                $ops->warehouse((int) $asset->warehouse_id);
            } else {
                abort_unless($r->user()->isSuperAdmin(), 403);
            }
            $isCancelled = DB::table('simple_events')
                ->where('company_id', $r->user()->company_id)
                ->where('source_type', 'asset')
                ->where('source_id', $id)
                ->where('kind', 'cancel')
                ->exists();
            $ops->fail($isCancelled, 'asset', 'This asset is cancelled.');
            $ops->fail($asset->acquisition_mode !== 'credit', 'asset', 'This asset was not recorded on credit.');
            $ops->fail($d['date'] < $asset->purchase_date, 'date', 'Payment cannot precede the purchase date.');

            $cancelledPayIds = DB::table('simple_events')
                ->where('company_id', $r->user()->company_id)
                ->where('source_type', 'asset-payment')
                ->where('kind', 'cancel')
                ->select('source_id');
            $payments = DB::table('simple_events')
                ->where('company_id', $r->user()->company_id)
                ->where('source_type', 'asset')
                ->where('kind', 'asset-payment')
                ->where('source_id', $id)
                ->whereNotIn('id', $cancelledPayIds)
                ->get();
            $paid = '0.00';
            foreach ($payments as $ev) {
                $p = json_decode((string) $ev->payload, true) ?: [];
                $paid = bcadd($paid, Decimal::money((string) ($p['amount'] ?? '0')), 2);
            }
            $due = bcsub(Decimal::money((string) $asset->purchase_cost), $paid, 2);
            $ops->fail(bccomp($due, '0', 2) <= 0, 'asset', 'This asset is already fully paid.');
            $ops->fail(bccomp($d['amount'], $due, 2) > 0, 'amount', 'Payment exceeds the amount due.');

            $fundingId = $ops->funding((int) $d['funding_account_id']);
            $accountName = DB::table('accounts')->where('id', $fundingId)->value('name');
            $j = $ops->journal(
                'asset_payment',
                $d['date'],
                'Payment for asset '.$asset->reference.' ('.$asset->name.')',
                $asset->warehouse_id ? (int) $asset->warehouse_id : null,
                $ops->pair($ops->account('payable'), $fundingId, $d['amount'])
            );

            $eventId = $ops->insert('simple_events', [
                'kind' => 'asset-payment',
                'source_type' => 'asset',
                'source_id' => $id,
                'warehouse_id' => $asset->warehouse_id ? (int) $asset->warehouse_id : null,
                'date' => $d['date'],
                'reason' => 'Asset payment for '.$asset->reference,
                'payload' => json_encode(['amount' => Decimal::money((string) $d['amount']), 'funding_account_id' => $fundingId, 'account' => $accountName]),
                'journal_entry_id' => $j,
                'created_by' => $r->user()->id,
            ]);
            Audit::record('asset_paid', 'company_assets', $id, ['event_id' => $eventId, 'amount' => Decimal::money((string) $d['amount'])]);

            return ['id' => $eventId];
        }), 201);
    }

    public function cancel(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.reverse');
        $d = $r->validate([
            'idempotency_key' => 'required|uuid',
            'date' => 'required|date_format:Y-m-d',
            'reason' => 'required|string|min:5|max:2000',
        ]);

        return response()->json($ops->execute('simple:cancel:asset:'.$id, $d, function () use ($r, $ops, $id, $d) {
            $asset = $ops->row('company_assets', $id);
            if ($asset->warehouse_id) {
                $ops->warehouse((int) $asset->warehouse_id);
            } else {
                abort_unless($r->user()->isSuperAdmin(), 403);
            }
            $isCancelled = DB::table('simple_events')
                ->where('company_id', $r->user()->company_id)
                ->where('source_type', 'asset')
                ->where('source_id', $id)
                ->where('kind', 'cancel')
                ->exists();
            $ops->fail($isCancelled, 'asset', 'This asset is already cancelled.');
            $ops->fail($d['date'] < $asset->purchase_date, 'date', 'Cancellation date cannot precede purchase date.');

            $hasPayments = DB::table('simple_events')
                ->where('company_id', $r->user()->company_id)
                ->where('source_type', 'asset')
                ->where('kind', 'asset-payment')
                ->where('source_id', $id)
                ->exists();
            $ops->fail($hasPayments, 'asset', 'This credit asset has recorded payments and cannot be reversed directly.');

            $reverse = null;
            if ($asset->journal_entry_id) {
                $ops->fail(DB::table('journal_entries')->where('reverses_id', $asset->journal_entry_id)->exists(), 'asset', 'The original journal is already reversed.');
                $lines = DB::table('journal_entry_lines')
                    ->where('journal_entry_id', $asset->journal_entry_id)
                    ->get()
                    ->map(fn ($l) => ['account_id' => $l->account_id, 'warehouse_id' => $l->warehouse_id, 'debit' => (string) $l->credit, 'credit' => (string) $l->debit])
                    ->all();
                $reverse = $ops->journal(
                    'correction_asset',
                    $d['date'],
                    'Correction ('.$asset->reference.'): '.$d['reason'],
                    $asset->warehouse_id ? (int) $asset->warehouse_id : null,
                    $lines
                );
            }

            $eventId = $ops->insert('simple_events', [
                'kind' => 'cancel',
                'source_type' => 'asset',
                'source_id' => $id,
                'warehouse_id' => $asset->warehouse_id ? (int) $asset->warehouse_id : null,
                'date' => $d['date'],
                'reason' => $d['reason'],
                'payload' => json_encode(['original_journal_id' => $asset->journal_entry_id, 'amount' => Decimal::money((string) $asset->purchase_cost)]),
                'journal_entry_id' => $reverse,
                'created_by' => $r->user()->id,
            ]);
            Audit::record('cancel', 'company_assets', $id, ['event_id' => $eventId, 'reason' => $d['reason']]);

            return ['id' => $eventId];
        }), 201);
    }
}
