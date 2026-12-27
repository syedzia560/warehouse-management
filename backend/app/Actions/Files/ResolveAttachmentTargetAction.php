<?php

namespace App\Actions\Files;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class ResolveAttachmentTargetAction
{
    /**
     * Map canonical related_type keys to table, permissions, scope, and reference metadata.
     *
     * @var array<string, array{
     *     table: string,
     *     read: string,
     *     write: string,
     *     warehouse_column: ?string,
     *     reference_column: ?string,
     *     date_column: ?string,
     *     super_admin_only_write?: bool
     * }>
     */
    public const TARGETS = [
        // Tier 1: Daily operations & evidence
        'purchase' => [
            'table' => 'simple_purchases',
            'read' => 'finance.view',
            'write' => 'operations.manage',
            'warehouse_column' => 'warehouse_id',
            'reference_column' => 'pickup_reference',
            'date_column' => null,
        ],
        'delivery' => [
            'table' => 'simple_deliveries',
            'read' => 'operations.view',
            'write' => 'operations.manage',
            'warehouse_column' => 'warehouse_id',
            'reference_column' => 'reference',
            'date_column' => 'date',
        ],
        'expense' => [
            'table' => 'operation_costs',
            'read' => 'finance.view',
            'write' => 'finance.post',
            'warehouse_column' => 'warehouse_id',
            'reference_column' => 'reference',
            'date_column' => 'date',
        ],
        'simple_event' => [
            'table' => 'simple_events',
            'read' => 'finance.view',
            'write' => 'operations.manage',
            'warehouse_column' => 'warehouse_id',
            'reference_column' => null,
            'date_column' => 'date',
        ],

        // Tier 2: Payments, salaries & accounting
        'supplier_payment' => [
            'table' => 'supplier_payments',
            'read' => 'finance.view',
            'write' => 'finance.post',
            'warehouse_column' => 'warehouse_id',
            'reference_column' => null,
            'date_column' => 'date',
        ],
        'delivery_receipt' => [
            'table' => 'simple_delivery_receipts',
            'read' => 'finance.view',
            'write' => 'finance.post',
            'warehouse_column' => 'warehouse_id',
            'reference_column' => null,
            'date_column' => 'date',
        ],
        'expense_payment' => [
            'table' => 'simple_events',
            'read' => 'finance.view',
            'write' => 'finance.post',
            'warehouse_column' => 'warehouse_id',
            'reference_column' => null,
            'date_column' => 'date',
        ],
        'employee' => [
            'table' => 'employees',
            'read' => 'hr.view',
            'write' => 'hr.manage',
            'warehouse_column' => 'warehouse_id',
            'reference_column' => 'reference',
            'date_column' => null,
        ],
        'employee_payment' => [
            'table' => 'employee_payments',
            'read' => 'hr.view',
            'write' => 'hr.pay',
            'warehouse_column' => 'warehouse_id',
            'reference_column' => null,
            'date_column' => 'date',
        ],
        'work' => [
            'table' => 'work_entries',
            'read' => 'hr.view',
            'write' => 'hr.manage',
            'warehouse_column' => 'warehouse_id',
            'reference_column' => null,
            'date_column' => 'date',
        ],

        // Tier 3: Master records & journals
        'journal_entry' => [
            'table' => 'journal_entries',
            'read' => 'finance.view',
            'write' => 'finance.post',
            'warehouse_column' => 'warehouse_id',
            'reference_column' => 'reference',
            'date_column' => 'date',
        ],
        'supplier' => [
            'table' => 'suppliers',
            'read' => 'masters.view',
            'write' => 'masters.create',
            'warehouse_column' => null,
            'reference_column' => 'reference',
            'date_column' => null,
        ],
        'customer' => [
            'table' => 'customers',
            'read' => 'masters.view',
            'write' => 'masters.create',
            'warehouse_column' => null,
            'reference_column' => 'reference',
            'date_column' => null,
        ],
        'vehicle' => [
            'table' => 'vehicles',
            'read' => 'masters.view',
            'write' => 'masters.create',
            'warehouse_column' => null,
            'reference_column' => 'plate_number',
            'date_column' => null,
        ],
        'warehouse' => [
            'table' => 'warehouses',
            'read' => 'operations.view',
            'write' => 'warehouses.manage',
            'warehouse_column' => 'id',
            'reference_column' => 'name',
            'date_column' => null,
        ],
    ];

