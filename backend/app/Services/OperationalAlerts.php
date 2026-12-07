<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class OperationalAlerts
{
    public static function generate(): int
    {
        $count = 0;
        $today = now()->timezone('Asia/Dubai')->toDateString();
        foreach (User::where('active', true)->whereNotNull('company_id')->get() as $user) {
            $ids = $user->warehouseIds();
            $events = [];
            if ($user->canDo('operations.view')) {
                foreach (DB::table('material_items')->where('company_id', $user->company_id)->where('active', true)->where('reorder_level', '>', 0)->get() as $material) {
                    foreach ($ids as $w) {
                        $qty = (string) DB::table('material_movements as m')->join('material_lots as l', 'l.id', '=', 'm.lot_id')->where('l.warehouse_id', $w)->where('l.material_id', $material->id)->sum('m.quantity');
                        if (bccomp($qty, (string) $material->reorder_level, 3) < 0) {
                            $events[] = ['low-material-'.$material->id.'-'.$w, 'Low consumables stock', $material->name.' is below its reorder level in warehouse #'.$w.'.'];
                        }
                    }
                }
                foreach (DB::table('shipment_documents')->where('company_id', $user->company_id)->whereIn('warehouse_id', $ids)->whereNotNull('expires_on')->whereBetween('expires_on', [$today, now()->timezone('Asia/Dubai')->addDays(14)->toDateString()])->get() as $doc) {
                    $events[] = ['expiry-'.$doc->id, 'Shipment document expires soon', $doc->kind.' for container #'.$doc->container_id.' expires '.$doc->expires_on.'.'];
                }
            }
            if ($user->canDo('finance.view')) {
                foreach (DB::table('supplier_invoices')->where('company_id', $user->company_id)->whereIn('warehouse_id', $ids)->where('due_on', '<', $today)->where('status', '!=', 'paid')->get() as $invoice) {
                    $balance = (new Operations($user))->supplierInvoiceBalance($invoice->id);
                    if (bccomp($balance['outstanding'], '0', 2) <= 0) {
                        continue;
                    }
                    $events[] = ['overdue-invoice-'.$invoice->id, 'Supplier invoice overdue', 'Invoice '.$invoice->reference.' was due '.$invoice->due_on.'.'];
                }
            }
            foreach ($events as [$key,$title,$body]) {
                $count += DB::table('workspace_notifications')->insertOrIgnore(['company_id' => $user->company_id, 'user_id' => $user->id, 'title' => $title, 'body' => $body, 'kind' => 'warning', 'event_key' => $key.'-'.$today, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        return $count;
    }
}
