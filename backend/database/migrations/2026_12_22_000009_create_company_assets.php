<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_assets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->nullable()->constrained();
            $t->string('reference', 40);
            $t->string('name', 255);
            $t->string('category', 80);
            $t->date('purchase_date');
            $t->unsignedInteger('quantity')->default(1);
            $t->decimal('purchase_cost', 14, 2);
            $t->decimal('current_value', 14, 2);
            $t->string('acquisition_mode', 30)->default('paid');
            $t->string('vendor', 150)->nullable();
            $t->string('serial_number', 120)->nullable();
            $t->string('location', 150)->nullable();
            $t->string('status', 30)->default('active');
            $t->foreignId('funding_account_id')->nullable()->constrained('accounts');
            $t->foreignId('journal_entry_id')->nullable()->constrained('journal_entries');
            $t->text('notes')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
            $t->index(['company_id', 'warehouse_id', 'status']);
            $t->index(['company_id', 'purchase_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_assets');
    }
};
