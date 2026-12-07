<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouses', function (Blueprint $t) {
            $t->boolean('active')->default(true);
        });
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('all_warehouses')->default(false);
        });
        Schema::create('user_warehouses', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->primary(['user_id', 'warehouse_id']);
        });
        DB::table('users')->whereIn('role_id', DB::table('roles')->whereIn('name', ['Owner', 'Accountant'])->pluck('id'))->update(['all_warehouses' => true]);
        Schema::table('journal_entries', function (Blueprint $t) {
            $t->foreignId('warehouse_id')->nullable()->constrained();
        });
        Schema::table('journal_entry_lines', function (Blueprint $t) {
            $t->foreignId('warehouse_id')->nullable()->constrained();
            $t->index(['warehouse_id', 'account_id']);
        });
        Schema::create('operation_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->uuid('key');
            $t->string('action');
            $t->string('request_hash', 64);
            $t->json('result');
            $t->timestamp('created_at');
            $t->unique(['company_id', 'key']);
        });
        Schema::create('employees', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('user_id')->nullable()->unique()->constrained();
            $t->string('reference');
            $t->string('name');
            $t->string('job_title');
            $t->string('phone')->nullable();
            $t->date('starts_on');
            $t->string('payment_basis');
            $t->decimal('rate', 18, 2)->default(0);
            $t->text('notes')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
        });
        Schema::create('employee_rates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('employee_id')->constrained();
            $t->string('job_type');
            $t->string('basis');
            $t->decimal('rate', 18, 2);
            $t->timestamps();
            $t->unique(['employee_id', 'job_type', 'basis']);
        });
        Schema::create('collection_trips', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('driver_id')->constrained('employees');
            $t->foreignId('vehicle_id')->constrained();
            $t->string('reference');
            $t->date('date');
            $t->string('allocation_basis')->default('pieces');
            $t->string('status')->default('collecting');
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
        });
        Schema::create('collection_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('trip_id')->constrained('collection_trips');
            $t->foreignId('supplier_id')->constrained();
            $t->foreignId('species_id')->constrained('species');
            $t->integer('collected_pieces');
            $t->decimal('collected_kg', 14, 3);
            $t->string('purchase_basis');
            $t->decimal('rate', 18, 2);
            $t->text('notes')->nullable();
            $t->timestamps();
        });
        Schema::create('goods_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('trip_id')->unique()->constrained('collection_trips');
            $t->string('reference');
            $t->date('date');
            $t->foreignId('approved_by')->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
        });
        Schema::create('goods_receipt_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('goods_receipt_id')->constrained();
            $t->foreignId('collection_item_id')->unique()->constrained();
            $t->integer('received_pieces');
            $t->integer('accepted_pieces');
            $t->decimal('received_kg', 14, 3);
            $t->decimal('accepted_kg', 14, 3);
            $t->decimal('purchase_cost', 18, 2);
            $t->decimal('transport_cost', 18, 2);
            $t->text('discrepancy_reason')->nullable();
        });
        Schema::table('inventory_batches', function (Blueprint $t) {
            $t->foreignId('supplier_id')->nullable()->change();
            $t->foreignId('warehouse_id')->nullable()->constrained();
            $t->foreignId('receipt_item_id')->nullable()->constrained('goods_receipt_items');
            $t->string('grade')->nullable();
        });
        DB::table('inventory_batches')->orderBy('id')->each(function ($b) {
            DB::table('inventory_batches')->where('id', $b->id)->update(['warehouse_id' => DB::table('locations')->where('id', $b->location_id)->value('warehouse_id')]);
        });
        Schema::create('material_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('name');
            $t->string('kind');
            $t->string('unit');
            $t->decimal('reorder_level', 14, 3)->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'name']);
        });
        Schema::create('material_lots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('material_id')->constrained('material_items');
            $t->foreignId('supplier_id')->nullable()->constrained();
            $t->string('reference');
            $t->date('date');
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
        });
        Schema::create('material_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('lot_id')->constrained('material_lots');
            $t->decimal('quantity', 14, 3);
            $t->decimal('value_aed', 18, 2);
            $t->string('reason');
            $t->foreignId('created_by')->constrained('users');
            $t->timestamp('created_at');
        });
        Schema::create('processing_orders', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('species_id')->constrained('species');
            $t->string('reference');
            $t->date('date');
            $t->string('status')->default('in_progress');
            $t->integer('input_pieces');
            $t->decimal('input_kg', 14, 3);
            $t->decimal('input_cost', 18, 2);
            $t->integer('normal_loss_pieces')->default(0);
            $t->integer('abnormal_loss_pieces')->default(0);
            $t->decimal('abnormal_loss_cost', 18, 2)->default(0);
            $t->date('completed_on')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
        });
        Schema::create('processing_inputs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('processing_id')->constrained('processing_orders');
            $t->foreignId('batch_id')->constrained('inventory_batches');
            $t->integer('pieces');
            $t->decimal('weight_kg', 14, 3);
            $t->decimal('cost', 18, 2);
        });
        Schema::create('material_consumption', function (Blueprint $t) {
            $t->id();
            $t->foreignId('processing_id')->constrained('processing_orders');
            $t->foreignId('lot_id')->constrained('material_lots');
            $t->decimal('quantity', 14, 3);
            $t->decimal('cost', 18, 2);
        });
        Schema::create('processing_outputs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('processing_id')->constrained('processing_orders');
            $t->foreignId('batch_id')->unique()->constrained('inventory_batches');
            $t->integer('pieces');
            $t->decimal('weight_kg', 14, 3);
            $t->decimal('cost', 18, 2);
        });
        Schema::create('batch_lineage', function (Blueprint $t) {
            $t->id();
            $t->foreignId('source_batch_id')->constrained('inventory_batches');
            $t->foreignId('batch_id')->constrained('inventory_batches');
            $t->string('kind');
            $t->unique(['source_batch_id', 'batch_id']);
        });
        Schema::create('confirmed_sales', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('customer_id')->constrained();
            $t->string('reference');
            $t->date('date');
            $t->string('destination');
            $t->char('currency', 3);
            $t->decimal('exchange_rate', 20, 8);
            $t->decimal('amount', 18, 2);
            $t->decimal('amount_aed', 18, 2);
            $t->string('recognition');
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
        });
        Schema::create('containers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('sale_id')->constrained('confirmed_sales');
            $t->string('reference');
            $t->string('container_number');
            $t->string('seal_number')->nullable();
            $t->date('date');
            $t->string('status')->default('reserved');
            $t->decimal('revenue', 18, 2);
            $t->decimal('revenue_aed', 18, 2);
            $t->decimal('stock_cost', 18, 2)->default(0);
            $t->decimal('receivable_aed', 18, 2)->default(0);
            $t->boolean('recognized')->default(false);
            $t->date('dispatched_on')->nullable();
            $t->date('delivered_on')->nullable();
            $t->text('authorization_note')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
            $t->unique(['company_id', 'container_number']);
        });
        Schema::create('stock_reservations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('container_id')->constrained('containers');
            $t->foreignId('batch_id')->constrained('inventory_batches');
            $t->integer('pieces');
            $t->decimal('weight_kg', 14, 3);
            $t->boolean('active')->default(true);
            $t->unique(['container_id', 'batch_id']);
        });
        Schema::create('expense_bills', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->string('bill_reference');
            $t->date('date');
            $t->string('description');
            $t->string('category');
            $t->decimal('total_amount', 18, 2);
            $t->timestamps();
            $t->unique(['company_id', 'bill_reference']);
        });
        Schema::create('operation_costs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('bill_id')->nullable()->constrained('expense_bills');
            $t->string('reference');
            $t->date('date');
            $t->string('category');
            $t->string('description');
            $t->decimal('amount', 18, 2);
            $t->foreignId('trip_id')->nullable()->constrained('collection_trips');
            $t->foreignId('processing_id')->nullable()->constrained('processing_orders');
            $t->foreignId('container_id')->nullable()->constrained('containers');
            $t->foreignId('employee_id')->nullable()->constrained();
            $t->foreignId('journal_entry_id')->nullable()->unique()->constrained();
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
        });
        Schema::create('work_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('employee_id')->constrained();
            $t->foreignId('cost_id')->unique()->constrained('operation_costs');
            $t->date('date');
            $t->string('job_type');
            $t->string('basis');
            $t->decimal('quantity', 14, 3);
            $t->decimal('rate', 18, 2);
            $t->decimal('amount', 18, 2);
            $t->timestamps();
        });
        Schema::create('employee_payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('employee_id')->constrained();
            $t->date('date');
            $t->string('kind');
            $t->decimal('amount', 18, 2);
            $t->foreignId('journal_entry_id')->unique()->constrained();
            $t->timestamps();
        });
        Schema::create('employee_attendance', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('employee_id')->constrained();
            $t->date('date');
            $t->decimal('hours', 5, 2);
            $t->text('notes')->nullable();
            $t->timestamps();
            $t->unique(['employee_id', 'date']);
        });
        Schema::create('employee_leave', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('employee_id')->constrained();
            $t->string('kind');
            $t->date('starts_on');
            $t->date('ends_on');
            $t->string('status');
            $t->text('notes')->nullable();
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamps();
        });
        Schema::create('material_issues', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('lot_id')->constrained('material_lots');
            $t->foreignId('processing_id')->nullable()->constrained('processing_orders');
            $t->foreignId('container_id')->nullable()->constrained('containers');
            $t->date('date');
            $t->string('purpose');
            $t->decimal('quantity', 14, 3);
            $t->decimal('cost', 18, 2);
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->timestamps();
        });
        Schema::create('customer_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('container_id')->constrained('containers');
            $t->date('date');
            $t->decimal('amount', 18, 2);
            $t->decimal('exchange_rate', 20, 8);
            $t->decimal('amount_aed', 18, 2);
            $t->decimal('ar_settled_aed', 18, 2)->default(0);
            $t->boolean('was_advance');
            $t->foreignId('journal_entry_id')->unique()->constrained();
            $t->timestamps();
        });
        Schema::create('stock_transfers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('destination_warehouse_id')->constrained('warehouses');
            $t->foreignId('source_batch_id')->constrained('inventory_batches');
            $t->foreignId('batch_id')->unique()->constrained('inventory_batches');
            $t->integer('pieces');
            $t->decimal('weight_kg', 14, 3);
            $t->decimal('cost', 18, 2);
            $t->date('date');
            $t->timestamps();
        });
        Schema::table('stock_movements', fn (Blueprint $t) => $t->index(['batch_id', 'created_at']));
        Schema::table('inventory_batches', fn (Blueprint $t) => $t->index(['company_id', 'warehouse_id', 'status']));
        Schema::table('material_movements', fn (Blueprint $t) => $t->index(['lot_id', 'created_at']));
        Schema::table('stock_reservations', fn (Blueprint $t) => $t->index(['batch_id', 'active']));
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION hides_stock_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE p bigint; w numeric; v numeric;
BEGIN
 PERFORM 1 FROM inventory_batches WHERE id=NEW.batch_id AND company_id=NEW.company_id FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'Invalid stock company'; END IF;
 SELECT COALESCE(SUM(pieces),0),COALESCE(SUM(weight_kg),0),COALESCE(SUM(value_aed),0) INTO p,w,v FROM stock_movements WHERE batch_id=NEW.batch_id;
 IF p+NEW.pieces<0 OR w+NEW.weight_kg<0 OR v+NEW.value_aed<0 THEN RAISE EXCEPTION 'Stock cannot become negative'; END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER stock_nonnegative BEFORE INSERT ON stock_movements FOR EACH ROW EXECUTE FUNCTION hides_stock_guard();
