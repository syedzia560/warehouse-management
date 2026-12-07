<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class Audit
{
    public static function record(string $action, string $entity, int $id, array $details = [], ?int $company = null): void
    {
        DB::table('audit_logs')->insert(['company_id' => $company ?? auth()->user()?->company_id, 'user_id' => auth()->id(), 'action' => $action, 'entity' => $entity, 'entity_id' => $id, 'details' => json_encode($details), 'ip_address' => request()->ip(), 'created_at' => now()]);
    }
}
