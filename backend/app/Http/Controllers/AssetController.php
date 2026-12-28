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

    private function nullableMoney(): array
    {
        return ['nullable', 'string', 'regex:/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/', 'numeric', 'min:0'];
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

    private function remainingDepreciable(object $asset): string
    {
        $cost = Decimal::money((string) $asset->purchase_cost);
        $salvage = Decimal::money((string) ($asset->salvage_value ?? '0'));
        $accum = Decimal::money((string) ($asset->accumulated_depreciation ?? '0'));
        $rem = bcsub(bcsub($cost, $salvage, 2), $accum, 2);

        return bccomp($rem, '0', 2) > 0 ? $rem : '0.00';
    }

    private function postDepreciationEntry(Operations $ops, Request $r, object $asset, string $date, string $amount, ?string $periodMonth = null, ?string $notes = null, string $journalSuffix = 'asset_depreciation'): int
    {
        $amount = Decimal::money($amount);
        $remaining = $this->remainingDepreciable($asset);
        $ops->fail(bccomp($amount, '0', 2) <= 0, 'amount', 'Depreciation amount must be greater than zero.');
        $ops->fail(bccomp($amount, $remaining, 2) > 0, 'amount', 'Depreciation exceeds the remaining depreciable value (AED '.$remaining.').');

        $desc = 'Depreciation: '.$asset->name.' ('.$asset->reference.')'.($periodMonth ? ' · '.$periodMonth : '').($notes ? ' · '.$notes : '');
        $warehouseId = $asset->warehouse_id ? (int) $asset->warehouse_id : null;
        $journalId = $ops->journal(
            $journalSuffix,
            $date,
            mb_substr($desc, 0, 500),
            $warehouseId,
            $ops->pair($ops->account('depreciation_expense'), $ops->account('accumulated_depreciation'), $amount)
        );

        $newAccum = bcadd(Decimal::money((string) ($asset->accumulated_depreciation ?? '0')), $amount, 2);
        $salvage = Decimal::money((string) ($asset->salvage_value ?? '0'));
        $netBook = bcsub(Decimal::money((string) $asset->purchase_cost), $newAccum, 2);
        if (bccomp($netBook, $salvage, 2) < 0) {
            $netBook = $salvage;
        }

        DB::table('company_assets')
            ->where('company_id', $r->user()->company_id)
            ->where('id', $asset->id)
            ->update([
                'accumulated_depreciation' => $newAccum,
                'current_value' => $netBook,
                'updated_at' => now(),
            ]);

        $eventId = $ops->insert('simple_events', [
            'kind' => 'asset-depreciation',
            'source_type' => 'asset',
            'source_id' => $asset->id,
            'warehouse_id' => $warehouseId,
            'date' => $date,
            'reason' => $notes ?: ($periodMonth ? 'Monthly depreciation ('.$periodMonth.')' : 'Fixed asset depreciation'),
            'payload' => json_encode([
                'asset_id' => (int) $asset->id,
                'asset_name' => $asset->name,
                'reference' => $asset->reference,
                'amount' => $amount,
                'period_month' => $periodMonth,
                'notes' => $notes,
            ]),
            'journal_entry_id' => $journalId,
            'created_by' => $r->user()->id,
        ]);

        Audit::record('asset_depreciated', 'company_assets', (int) $asset->id, [
            'event_id' => $eventId,
            'amount' => $amount,
            'period_month' => $periodMonth,
        ]);

        return $eventId;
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
        $depreciableCount = 0;
        $totalCost = '0.00';
        $totalValue = '0.00';
        $totalAccumDepr = '0.00';
        $totalDue = '0.00';
        $byCategory = [];

        foreach ($raw as $a) {
            $isCancelled = isset($cancelledLookup[$a->id]);
            $cost = Decimal::money((string) $a->purchase_cost);
            $val = Decimal::money((string) $a->current_value);
            $salvage = Decimal::money((string) ($a->salvage_value ?? '0'));
            $deprAmount = Decimal::money((string) ($a->depreciation_amount ?? '0'));
            $accumDepr = Decimal::money((string) ($a->accumulated_depreciation ?? '0'));
            $remainingDepr = $this->remainingDepreciable($a);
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
                'useful_life_months' => $a->useful_life_months ? (int) $a->useful_life_months : null,
                'acquisition_mode' => $a->acquisition_mode,
                'vendor' => $a->vendor,
                'serial_number' => $a->serial_number,
                'location' => $a->location,
                'status' => $a->status,
                'notes' => $a->notes,
                'cancelled' => $isCancelled,
                'can_cancel' => ! $isCancelled && bccomp($accumDepr, '0', 2) === 0,
            ];

            if ($finance) {
                $item['purchase_cost'] = $cost;
                $item['current_value'] = $val;
                $item['salvage_value'] = $salvage;
                $item['depreciation_amount'] = $deprAmount;
                $item['accumulated_depreciation'] = $accumDepr;
                $item['remaining_depreciable'] = $remainingDepr;
                $item['paid_amount'] = $paidAmount;
                $item['amount_due'] = $amountDue;
                $item['payment_account'] = $paymentAccount;
                $item['is_credit'] = $isCredit;
            }

            $rows[] = $item;

            if (! $isCancelled) {
                $totalCount++;
                $totalUnits += (int) $a->quantity;
                if ($a->status !== 'disposed' && bccomp($deprAmount, '0', 2) > 0 && bccomp($remainingDepr, '0', 2) > 0) {
                    $depreciableCount++;
                }
                if ($finance) {
                    $totalCost = bcadd($totalCost, $cost, 2);
                    $totalValue = bcadd($totalValue, $val, 2);
                    $totalAccumDepr = bcadd($totalAccumDepr, $accumDepr, 2);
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
            'depreciable_count' => $depreciableCount,
            'by_category' => array_values($byCategory),
        ];
        if ($finance) {
            $summary['total_cost'] = $totalCost;
            $summary['total_value'] = $totalValue;
            $summary['total_accumulated_depreciation'] = $totalAccumDepr;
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
            'current_value' => $this->nullableMoney(),
            'salvage_value' => $this->nullableMoney(),
            'useful_life_months' => 'nullable|integer|min:1|max:600',
            'depreciation_amount' => $this->nullableMoney(),
            'record_initial_depreciation' => 'sometimes|boolean',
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
            $salvage = isset($d['salvage_value']) && $d['salvage_value'] !== ''
                ? Decimal::money((string) $d['salvage_value'])
                : '0.00';
            $ops->fail(bccomp($salvage, $cost, 2) > 0, 'salvage_value', 'Salvage value cannot exceed purchase cost.');

            $usefulLife = ! empty($d['useful_life_months']) ? (int) $d['useful_life_months'] : null;
            $deprAmount = isset($d['depreciation_amount']) && $d['depreciation_amount'] !== ''
                ? Decimal::money((string) $d['depreciation_amount'])
                : '0.00';
            if (bccomp($deprAmount, '0', 2) === 0 && $usefulLife) {
                $depreciableBase = bcsub($cost, $salvage, 2);
                $deprAmount = bcdiv($depreciableBase, (string) $usefulLife, 2);
            }
            $ops->fail(bccomp($deprAmount, bcsub($cost, $salvage, 2), 2) > 0, 'depreciation_amount', 'Monthly depreciation amount cannot exceed depreciable cost (purchase cost minus salvage value).');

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
                'salvage_value' => $salvage,
                'useful_life_months' => $usefulLife,
                'depreciation_amount' => $deprAmount,
                'accumulated_depreciation' => '0.00',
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

            $initialDeprEventId = null;
            if (! empty($d['record_initial_depreciation']) && bccomp($deprAmount, '0', 2) > 0) {
                $assetRow = $ops->row('company_assets', $id);
                $initialDeprEventId = $this->postDepreciationEntry(
                    $ops,
                    $r,
                    $assetRow,
                    $d['date'],
                    $deprAmount,
                    substr($d['date'], 0, 7),
                    'Initial depreciation expense',
                    'asset_depreciation_init'
                );
            }

            return ['id' => $id, 'reference' => $reference, 'initial_depreciation_event_id' => $initialDeprEventId];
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
            'salvage_value' => $this->nullableMoney(),
            'useful_life_months' => 'nullable|integer|min:1|max:600',
            'depreciation_amount' => $this->nullableMoney(),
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

        $cost = Decimal::money((string) $asset->purchase_cost);
        $salvage = isset($d['salvage_value']) && $d['salvage_value'] !== ''
            ? Decimal::money((string) $d['salvage_value'])
            : Decimal::money((string) ($asset->salvage_value ?? '0'));
        $ops->fail(bccomp($salvage, $cost, 2) > 0, 'salvage_value', 'Salvage value cannot exceed purchase cost.');

        $usefulLife = array_key_exists('useful_life_months', $d)
            ? (! empty($d['useful_life_months']) ? (int) $d['useful_life_months'] : null)
            : ($asset->useful_life_months ? (int) $asset->useful_life_months : null);

        $deprAmount = isset($d['depreciation_amount']) && $d['depreciation_amount'] !== ''
            ? Decimal::money((string) $d['depreciation_amount'])
            : Decimal::money((string) ($asset->depreciation_amount ?? '0'));
        $ops->fail(bccomp($deprAmount, bcsub($cost, $salvage, 2), 2) > 0, 'depreciation_amount', 'Monthly depreciation amount cannot exceed depreciable cost.');

        DB::table('company_assets')
            ->where('company_id', $r->user()->company_id)
            ->where('id', $id)
            ->update([
                'name' => trim($d['name']),
                'category' => trim($d['category']),
                'warehouse_id' => $warehouseId,
                'quantity' => (int) $d['quantity'],
                'current_value' => Decimal::money((string) $d['current_value']),
                'salvage_value' => $salvage,
                'useful_life_months' => $usefulLife,
                'depreciation_amount' => $deprAmount,
                'status' => $d['status'],
                'vendor' => isset($d['vendor']) && trim((string) $d['vendor']) !== '' ? trim((string) $d['vendor']) : null,
                'serial_number' => isset($d['serial_number']) && trim((string) $d['serial_number']) !== '' ? trim((string) $d['serial_number']) : null,
                'location' => isset($d['location']) && trim((string) $d['location']) !== '' ? trim((string) $d['location']) : null,
                'notes' => isset($d['notes']) && trim((string) $d['notes']) !== '' ? trim((string) $d['notes']) : null,
                'updated_at' => now(),
            ]);

        Audit::record('asset_updated', 'company_assets', $id, [
            'status' => $d['status'],
            'current_value' => Decimal::money((string) $d['current_value']),
            'depreciation_amount' => $deprAmount,
        ]);

        return response()->json(['id' => $id]);
    }

    public function depreciate(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.post');
        $d = $r->validate([
            'idempotency_key' => 'required|uuid',
            'date' => 'required|date_format:Y-m-d',
            'amount' => $this->money(true),
            'period_month' => ['nullable', 'regex:/^[0-9]{4}-[0-9]{2}$/'],
            'notes' => 'nullable|string|max:500',
        ]);

        return response()->json($ops->execute('simple:asset-depreciation:'.$id, $d, function () use ($r, $ops, $id, $d) {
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
            $ops->fail($isCancelled, 'asset', 'Cancelled assets cannot be depreciated.');
            $ops->fail($asset->status === 'disposed', 'asset', 'Disposed assets cannot be depreciated.');
            $ops->fail($d['date'] < $asset->purchase_date, 'date', 'Depreciation date cannot precede the purchase date.');

            $periodMonth = ! empty($d['period_month']) ? (string) $d['period_month'] : null;
            if ($periodMonth) {
                $cancelledDeprIds = DB::table('simple_events')
                    ->where('company_id', $r->user()->company_id)
                    ->where('source_type', 'asset-depreciation')
                    ->where('kind', 'cancel')
                    ->select('source_id');
                $existingMonths = DB::table('simple_events')
                    ->where('company_id', $r->user()->company_id)
                    ->where('source_type', 'asset')
                    ->where('kind', 'asset-depreciation')
                    ->where('source_id', $id)
                    ->whereNotIn('id', $cancelledDeprIds)
                    ->get();
                foreach ($existingMonths as $ev) {
                    $p = json_decode((string) $ev->payload, true) ?: [];
                    $ops->fail(($p['period_month'] ?? null) === $periodMonth, 'period_month', 'Depreciation for '.$periodMonth.' has already been posted for this asset.');
                }
            }

            $eventId = $this->postDepreciationEntry(
                $ops,
                $r,
                $asset,
                $d['date'],
                $d['amount'],
                $periodMonth,
                isset($d['notes']) && trim((string) $d['notes']) !== '' ? trim((string) $d['notes']) : null
            );

            return ['id' => $eventId];
        }), 201);
    }

    public function depreciateMonthly(Request $r)
    {
        $ops = $this->ops($r, 'finance.post');
        $d = $r->validate([
            'idempotency_key' => 'required|uuid',
            'date' => 'required|date_format:Y-m-d',
            'period_month' => ['required', 'regex:/^[0-9]{4}-[0-9]{2}$/'],
            'warehouse_id' => 'nullable|integer',
            'notes' => 'nullable|string|max:500',
        ]);

        return response()->json($ops->execute('simple:asset-depreciation-monthly', $d, function () use ($r, $ops, $d) {
            $ids = $this->warehouses($r);
            $company = $r->user()->company_id;
            $periodMonth = (string) $d['period_month'];

            $cancelledAssetIds = DB::table('simple_events')
                ->where('company_id', $company)
                ->where('source_type', 'asset')
                ->where('kind', 'cancel')
                ->pluck('source_id')
                ->all();

            $assets = DB::table('company_assets')
                ->where('company_id', $company)
                ->where('status', '!=', 'disposed')
                ->where('depreciation_amount', '>', 0)
                ->where('purchase_date', '<=', $d['date'])
                ->where(function ($q) use ($ids, $r) {
                    $q->whereIn('warehouse_id', $ids);
                    if (! $r->filled('warehouse_id') && $r->user()->isSuperAdmin()) {
                        $q->orWhereNull('warehouse_id');
                    }
                })
                ->when($cancelledAssetIds, fn ($q) => $q->whereNotIn('id', $cancelledAssetIds))
                ->orderBy('id')
                ->get();

            $cancelledDeprIds = DB::table('simple_events')
                ->where('company_id', $company)
                ->where('source_type', 'asset-depreciation')
                ->where('kind', 'cancel')
                ->select('source_id');
            $existingDepr = DB::table('simple_events')
                ->where('company_id', $company)
                ->where('source_type', 'asset')
                ->where('kind', 'asset-depreciation')
                ->whereNotIn('id', $cancelledDeprIds)
                ->get();
            $postedThisMonth = [];
            foreach ($existingDepr as $ev) {
                $p = json_decode((string) $ev->payload, true) ?: [];
                if (($p['period_month'] ?? null) === $periodMonth) {
                    $postedThisMonth[(int) $ev->source_id] = true;
                }
            }

            $postedCount = 0;
            $skippedCount = 0;
            $totalAmount = '0.00';

            foreach ($assets as $asset) {
                if (isset($postedThisMonth[(int) $asset->id])) {
                    $skippedCount++;

                    continue;
                }
                $remaining = $this->remainingDepreciable($asset);
                if (bccomp($remaining, '0', 2) <= 0) {
                    $skippedCount++;

                    continue;
                }
                $rate = Decimal::money((string) $asset->depreciation_amount);
                $amount = bccomp($rate, $remaining, 2) > 0 ? $remaining : $rate;
                if (bccomp($amount, '0', 2) <= 0) {
                    $skippedCount++;

                    continue;
                }
                $this->postDepreciationEntry(
                    $ops,
                    $r,
                    $asset,
                    $d['date'],
                    $amount,
                    $periodMonth,
                    isset($d['notes']) && trim((string) $d['notes']) !== '' ? trim((string) $d['notes']) : 'Monthly depreciation run',
                    'asset_depr_'.$asset->id
                );
                $postedCount++;
                $totalAmount = bcadd($totalAmount, $amount, 2);
            }

            $ops->fail($postedCount === 0, 'period_month', 'No eligible assets to depreciate for '.$periodMonth.' (already posted or fully depreciated).');

            return [
                'period_month' => $periodMonth,
                'posted_count' => $postedCount,
                'skipped_count' => $skippedCount,
                'total_amount' => $totalAmount,
            ];
        }), 201);
    }

    public function depreciationHistory(Request $r, int $id)
    {
        $ops = $this->ops($r, 'finance.view');
        $asset = $ops->row('company_assets', $id);
        if ($asset->warehouse_id) {
            $ops->warehouse((int) $asset->warehouse_id);
        } else {
            abort_unless($r->user()->isSuperAdmin(), 403);
        }

        $events = DB::table('simple_events')
            ->where('company_id', $r->user()->company_id)
            ->where('source_type', 'asset')
            ->where('kind', 'asset-depreciation')
            ->where('source_id', $id)
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        $cancelledIds = DB::table('simple_events')
            ->where('company_id', $r->user()->company_id)
            ->where('source_type', 'asset-depreciation')
            ->where('kind', 'cancel')
            ->pluck('source_id')
            ->all();
        $cancelledLookup = array_flip($cancelledIds);

        $rows = [];
        foreach ($events as $ev) {
            $p = json_decode((string) $ev->payload, true) ?: [];
            $rows[] = [
                'id' => (int) $ev->id,
                'date' => $ev->date,
                'period_month' => $p['period_month'] ?? null,
                'amount' => Decimal::money((string) ($p['amount'] ?? '0')),
                'notes' => $p['notes'] ?? $ev->reason,
                'cancelled' => isset($cancelledLookup[$ev->id]),
            ];
        }

        return response()->json(['data' => $rows]);
    }

    public function cancelDepreciation(Request $r, int $id, int $eventId)
    {
        $ops = $this->ops($r, 'finance.reverse');
        $d = $r->validate([
            'idempotency_key' => 'required|uuid',
            'date' => 'required|date_format:Y-m-d',
            'reason' => 'required|string|min:5|max:2000',
        ]);

        return response()->json($ops->execute('simple:cancel:asset-depreciation:'.$eventId, $d, function () use ($r, $ops, $id, $eventId, $d) {
            $asset = $ops->row('company_assets', $id);
            if ($asset->warehouse_id) {
                $ops->warehouse((int) $asset->warehouse_id);
            } else {
                abort_unless($r->user()->isSuperAdmin(), 403);
            }
            $ev = $ops->row('simple_events', $eventId);
            abort_unless($ev->source_type === 'asset' && $ev->kind === 'asset-depreciation' && (int) $ev->source_id === $id, 404);

            $alreadyCancelled = DB::table('simple_events')
                ->where('company_id', $r->user()->company_id)
                ->where('source_type', 'asset-depreciation')
                ->where('source_id', $eventId)
                ->where('kind', 'cancel')
                ->exists();
            $ops->fail($alreadyCancelled, 'depreciation', 'This depreciation entry is already reversed.');
            $ops->fail($d['date'] < $ev->date, 'date', 'Reversal date cannot precede the depreciation date.');

            $payload = json_decode((string) $ev->payload, true) ?: [];
            $amount = Decimal::money((string) ($payload['amount'] ?? '0'));

            $reverse = null;
            if ($ev->journal_entry_id) {
                $ops->fail(DB::table('journal_entries')->where('reverses_id', $ev->journal_entry_id)->exists(), 'depreciation', 'The original journal is already reversed.');
                $lines = DB::table('journal_entry_lines')
                    ->where('journal_entry_id', $ev->journal_entry_id)
                    ->get()
                    ->map(fn ($l) => ['account_id' => $l->account_id, 'warehouse_id' => $l->warehouse_id, 'debit' => (string) $l->credit, 'credit' => (string) $l->debit])
                    ->all();
                $reverse = $ops->journal(
                    'correction_asset_depreciation',
                    $d['date'],
                    'Reverse depreciation ('.$asset->reference.'): '.$d['reason'],
                    $asset->warehouse_id ? (int) $asset->warehouse_id : null,
                    $lines
                );
            }

            $newAccum = bcsub(Decimal::money((string) ($asset->accumulated_depreciation ?? '0')), $amount, 2);
            if (bccomp($newAccum, '0', 2) < 0) {
                $newAccum = '0.00';
            }
            $netBook = bcsub(Decimal::money((string) $asset->purchase_cost), $newAccum, 2);
            DB::table('company_assets')
                ->where('company_id', $r->user()->company_id)
                ->where('id', $id)
                ->update([
                    'accumulated_depreciation' => $newAccum,
                    'current_value' => $netBook,
                    'updated_at' => now(),
                ]);

            $cancelEventId = $ops->insert('simple_events', [
                'kind' => 'cancel',
                'source_type' => 'asset-depreciation',
                'source_id' => $eventId,
                'warehouse_id' => $asset->warehouse_id ? (int) $asset->warehouse_id : null,
                'date' => $d['date'],
                'reason' => $d['reason'],
                'payload' => json_encode(['asset_id' => $id, 'original_journal_id' => $ev->journal_entry_id, 'amount' => $amount]),
                'journal_entry_id' => $reverse,
                'created_by' => $r->user()->id,
            ]);
            Audit::record('cancel', 'asset_depreciation', $eventId, ['event_id' => $cancelEventId, 'asset_id' => $id, 'amount' => $amount]);

            return ['id' => $cancelEventId];
        }), 201);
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
            $ops->fail(bccomp(Decimal::money((string) ($asset->accumulated_depreciation ?? '0')), '0', 2) > 0, 'asset', 'Reverse all posted depreciation entries for this asset before deleting it.');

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