CREATE OR REPLACE FUNCTION hides_material_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE q numeric; v numeric;
BEGIN
 PERFORM 1 FROM material_lots WHERE id=NEW.lot_id AND company_id=NEW.company_id FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'Invalid material company'; END IF;
 SELECT COALESCE(SUM(quantity),0),COALESCE(SUM(value_aed),0) INTO q,v FROM material_movements WHERE lot_id=NEW.lot_id;
 IF q+NEW.quantity<0 OR v+NEW.value_aed<0 THEN RAISE EXCEPTION 'Materials cannot become negative'; END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER material_nonnegative BEFORE INSERT ON material_movements FOR EACH ROW EXECUTE FUNCTION hides_material_guard();
CREATE TRIGGER immutable_batches BEFORE UPDATE OR DELETE ON inventory_batches FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_material_issues BEFORE UPDATE OR DELETE ON material_issues FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_material_lots BEFORE UPDATE OR DELETE ON material_lots FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_operation_costs BEFORE UPDATE OR DELETE ON operation_costs FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_expense_bills BEFORE UPDATE OR DELETE ON expense_bills FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_work_entries BEFORE UPDATE OR DELETE ON work_entries FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_employee_payments BEFORE UPDATE OR DELETE ON employee_payments FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_customer_receipts BEFORE UPDATE OR DELETE ON customer_receipts FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_confirmed_sales BEFORE UPDATE OR DELETE ON confirmed_sales FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_receipts BEFORE UPDATE OR DELETE ON goods_receipts FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_receipt_items BEFORE UPDATE OR DELETE ON goods_receipt_items FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_material_movements BEFORE UPDATE OR DELETE ON material_movements FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE OR REPLACE FUNCTION hides_container_warehouse_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
 IF NOT EXISTS (SELECT 1 FROM containers c JOIN inventory_batches b ON b.id=NEW.batch_id WHERE c.id=NEW.container_id AND c.warehouse_id=b.warehouse_id AND c.company_id=b.company_id) THEN RAISE EXCEPTION 'Container batches must belong to its warehouse'; END IF;
 RETURN NEW;
