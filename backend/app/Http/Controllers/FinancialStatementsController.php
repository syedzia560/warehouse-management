<?php

namespace App\Http\Controllers;

use App\Services\Decimal;
use App\Services\DocumentExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class FinancialStatementsController extends Controller
{
    private function authorizeFinance(Request $r, bool $exportXlsx = false): int
    {
        abort_unless($r->user()->company_id && $r->user()->canDo('finance.view'), 403);
        if ($exportXlsx) {
            abort_unless($r->user()->canDo('finance.export'), 403);
        }

        return (int) $r->user()->company_id;
    }

    private function resolveScope(Request $r): array
    {
        $r->validate(['warehouse_id' => 'nullable|integer']);
        $user = $r->user();
        $allowed = $user->warehouseIds(true);
        if ($r->filled('warehouse_id')) {
            abort_unless(in_array($r->integer('warehouse_id'), $allowed), 403);
            $wid = $r->integer('warehouse_id');
            $name = DB::table('warehouses')->where('id', $wid)->value('name') ?: 'Warehouse #'.$wid;

            return ['warehouse_ids' => [$wid], 'include_company_wide' => false, 'warehouse_id' => $wid, 'label' => $name];
        }

        return [
            'warehouse_ids' => $allowed,
            'include_company_wide' => $user->isSuperAdmin(),
            'warehouse_id' => null,
            'label' => $user->isSuperAdmin() ? 'Company-wide (All warehouses)' : 'Assigned warehouses',
        ];
    }

    private function applyWarehouseFilter($query, array $scope, string $column = 'l.warehouse_id')
    {
        return $query->where(function ($q) use ($scope, $column) {
            $q->whereIn($column, $scope['warehouse_ids']);
            if ($scope['include_company_wide']) {
                $q->orWhereNull($column);
            }
        });
    }

    private function marginPct(string $numerator, string $revenue): string
    {
        if (bccomp($revenue, '0', 2) === 0) {
            return '0.0';
        }

        return bcdiv(bcmul($numerator, '100', 4), $revenue, 1);
    }

    public function incomeStatementData(Request $r): array
    {
        $company = $this->authorizeFinance($r);
        $r->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ]);
        $scope = $this->resolveScope($r);
        $from = $r->input('from');
        $to = $r->input('to');

        $rows = $this->applyWarehouseFilter(
            DB::table('journal_entry_lines as l')
                ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->where('j.company_id', $company)
                ->whereIn('a.type', ['revenue', 'cogs', 'expense'])
                ->when($from, fn ($q) => $q->where('j.date', '>=', $from))
                ->when($to, fn ($q) => $q->where('j.date', '<=', $to)),
            $scope
        )
            ->selectRaw('a.id, a.code, a.name, a.type, a.system_key, ROUND(COALESCE(SUM(l.debit),0),2) as debit, ROUND(COALESCE(SUM(l.credit),0),2) as credit')
            ->groupBy('a.id', 'a.code', 'a.name', 'a.type', 'a.system_key')
            ->orderBy('a.code')
            ->get();

        $revenue = [];
        $cogs = [];
        $expenses = [];
        $totalRevenue = '0.00';
        $totalCogs = '0.00';
        $totalExpenses = '0.00';

        foreach ($rows as $row) {
            if ($row->type === 'revenue') {
                $amount = bcsub((string) $row->credit, (string) $row->debit, 2);
                if (bccomp($amount, '0', 2) === 0) {
                    continue;
                }
                $revenue[] = ['code' => $row->code, 'name' => $row->name, 'amount' => $amount];
                $totalRevenue = bcadd($totalRevenue, $amount, 2);
            } elseif ($row->type === 'cogs') {
                $amount = bcsub((string) $row->debit, (string) $row->credit, 2);
                if (bccomp($amount, '0', 2) === 0) {
                    continue;
                }
                $cogs[] = ['code' => $row->code, 'name' => $row->name, 'amount' => $amount];
                $totalCogs = bcadd($totalCogs, $amount, 2);
            } else {
                $amount = bcsub((string) $row->debit, (string) $row->credit, 2);
                if (bccomp($amount, '0', 2) === 0) {
                    continue;
                }
                $expenses[] = ['code' => $row->code, 'name' => $row->name, 'amount' => $amount];
                $totalExpenses = bcadd($totalExpenses, $amount, 2);
            }
        }

        $grossProfit = bcsub($totalRevenue, $totalCogs, 2);
        $netIncome = bcsub($grossProfit, $totalExpenses, 2);

        return [
            'period' => ['from' => $from, 'to' => $to],
            'scope' => ['warehouse_id' => $scope['warehouse_id'], 'label' => $scope['label']],
            'revenue' => $revenue,
            'total_revenue' => $totalRevenue,
            'cogs' => $cogs,
            'total_cogs' => $totalCogs,
            'gross_profit' => $grossProfit,
            'gross_margin_pct' => $this->marginPct($grossProfit, $totalRevenue),
            'expenses' => $expenses,
            'total_expenses' => $totalExpenses,
            'net_income' => $netIncome,
            'net_margin_pct' => $this->marginPct($netIncome, $totalRevenue),
        ];
    }

    public function incomeStatement(Request $r)
    {
        return response()->json($this->incomeStatementData($r));
    }

    public function balanceSheetData(Request $r): array
    {
        $company = $this->authorizeFinance($r);
        $r->validate([
            'as_of' => 'nullable|date_format:Y-m-d',
        ]);
        $asOf = $r->input('as_of') ?: now()->toDateString();
        $scope = $this->resolveScope($r);

        $rows = $this->applyWarehouseFilter(
            DB::table('journal_entry_lines as l')
                ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->where('j.company_id', $company)
                ->where('j.date', '<=', $asOf),
            $scope
        )
            ->selectRaw('a.id, a.code, a.name, a.type, a.system_key, ROUND(COALESCE(SUM(l.debit),0),2) as debit, ROUND(COALESCE(SUM(l.credit),0),2) as credit')
            ->groupBy('a.id', 'a.code', 'a.name', 'a.type', 'a.system_key')
            ->orderBy('a.code')
            ->get();

        $currentAssets = [];
        $fixedAssets = [];
        $currentLiabilities = [];
        $longTermLiabilities = [];
        $equityLines = [];

        $totalCurrentAssets = '0.00';
        $totalFixedAssets = '0.00';
        $totalCurrentLiabilities = '0.00';
        $totalLongTermLiabilities = '0.00';
        $recordedEquity = '0.00';
        $currentEarnings = '0.00';

        foreach ($rows as $row) {
            $debitMinusCredit = bcsub((string) $row->debit, (string) $row->credit, 2);
            $creditMinusDebit = bcsub((string) $row->credit, (string) $row->debit, 2);

            if ($row->type === 'asset') {
                if (bccomp($debitMinusCredit, '0', 2) === 0) {
                    continue;
                }
                $numericCode = (int) preg_replace('/[^0-9]/', '', (string) $row->code);
                $isFixed = $row->system_key === 'equipment' || $numericCode >= 1500;
                $item = ['code' => $row->code, 'name' => $row->name, 'amount' => $debitMinusCredit];
                if ($isFixed) {
                    $fixedAssets[] = $item;
                    $totalFixedAssets = bcadd($totalFixedAssets, $debitMinusCredit, 2);
                } else {
                    $currentAssets[] = $item;
                    $totalCurrentAssets = bcadd($totalCurrentAssets, $debitMinusCredit, 2);
                }
            } elseif ($row->type === 'liability') {
                if (bccomp($creditMinusDebit, '0', 2) === 0) {
                    continue;
                }
                $item = ['code' => $row->code, 'name' => $row->name, 'amount' => $creditMinusDebit];
                if ($row->system_key === 'owner_loan') {
                    $longTermLiabilities[] = $item;
                    $totalLongTermLiabilities = bcadd($totalLongTermLiabilities, $creditMinusDebit, 2);
                } else {
                    $currentLiabilities[] = $item;
                    $totalCurrentLiabilities = bcadd($totalCurrentLiabilities, $creditMinusDebit, 2);
                }
            } elseif ($row->type === 'equity') {
                if (bccomp($creditMinusDebit, '0', 2) === 0) {
                    continue;
                }
                $equityLines[] = ['code' => $row->code, 'name' => $row->name, 'amount' => $creditMinusDebit];
                $recordedEquity = bcadd($recordedEquity, $creditMinusDebit, 2);
            } else {
                // Revenue (+credit), COGS (-debit), Expense (-debit) roll into unclosed current earnings.
                $currentEarnings = bcadd($currentEarnings, $creditMinusDebit, 2);
            }
        }

        if (bccomp($currentEarnings, '0', 2) !== 0 || empty($equityLines)) {
            $equityLines[] = [
                'code' => 'NET',
                'name' => 'Current net earnings (unclosed P&L)',
                'amount' => $currentEarnings,
            ];
        }

        $totalAssets = bcadd($totalCurrentAssets, $totalFixedAssets, 2);
        $totalLiabilities = bcadd($totalCurrentLiabilities, $totalLongTermLiabilities, 2);
        $totalEquity = bcadd($recordedEquity, $currentEarnings, 2);
        $liabilitiesAndEquity = bcadd($totalLiabilities, $totalEquity, 2);
        $difference = bcsub($totalAssets, $liabilitiesAndEquity, 2);

        return [
            'as_of' => $asOf,
            'scope' => ['warehouse_id' => $scope['warehouse_id'], 'label' => $scope['label'], 'is_company_wide' => $scope['include_company_wide'] && $scope['warehouse_id'] === null],
            'assets' => [
                'current' => $currentAssets,
                'total_current' => $totalCurrentAssets,
                'fixed' => $fixedAssets,
                'total_fixed' => $totalFixedAssets,
                'total' => $totalAssets,
            ],
            'liabilities' => [
                'current' => $currentLiabilities,
                'total_current' => $totalCurrentLiabilities,
                'long_term' => $longTermLiabilities,
                'total_long_term' => $totalLongTermLiabilities,
                'total' => $totalLiabilities,
            ],
            'equity' => [
                'lines' => $equityLines,
                'current_earnings' => $currentEarnings,
                'total' => $totalEquity,
            ],
            'total_liabilities_and_equity' => $liabilitiesAndEquity,
            'difference' => $difference,
            'balanced' => bccomp($difference, '0', 2) === 0,
        ];
    }

    public function balanceSheet(Request $r)
    {
        return response()->json($this->balanceSheetData($r));
    }

    public function cashFlowData(Request $r): array
    {
        $company = $this->authorizeFinance($r);
        $r->validate([
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ]);
        $scope = $this->resolveScope($r);
        $from = $r->input('from');
        $to = $r->input('to');

        $cashAccounts = DB::table('accounts')
            ->where('company_id', $company)
            ->whereIn('system_key', ['cash', 'bank'])
            ->orderBy('code')
            ->get();
        $cashIds = $cashAccounts->pluck('id')->all();

        $openingCash = '0.00';
        if ($from && $cashIds) {
            $openingCash = Decimal::money((string) ($this->applyWarehouseFilter(
                DB::table('journal_entry_lines as l')
                    ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
                    ->where('j.company_id', $company)
                    ->whereIn('l.account_id', $cashIds)
                    ->where('j.date', '<', $from),
                $scope
            )->selectRaw('ROUND(COALESCE(SUM(l.debit - l.credit),0),2) as bal')->value('bal') ?? '0'));
        }

        $closingByAccount = [];
        $closingCash = '0.00';
        if ($cashIds) {
            $closingMap = $this->applyWarehouseFilter(
                DB::table('journal_entry_lines as l')
                    ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
                    ->where('j.company_id', $company)
                    ->whereIn('l.account_id', $cashIds)
                    ->when($to, fn ($q) => $q->where('j.date', '<=', $to)),
                $scope
            )->selectRaw('l.account_id, ROUND(COALESCE(SUM(l.debit - l.credit),0),2) as bal')
                ->groupBy('l.account_id')
                ->pluck('bal', 'account_id');
            foreach ($cashAccounts as $acc) {
                $bal = Decimal::money((string) ($closingMap[$acc->id] ?? '0'));
                $closingByAccount[] = ['code' => $acc->code, 'name' => $acc->name, 'balance' => $bal];
                $closingCash = bcadd($closingCash, $bal, 2);
            }
        }

        // Fetch all journal entries in period touching any cash/bank account within scope.
        $periodCashEntryIds = $cashIds
            ? $this->applyWarehouseFilter(
                DB::table('journal_entry_lines as l')
                    ->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
                    ->where('j.company_id', $company)
                    ->whereIn('l.account_id', $cashIds)
                    ->when($from, fn ($q) => $q->where('j.date', '>=', $from))
                    ->when($to, fn ($q) => $q->where('j.date', '<=', $to)),
                $scope
            )->distinct()->pluck('j.id')->all()
            : [];

        $operating = [
            'customers' => ['label' => 'Cash received from customers (net of refunds)', 'amount' => '0.00'],
            'suppliers' => ['label' => 'Cash paid for stock, supplies & slaughterhouses', 'amount' => '0.00'],
            'expenses' => ['label' => 'Cash paid for operating expenses', 'amount' => '0.00'],
            'salaries' => ['label' => 'Cash paid for employee salaries & advances', 'amount' => '0.00'],
            'other_operating' => ['label' => 'Other operating cash movements', 'amount' => '0.00'],
        ];
        $investing = [
            'assets' => ['label' => 'Purchases & payments for company assets / equipment', 'amount' => '0.00'],
        ];
        $financing = [
            'owner_capital' => ['label' => 'Owner capital contributions', 'amount' => '0.00'],
            'owner_loans' => ['label' => 'Owner loans (received / repaid)', 'amount' => '0.00'],
            'owner_drawings' => ['label' => 'Owner drawings / withdrawals', 'amount' => '0.00'],
            'other_financing' => ['label' => 'Other financing & opening equity cash', 'amount' => '0.00'],
        ];

        if ($periodCashEntryIds) {
            $entries = DB::table('journal_entries')
                ->whereIn('id', $periodCashEntryIds)
                ->get()
                ->keyBy('id');

            $allLines = DB::table('journal_entry_lines as l')
                ->join('accounts as a', 'a.id', '=', 'l.account_id')
                ->whereIn('l.journal_entry_id', $periodCashEntryIds)
                ->select('l.journal_entry_id', 'l.account_id', 'l.warehouse_id', 'l.debit', 'l.credit', 'a.type', 'a.system_key')
                ->get()
                ->groupBy('journal_entry_id');

            foreach ($periodCashEntryIds as $jeId) {
                $je = $entries->get($jeId);
                $lines = $allLines->get($jeId, collect());

                $netCash = '0.00';
                $counterKeys = [];
                $counterTypes = [];
                foreach ($lines as $line) {
                    $isCash = in_array($line->account_id, $cashIds, true);
                    if ($isCash) {
                        $inScope = $scope['warehouse_id'] !== null
                            ? ((int) ($line->warehouse_id ?? 0) === $scope['warehouse_id'])
                            : ($scope['include_company_wide'] || in_array((int) ($line->warehouse_id ?? 0), $scope['warehouse_ids'], true));
                        if ($inScope) {
                            $netCash = bcadd($netCash, bcsub((string) $line->debit, (string) $line->credit, 2), 2);
                        }
                    } else {
                        if ($line->system_key) {
                            $counterKeys[] = $line->system_key;
                        }
                        $counterTypes[] = $line->type;
                    }
                }

                if (bccomp($netCash, '0', 2) === 0) {
                    continue;
                }

                $src = strtolower((string) ($je->source_type ?? ''));
                $counterKeys = array_unique($counterKeys);
                $counterTypes = array_unique($counterTypes);

                // 1. Financing activities
                if (
                    str_starts_with($src, 'capital_')
                    || in_array('owner_capital', $counterKeys, true)
                    || in_array('owner_drawings', $counterKeys, true)
                    || in_array('owner_loan', $counterKeys, true)
                    || in_array('retained_earnings', $counterKeys, true)
                ) {
                    if ($src === 'capital_withdrawal' || in_array('owner_drawings', $counterKeys, true)) {
                        $financing['owner_drawings']['amount'] = bcadd($financing['owner_drawings']['amount'], $netCash, 2);
                    } elseif (str_contains($src, 'loan') || in_array('owner_loan', $counterKeys, true)) {
                        $financing['owner_loans']['amount'] = bcadd($financing['owner_loans']['amount'], $netCash, 2);
                    } elseif ($src === 'capital_contribution' || in_array('owner_capital', $counterKeys, true)) {
                        $financing['owner_capital']['amount'] = bcadd($financing['owner_capital']['amount'], $netCash, 2);
                    } else {
                        $financing['other_financing']['amount'] = bcadd($financing['other_financing']['amount'], $netCash, 2);
                    }

                    continue;
                }

                // 2. Investing activities
                if (
                    str_contains($src, 'company_asset')
                    || str_contains($src, 'asset_payment')
                    || str_contains($src, 'correction_asset')
                    || in_array('equipment', $counterKeys, true)
                ) {
                    $investing['assets']['amount'] = bcadd($investing['assets']['amount'], $netCash, 2);

                    continue;
                }

                // 3. Operating activities
                if (
                    in_array('receivable', $counterKeys, true)
                    || in_array('sales', $counterKeys, true)
                    || in_array('customer_advances', $counterKeys, true)
                    || str_contains($src, 'delivery')
                    || str_contains($src, 'customer')
                ) {
                    $operating['customers']['amount'] = bcadd($operating['customers']['amount'], $netCash, 2);
                } elseif (
                    in_array('salaries_payable', $counterKeys, true)
                    || in_array('employee_advances', $counterKeys, true)
                    || str_contains($src, 'employee_payment')
                    || str_contains($src, 'payroll')
                ) {
                    $operating['salaries']['amount'] = bcadd($operating['salaries']['amount'], $netCash, 2);
                } elseif (
                    str_contains($src, 'expense')
                    || str_contains($src, 'cost')
                    || str_contains($src, 'bill')
                    || in_array('expense', $counterTypes, true)
                ) {
                    $operating['expenses']['amount'] = bcadd($operating['expenses']['amount'], $netCash, 2);
                } elseif (
                    in_array('materials', $counterKeys, true)
                    || in_array('raw_inventory', $counterKeys, true)
                    || in_array('finished_inventory', $counterKeys, true)
                    || in_array('payable', $counterKeys, true)
                    || str_contains($src, 'supplier')
                    || str_contains($src, 'purchase')
                    || str_contains($src, 'stock')
                    || str_contains($src, 'pickup')
                ) {
                    $operating['suppliers']['amount'] = bcadd($operating['suppliers']['amount'], $netCash, 2);
                } else {
                    $operating['other_operating']['amount'] = bcadd($operating['other_operating']['amount'], $netCash, 2);
                }
            }
        }

        $filterNonZero = fn (array $map, array $keepKeys = []) => array_values(array_filter(
            $map,
            fn ($item, $key) => in_array($key, $keepKeys, true) || bccomp($item['amount'], '0', 2) !== 0,
            ARRAY_FILTER_USE_BOTH
        ));

        $opLines = $filterNonZero($operating, ['customers', 'suppliers', 'expenses', 'salaries']);
        $invLines = $filterNonZero($investing, ['assets']);
        $finLines = $filterNonZero($financing, ['owner_capital', 'owner_loans', 'owner_drawings']);

        $netOperating = Decimal::sum(array_column($operating, 'amount'));
        $netInvesting = Decimal::sum(array_column($investing, 'amount'));
        $netFinancing = Decimal::sum(array_column($financing, 'amount'));
        $netChange = bcadd(bcadd($netOperating, $netInvesting, 2), $netFinancing, 2);
        $computedClosing = bcadd($openingCash, $netChange, 2);
        $diff = bcsub($closingCash, $computedClosing, 2);

        return [
            'period' => ['from' => $from, 'to' => $to],
            'scope' => ['warehouse_id' => $scope['warehouse_id'], 'label' => $scope['label'], 'is_company_wide' => $scope['include_company_wide'] && $scope['warehouse_id'] === null],
            'opening_cash' => $openingCash,
            'operating' => ['lines' => $opLines, 'total' => $netOperating],
            'investing' => ['lines' => $invLines, 'total' => $netInvesting],
            'financing' => ['lines' => $finLines, 'total' => $netFinancing],
            'net_change' => $netChange,
            'closing_cash' => $closingCash,
            'computed_closing_cash' => $computedClosing,
            'difference' => $diff,
            'reconciled' => bccomp($diff, '0', 2) === 0,
            'accounts' => $closingByAccount,
        ];
    }

    public function cashFlow(Request $r)
    {
        return response()->json($this->cashFlowData($r));
    }

    public function export(Request $r, string $statement, string $format)
    {
        abort_unless(in_array($statement, ['income-statement', 'balance-sheet', 'cash-flow'], true), 404);
        abort_unless(in_array($format, ['pdf', 'xlsx'], true), 404);
        $this->authorizeFinance($r, $format === 'xlsx');

        $rows = [];
        $title = '';

        if ($statement === 'income-statement') {
            $d = $this->incomeStatementData($r);
            $period = ($d['period']['from'] || $d['period']['to'])
                ? ($d['period']['from'] ?? 'Start').' to '.($d['period']['to'] ?? 'Present')
                : 'All dates';
            $title = 'Income Statement — '.$d['scope']['label'].' ('.$period.')';
            $rows[] = ['Section', 'Code', 'Account', 'Amount AED'];
            foreach ($d['revenue'] as $x) {
                $rows[] = ['Revenue', $x['code'], $x['name'], $x['amount']];
            }
            $rows[] = ['Total Revenue', '', '', $d['total_revenue']];
            foreach ($d['cogs'] as $x) {
                $rows[] = ['Cost of Goods Sold', $x['code'], $x['name'], $x['amount']];
            }
            $rows[] = ['Total COGS', '', '', $d['total_cogs']];
            $rows[] = ['Gross Profit', '', 'Margin '.$d['gross_margin_pct'].'%', $d['gross_profit']];
            foreach ($d['expenses'] as $x) {
                $rows[] = ['Operating Expenses', $x['code'], $x['name'], $x['amount']];
            }
            $rows[] = ['Total Operating Expenses', '', '', $d['total_expenses']];
            $rows[] = ['Net Income / (Loss)', '', 'Margin '.$d['net_margin_pct'].'%', $d['net_income']];
        } elseif ($statement === 'balance-sheet') {
            $d = $this->balanceSheetData($r);
            $title = 'Balance Sheet — '.$d['scope']['label'].' (As of '.$d['as_of'].')';
            $rows[] = ['Section', 'Code', 'Account', 'Balance AED'];
            foreach ($d['assets']['current'] as $x) {
                $rows[] = ['Current Assets', $x['code'], $x['name'], $x['amount']];
            }
            $rows[] = ['Total Current Assets', '', '', $d['assets']['total_current']];
            foreach ($d['assets']['fixed'] as $x) {
                $rows[] = ['Fixed Assets', $x['code'], $x['name'], $x['amount']];
            }
            $rows[] = ['Total Fixed Assets', '', '', $d['assets']['total_fixed']];
            $rows[] = ['TOTAL ASSETS', '', '', $d['assets']['total']];
            foreach ($d['liabilities']['current'] as $x) {
                $rows[] = ['Current Liabilities', $x['code'], $x['name'], $x['amount']];
            }
            foreach ($d['liabilities']['long_term'] as $x) {
                $rows[] = ['Long-Term Liabilities', $x['code'], $x['name'], $x['amount']];
            }
            $rows[] = ['TOTAL LIABILITIES', '', '', $d['liabilities']['total']];
            foreach ($d['equity']['lines'] as $x) {
                $rows[] = ['Equity', $x['code'], $x['name'], $x['amount']];
            }
            $rows[] = ['TOTAL EQUITY', '', '', $d['equity']['total']];
            $rows[] = ['TOTAL LIABILITIES & EQUITY', '', $d['balanced'] ? 'Balanced' : 'Diff '.$d['difference'], $d['total_liabilities_and_equity']];
        } else {
            $d = $this->cashFlowData($r);
            $period = ($d['period']['from'] || $d['period']['to'])
                ? ($d['period']['from'] ?? 'Start').' to '.($d['period']['to'] ?? 'Present')
                : 'All dates';
            $title = 'Cash Flow Statement — '.$d['scope']['label'].' ('.$period.')';
            $rows[] = ['Section', 'Activity', 'Amount AED'];
            $rows[] = ['Opening', 'Opening Cash & Bank balance', $d['opening_cash']];
            foreach ($d['operating']['lines'] as $x) {
                $rows[] = ['Operating Activities', $x['label'], $x['amount']];
            }
            $rows[] = ['Net Operating Cash Flow', '', $d['operating']['total']];
            foreach ($d['investing']['lines'] as $x) {
                $rows[] = ['Investing Activities', $x['label'], $x['amount']];
            }
            $rows[] = ['Net Investing Cash Flow', '', $d['investing']['total']];
            foreach ($d['financing']['lines'] as $x) {
                $rows[] = ['Financing Activities', $x['label'], $x['amount']];
            }
            $rows[] = ['Net Financing Cash Flow', '', $d['financing']['total']];
            $rows[] = ['Net Change in Cash', '', $d['net_change']];
            $rows[] = ['Closing Cash & Bank', '', $d['closing_cash']];
        }

        $content = $format === 'pdf' ? DocumentExport::pdf($title, $rows) : DocumentExport::xlsx($rows);

        return response($content)
            ->header('Content-Type', $format === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
            ->header('Content-Disposition', 'attachment; filename="'.$statement.'.'.$format.'"')
            ->header('Cache-Control', 'private, no-store');
    }
}
