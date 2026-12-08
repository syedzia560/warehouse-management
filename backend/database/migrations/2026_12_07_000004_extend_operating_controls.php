<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipts', fn (Blueprint $t) => $t->dropUnique(['trip_id']));
        Schema::table('goods_receipt_items', fn (Blueprint $t) => $t->dropUnique(['collection_item_id']));
        Schema::table('collection_items', fn (Blueprint $t) => $t->boolean('receiving_closed')->default(false));
        DB::table('collection_items')->whereIn('trip_id', DB::table('collection_trips')->where('status', 'received')->select('id'))->update(['receiving_closed' => true]);
        Schema::create('stock_adjustments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('batch_id')->constrained('inventory_batches');
            $t->date('date');
            $t->string('kind');
            $t->integer('pieces');
            $t->decimal('weight_kg', 14, 3);
            $t->decimal('value_aed', 18, 2);
            $t->decimal('supplier_credit', 18, 2)->default(0);
            $t->unsignedBigInteger('last_movement_id')->default(0);
            $t->text('reason');
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->string('status')->default('pending');
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->timestamps();
        });
        Schema::create('material_adjustments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('lot_id')->constrained('material_lots');
            $t->date('date');
            $t->string('kind');
            $t->decimal('quantity', 14, 3);
            $t->decimal('value_aed', 18, 2);
            $t->unsignedBigInteger('last_movement_id');
            $t->text('reason');
            $t->string('status')->default('pending');
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->timestamps();
        });
        Schema::create('supplier_invoices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('supplier_id')->constrained();
            $t->string('reference');
            $t->date('date');
            $t->date('due_on');
            $t->decimal('amount', 18, 2);
            $t->string('status')->default('matched');
            $t->timestamps();
            $t->unique(['company_id', 'supplier_id', 'reference']);
        });
        Schema::create('supplier_invoice_matches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invoice_id')->constrained('supplier_invoices');
            $t->decimal('preexisting_credit', 18, 2)->default(0);
            $t->foreignId('receipt_item_id')->nullable()->unique()->constrained('goods_receipt_items');
            $t->foreignId('material_lot_id')->nullable()->unique()->constrained('material_lots');
            $t->decimal('amount', 18, 2);
        });
        Schema::create('supplier_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('invoice_id')->constrained('supplier_invoices');
            $t->date('date');
            $t->decimal('amount', 18, 2);
            $t->foreignId('funding_account_id')->constrained('accounts');
            $t->foreignId('journal_entry_id')->constrained();
            $t->timestamps();
        });
        Schema::create('supplier_refunds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('invoice_id')->constrained('supplier_invoices');
            $t->date('date');
            $t->decimal('amount', 18, 2);
            $t->foreignId('funding_account_id')->constrained('accounts');
            $t->foreignId('journal_entry_id')->constrained();
            $t->timestamps();
        });
        Schema::table('stock_reservations', fn (Blueprint $t) => $t->decimal('dispatched_cost', 18, 2)->nullable());
        Schema::create('customer_returns', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('container_id')->constrained();
            $t->foreignId('reservation_id')->constrained('stock_reservations');
            $t->date('date');
            $t->integer('pieces');
            $t->decimal('weight_kg', 14, 3);
            $t->decimal('cost_aed', 18, 2);
            $t->decimal('credit_original', 18, 2);
            $t->decimal('credit_aed', 18, 2);
            $t->decimal('receivable_credit', 18, 2);
            $t->decimal('customer_credit', 18, 2);
            $t->decimal('customer_credit_aed', 18, 2);
            $t->text('reason');
            $t->foreignId('approved_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('customer_refunds', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('return_id')->constrained('customer_returns');
            $t->decimal('book_aed', 18, 2);
            $t->date('date');
            $t->decimal('amount', 18, 2);
            $t->decimal('exchange_rate', 18, 8);
            $t->decimal('amount_aed', 18, 2);
            $t->foreignId('funding_account_id')->constrained('accounts');
            $t->foreignId('journal_entry_id')->constrained();
            $t->timestamps();
        });
        Schema::create('shipment_documents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('container_id')->constrained();
            $t->string('kind');
            $t->string('original_name');
            $t->string('path');
            $t->string('mime');
            $t->string('sha256', 64);
            $t->date('expires_on')->nullable();
            $t->foreignId('uploaded_by')->constrained('users');
            $t->foreignId('verified_by')->nullable()->constrained('users');
            $t->timestamp('verified_at')->nullable();
            $t->text('verification_note')->nullable();
            $t->timestamps();
        });
        Schema::create('shipment_requirements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('container_id')->constrained();
            $t->string('kind');
            $t->boolean('required')->default(true);
            $t->timestamps();
            $t->unique(['container_id', 'kind']);
        });
        Schema::create('payroll_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->date('date');
            $t->date('period_from');
            $t->date('period_to');
            $t->string('reference');
            $t->string('status')->default('draft');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
        });
        Schema::create('payroll_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('payroll_runs');
            $t->foreignId('employee_id')->constrained();
            $t->decimal('gross', 18, 2);
            $t->decimal('deductions', 18, 2)->default(0);
            $t->decimal('net', 18, 2);
            $t->text('deduction_note')->nullable();
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->unique(['run_id', 'employee_id']);
        });
        Schema::create('payroll_line_earnings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('payroll_line_id')->constrained('payroll_lines');
            $t->foreignId('work_entry_id')->constrained('work_entries');
            $t->boolean('active')->default(true);
        });

        DB::statement('CREATE UNIQUE INDEX payroll_earnings_once ON payroll_line_earnings (work_entry_id) WHERE active');
        if (DB::getDriverName() === 'pgsql') {
            foreach (['supplier_payments', 'supplier_refunds', 'supplier_invoice_matches', 'customer_returns', 'customer_refunds'] as $table) {
                DB::unprepared("CREATE TRIGGER immutable_{$table} BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION hides_immutable()");
            }
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION hides_approved_control_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF OLD.status IN ('approved','posted','cancelled') THEN RAISE EXCEPTION 'Approved controls are immutable'; END IF;
 IF TG_OP='DELETE' THEN RAISE EXCEPTION 'Controls cannot be deleted'; END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER immutable_approved_stock_adjustments BEFORE UPDATE OR DELETE ON stock_adjustments FOR EACH ROW EXECUTE FUNCTION hides_approved_control_guard();
CREATE TRIGGER immutable_approved_material_adjustments BEFORE UPDATE OR DELETE ON material_adjustments FOR EACH ROW EXECUTE FUNCTION hides_approved_control_guard();
CREATE TRIGGER immutable_posted_payroll BEFORE UPDATE OR DELETE ON payroll_runs FOR EACH ROW EXECUTE FUNCTION hides_approved_control_guard();
CREATE OR REPLACE FUNCTION hides_payroll_line_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF EXISTS (SELECT 1 FROM payroll_runs WHERE id=OLD.run_id AND status IN ('posted','cancelled')) OR TG_OP='DELETE' THEN RAISE EXCEPTION 'Posted payroll lines are immutable'; END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER immutable_posted_payroll_lines BEFORE UPDATE OR DELETE ON payroll_lines FOR EACH ROW EXECUTE FUNCTION hides_payroll_line_guard();
CREATE OR REPLACE FUNCTION hides_payroll_earnings_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF EXISTS (SELECT 1 FROM payroll_lines l JOIN payroll_runs r ON r.id=l.run_id WHERE l.id=OLD.payroll_line_id AND r.status IN ('posted','cancelled')) THEN RAISE EXCEPTION 'Final payroll earnings are immutable'; END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER immutable_final_payroll_earnings BEFORE UPDATE OR DELETE ON payroll_line_earnings FOR EACH ROW EXECUTE FUNCTION hides_payroll_earnings_guard();
SQL);
            foreach (['supplier_payments', 'supplier_refunds', 'customer_refunds'] as $table) {
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$table}_positive_amount CHECK (amount>0)");
            }
            DB::statement('ALTER TABLE customer_returns ADD CONSTRAINT valid_customer_return CHECK (pieces>0 AND weight_kg>0 AND cost_aed>=0 AND credit_original>0 AND customer_credit>=0 AND receivable_credit>=0 AND customer_credit+receivable_credit=credit_original)');
            DB::statement('ALTER TABLE payroll_lines ADD CONSTRAINT valid_payroll_line CHECK (gross>0 AND deductions>=0 AND net>=0 AND gross-deductions=net)');
        }

    }

    public function down(): void
    {
        foreach (['stock_adjustments', 'material_adjustments', 'supplier_invoices', 'supplier_payments', 'supplier_refunds', 'customer_returns', 'customer_refunds', 'shipment_documents', 'shipment_requirements', 'payroll_runs'] as $table) {
            if (DB::table($table)->exists()) {
                throw new RuntimeException('Operating control records exist. Restore a verified backup instead of discarding source history.');
            }
        }
        if (DB::table('stock_reservations')->whereNotNull('dispatched_cost')->exists()) {
            throw new RuntimeException('Dispatched cost snapshots exist. Restore a verified backup instead of removing this schema.');
        }

        if (DB::table('goods_receipts')->select('trip_id')->groupBy('trip_id')->havingRaw('COUNT(*) > 1')->exists() || DB::table('goods_receipt_items')->select('collection_item_id')->groupBy('collection_item_id')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new RuntimeException('Partial receipts exist. Restore from a verified backup instead of removing this schema.');
        }

        foreach (['customer_refunds', 'customer_returns', 'supplier_refunds', 'payroll_line_earnings', 'payroll_lines', 'payroll_runs', 'shipment_requirements', 'shipment_documents', 'supplier_payments', 'supplier_invoice_matches', 'supplier_invoices', 'material_adjustments', 'stock_adjustments'] as $table) {
            Schema::dropIfExists($table);
        }
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION IF EXISTS hides_payroll_earnings_guard(); DROP FUNCTION IF EXISTS hides_payroll_line_guard(); DROP FUNCTION IF EXISTS hides_approved_control_guard();');
        }
        Schema::table('stock_reservations', fn (Blueprint $t) => $t->dropColumn('dispatched_cost'));
        Schema::table('collection_items', fn (Blueprint $t) => $t->dropColumn('receiving_closed'));
        Schema::table('goods_receipts', fn (Blueprint $t) => $t->unique('trip_id'));
        Schema::table('goods_receipt_items', fn (Blueprint $t) => $t->unique('collection_item_id'));
    }
};
