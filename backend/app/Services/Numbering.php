<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class Numbering
{
    public static function next(int $company, string $prefix): string
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Document numbering requires a transaction.');
        }
        $format = DB::table('document_number_formats')->where('company_id', $company)->where('document_type', $prefix)->first();
        // Call only inside an enclosing transaction. UPSERT and row lock serialize concurrent requests.
        DB::table('document_sequences')->insertOrIgnore(['company_id' => $company, 'prefix' => $prefix, 'value' => 0]);
        $sequence = DB::table('document_sequences')->where('company_id', $company)->where('prefix', $prefix)->lockForUpdate()->first();
        $next = $sequence->value + 1;
        DB::table('document_sequences')->where('id', $sequence->id)->update(['value' => $next]);

        return ($format?->prefix ?? $prefix).'-'.str_pad((string) $next, $format?->padding ?? 6, '0', STR_PAD_LEFT);
    }
}