END; $$;
CREATE TRIGGER container_warehouse_guard BEFORE INSERT OR UPDATE ON stock_reservations FOR EACH ROW EXECUTE FUNCTION hides_container_warehouse_guard();
SQL);
        }
    }

    public function down(): void
    {
        Schema::table('stock_movements', fn (Blueprint $t) => $t->dropIndex(['batch_id', 'created_at']));
        Schema::table('inventory_batches', fn (Blueprint $t) => $t->dropIndex(['company_id', 'warehouse_id', 'status']));
        if (DB::getDriverName() === 'pgsql') {
            foreach (['hides_container_warehouse_guard', 'hides_material_guard', 'hides_stock_guard'] as $fn) {
                DB::statement('DROP FUNCTION IF EXISTS '.$fn.'() CASCADE');
            }
        }
        foreach (['stock_transfers', 'material_issues', 'customer_receipts', 'employee_leave', 'employee_attendance', 'employee_payments', 'work_entries', 'operation_costs', 'expense_bills', 'stock_reservations', 'containers', 'confirmed_sales', 'batch_lineage', 'processing_outputs', 'material_consumption', 'processing_inputs', 'processing_orders', 'material_movements', 'material_lots', 'material_items'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('inventory_batches', function (Blueprint $t) {
            $t->dropConstrainedForeignId('receipt_item_id');
            $t->dropConstrainedForeignId('warehouse_id');
            $t->dropColumn('grade');
        });
        foreach (['goods_receipt_items', 'goods_receipts', 'collection_items', 'collection_trips', 'employee_rates', 'employees', 'operation_requests', 'user_warehouses'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('journal_entry_lines', function (Blueprint $t) {
            $t->dropIndex(['warehouse_id', 'account_id']);
            $t->dropConstrainedForeignId('warehouse_id');
        });
        Schema::table('journal_entries', fn (Blueprint $t) => $t->dropConstrainedForeignId('warehouse_id'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('all_warehouses'));
        Schema::table('warehouses', fn (Blueprint $t) => $t->dropColumn('active'));
    }
};