    /**
     * Resolve and authorize an attachment target record.
     *
     * @return array{
     *     company_id: int,
     *     company_name: string,
     *     warehouse_id: ?int,
     *     warehouse_name: string,
     *     related_type: string,
     *     related_id: int,
     *     related_reference: string,
     *     period_ym: string
     * }
     */
    public function execute(User $actor, string $relatedType, int $relatedId, string $mode = 'read'): array
    {
        abort_unless($actor->company_id, 409, 'Complete onboarding first.');
        abort_unless(isset(self::TARGETS[$relatedType]), 422, 'Unsupported document attachment module.');

        $cfg = self::TARGETS[$relatedType];
        $permission = $mode === 'write' ? $cfg['write'] : $cfg['read'];

        // Allow finance.post users to upload evidence on purchases/simple_events as well.
        $allowed = $actor->canDo($permission);
        if (! $allowed && $mode === 'write' && in_array($relatedType, ['purchase', 'simple_event'], true)) {
            $allowed = $actor->canDo('finance.post');
        }
        if (! $allowed && $mode === 'write' && in_array($relatedType, ['supplier', 'customer', 'vehicle'], true)) {
            $allowed = $actor->canDo('masters.edit');
        }
        if (! $allowed && $mode === 'write' && $relatedType === 'employee') {
            $allowed = $actor->canDo('hr.pay');
        }
        abort_unless($allowed, 403, 'You do not have permission to manage documents for this record.');

        $query = DB::table($cfg['table'])
            ->where('company_id', $actor->company_id)
            ->where('id', $relatedId);

        if ($relatedType === 'expense_payment') {
            $query->where('kind', 'expense-payment');
        }

        $row = $query->first();
        abort_unless($row, 404, 'Target record not found.');

        $warehouseId = null;
        if ($cfg['warehouse_column'] !== null) {
            $rawWh = $row->{$cfg['warehouse_column']} ?? null;
            if ($rawWh !== null) {
                $warehouseId = (int) $rawWh;
                abort_unless(
                    in_array($warehouseId, $actor->warehouseIds(true), true),
                    403,
                    'You do not have access to this warehouse.',
                );
            } elseif (! $actor->isSuperAdmin()) {
                abort(403, 'Only Super Admin can access company-wide records.');
            }
        }

        $companyName = (string) (DB::table('companies')->where('id', $actor->company_id)->value('name') ?? 'Company-'.$actor->company_id);
        $warehouseName = $warehouseId
            ? (string) (DB::table('warehouses')->where('id', $warehouseId)->value('name') ?? 'Warehouse-'.$warehouseId)
            : 'Company';

        $ref = null;
        if ($cfg['reference_column'] !== null && ! empty($row->{$cfg['reference_column']})) {
            $ref = (string) $row->{$cfg['reference_column']};
        } elseif ($relatedType === 'purchase' && ! empty($row->lot_id)) {
            $ref = (string) (DB::table('material_lots')->where('id', $row->lot_id)->value('reference') ?? 'PUR-'.$relatedId);
        } elseif ($relatedType === 'supplier_payment') {
            $ref = 'SPAY-'.$relatedId;
        } elseif ($relatedType === 'delivery_receipt') {
            $ref = 'DRCT-'.$relatedId;
        } elseif ($relatedType === 'expense_payment') {
            $ref = 'EPAY-'.$relatedId;
        } elseif ($relatedType === 'employee_payment') {
            $ref = 'EMPP-'.$relatedId;
        } elseif ($relatedType === 'work') {
            $ref = 'WRK-'.$relatedId;
        } else {
            $ref = strtoupper(str_replace('_', '-', $relatedType)).'-'.$relatedId;
        }

        $rawDate = $cfg['date_column'] !== null ? ($row->{$cfg['date_column']} ?? null) : null;
        if (! $rawDate && isset($row->created_at)) {
            $rawDate = (string) $row->created_at;
        }
        $periodYm = ($rawDate && preg_match('/^(\d{4}-\d{2})/', (string) $rawDate, $m))
            ? $m[1]
            : now()->timezone('Asia/Dubai')->format('Y-m');

        return [
            'company_id' => (int) $actor->company_id,
            'company_name' => $companyName,
            'warehouse_id' => $warehouseId,
            'warehouse_name' => $warehouseName,
            'related_type' => $relatedType,
            'related_id' => $relatedId,
            'related_reference' => mb_substr($ref, 0, 80),
            'period_ym' => $periodYm,
        ];
    }
}
