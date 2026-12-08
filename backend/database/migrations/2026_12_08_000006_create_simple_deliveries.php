<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('simple_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->string('reference');
            $t->date('date');
            $t->string('destination');
            $t->text('notes')->nullable();
            $t->decimal('sale_amount', 18, 2)->default(0);
            $t->decimal('stock_cost', 18, 2);
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
        });
        Schema::create('simple_delivery_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('delivery_id')->constrained('simple_deliveries');
            $t->foreignId('lot_id')->nullable()->constrained('material_lots');
            $t->foreignId('batch_id')->nullable()->constrained('inventory_batches');
            $t->decimal('quantity', 18, 3);
            $t->decimal('weight_kg', 18, 3)->nullable();
            $t->decimal('cost', 18, 2);
        });
        Schema::create('simple_delivery_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('delivery_id')->constrained('simple_deliveries');
            $t->date('date');
            $t->decimal('amount', 18, 2);
            $t->foreignId('funding_account_id')->constrained('accounts');
            $t->foreignId('journal_entry_id')->constrained();
            $t->timestamps();
        });
        if (DB::getDriverName() === 'pgsql') {
            foreach (['simple_deliveries', 'simple_delivery_lines', 'simple_delivery_receipts'] as $table) {
                DB::unprepared("CREATE TRIGGER immutable_{$table} BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION hides_immutable()");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('simple_deliveries')->exists()) {
            throw new RuntimeException('Delivery history exists; keep the source records.');
        }
        Schema::dropIfExists('simple_delivery_receipts');
        Schema::dropIfExists('simple_delivery_lines');
        Schema::dropIfExists('simple_deliveries');
    }
};
