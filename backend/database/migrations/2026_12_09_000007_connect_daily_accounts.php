<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('simple_deliveries', fn (Blueprint $t) => $t->foreignId('customer_id')->nullable()->constrained('customers'));
        Schema::create('simple_purchases', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->foreignId('lot_id')->unique()->constrained('material_lots');
            $t->foreignId('supplier_invoice_id')->nullable()->constrained('supplier_invoices');
            $t->string('invoice_reference')->nullable();
            $t->date('due_on')->nullable();
            $t->foreignId('funding_account_id')->nullable()->constrained('accounts');
            $t->decimal('amount', 18, 2);
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
        });
        Schema::create('simple_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->nullable()->constrained();
            $t->string('kind');
            $t->string('source_type');
            $t->unsignedBigInteger('source_id');
            $t->date('date');
            $t->text('reason');
            $t->json('payload');
            $t->foreignId('journal_entry_id')->nullable()->constrained();
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->index(['company_id', 'source_type', 'source_id']);
        });
        Schema::create('simple_return_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('event_id')->constrained('simple_events');
            $t->foreignId('delivery_line_id')->constrained('simple_delivery_lines');
            $t->decimal('quantity', 18, 3);
            $t->decimal('weight_kg', 18, 3)->nullable();
            $t->decimal('cost', 18, 2);
        });
        if (DB::getDriverName() === 'pgsql') {
            foreach (['simple_purchases', 'simple_events', 'simple_return_lines'] as $table) {
                DB::unprepared("CREATE TRIGGER immutable_{$table} BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION hides_immutable()");
            }
        }
    }

    public function down(): void
    {
        if (DB::table('simple_events')->exists() || DB::table('simple_purchases')->exists()) {
            throw new RuntimeException('Financial history exists.');
        }
        Schema::dropIfExists('simple_return_lines');
        Schema::dropIfExists('simple_events');
        Schema::dropIfExists('simple_purchases');
        Schema::table('simple_deliveries', fn (Blueprint $t) => $t->dropConstrainedForeignId('customer_id'));
    }
};
