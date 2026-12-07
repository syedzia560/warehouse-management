<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Accounting
{
    public static function post(int $company, array $data): int
    {
        return DB::transaction(function () use ($company, $data) {
            // One company lock serializes posting against period closure and source resubmissions.
            DB::table('companies')->where('id', $company)->lockForUpdate()->first();
            $existing = DB::table('journal_entries')->where('company_id', $company)->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                $hash = hash('sha256', json_encode($data));
                if (! hash_equals($existing->request_hash, $hash)) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This key was already used for different journal data.']);
                }

                return $existing->id;
            }
            if (DB::table('financial_periods')->where('company_id', $company)->where('starts_on', '<=', $data['date'])->where('ends_on', '>=', $data['date'])->where('locked', true)->exists()) {
                throw ValidationException::withMessages(['date' => 'This accounting period is locked.']);
            }
            $debits = '0.00';
            $credits = '0.00';
            foreach ($data['lines'] as $line) {
                $debit = (string) ($line['debit'] ?? '0');
                $credit = (string) ($line['credit'] ?? '0');
                if (! preg_match('/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/', $debit) || ! preg_match('/^(?:0|[1-9][0-9]{0,12})(?:\.[0-9]{1,2})?$/', $credit)) {
                    throw ValidationException::withMessages(['lines' => 'Journal amounts must be nonnegative fixed decimals with at most two decimal places.']);
                }
                if ((bccomp($debit, '0', 2) > 0) === (bccomp($credit, '0', 2) > 0)) {
                    throw ValidationException::withMessages(['lines' => 'Each line must have either a debit or a credit.']);
                }
                if (! DB::table('accounts')->where('company_id', $company)->where('id', $line['account_id'])->where('active', true)->lockForUpdate()->first()) {
                    throw ValidationException::withMessages(['lines' => 'Select an active company account.']);
                }
                $warehouse = $line['warehouse_id'] ?? $data['warehouse_id'] ?? null;
                if ($warehouse && ! DB::table('warehouses')->where('company_id', $company)->where('id', $warehouse)->exists()) {
                    throw ValidationException::withMessages(['warehouse_id' => 'Invalid journal warehouse.']);
                }
                $key = DB::table('accounts')->where('id', $line['account_id'])->value('system_key');
                if (($data['source_type'] ?? 'manual') === 'manual' && in_array($key, ['raw_inventory', 'finished_inventory', 'materials', 'wip', 'transit', 'collection_clearing'])) {
                    throw ValidationException::withMessages(['lines' => 'Use stock operations to post inventory accounts.']);
                }
                $debits = bcadd($debits, $debit, 2);
                $credits = bcadd($credits, $credit, 2);
            }
            if (count($data['lines']) < 2 || bccomp($debits, $credits, 2) !== 0 || bccomp($debits, '0', 2) <= 0) {
                throw ValidationException::withMessages(['lines' => 'Journal must contain at least two lines with equal, positive debits and credits.']);
            }
            $id = DB::table('journal_entries')->insertGetId([
                'warehouse_id' => $data['warehouse_id'] ?? null, 'company_id' => $company, 'reference' => Numbering::next($company, 'JV'), 'date' => $data['date'],
                'description' => $data['description'], 'source_type' => $data['source_type'] ?? 'manual',
                'idempotency_key' => $data['idempotency_key'], 'request_hash' => hash('sha256', json_encode($data)),
                'reverses_id' => $data['reverses_id'] ?? null, 'currency' => 'AED', 'exchange_rate' => '1.00000000',
                'created_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach ($data['lines'] as $line) {
                DB::table('journal_entry_lines')->insert([
                    'warehouse_id' => $line['warehouse_id'] ?? $data['warehouse_id'] ?? null, 'journal_entry_id' => $id, 'account_id' => $line['account_id'], 'debit' => $line['debit'] ?? '0', 'credit' => $line['credit'] ?? '0',
                ]);
            }
            Audit::record('posted', 'journal_entries', $id, ['reference' => DB::table('journal_entries')->where('id', $id)->value('reference')]);

            return $id;
        }, 3);
    }

    public static function trialBalance(int $company, ?string $from = null, ?string $to = null, ?array $warehouseIds = null): array
    {
        $totals = DB::table('journal_entry_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')
            ->where('j.company_id', $company)->when($warehouseIds !== null, fn ($q) => $q->whereIn('l.warehouse_id', $warehouseIds))->when($from, fn ($q) => $q->where('j.date', '>=', $from))->when($to, fn ($q) => $q->where('j.date', '<=', $to))
            ->selectRaw('l.account_id, SUM(l.debit) as debit, SUM(l.credit) as credit')->groupBy('l.account_id');

        return DB::table('accounts as a')->leftJoinSub($totals, 't', fn ($j) => $j->on('a.id', '=', 't.account_id'))->where('a.company_id', $company)
            ->selectRaw('a.id, a.code, a.name, a.type, COALESCE(t.debit,0) as debit, COALESCE(t.credit,0) as credit, COALESCE(t.debit,0)-COALESCE(t.credit,0) as balance')->orderBy('a.code')->get()->all();
    }
}
