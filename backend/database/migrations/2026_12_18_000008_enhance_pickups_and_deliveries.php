<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('simple_purchases', function (Blueprint $t) {
            $t->string('pickup_reference', 40)->nullable()->index();
            $t->decimal('unit_price', 18, 2)->nullable();
            $t->string('line_note', 255)->nullable();
            $t->index(['company_id', 'pickup_reference']);
        });
        Schema::table('simple_delivery_lines', function (Blueprint $t) {
            $t->decimal('sale_amount', 18, 2)->nullable();
            $t->decimal('unit_sale_price', 18, 2)->nullable();
            $t->string('line_note', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('simple_delivery_lines', function (Blueprint $t) {
            $t->dropColumn(['sale_amount', 'unit_sale_price', 'line_note']);
        });
        Schema::table('simple_purchases', function (Blueprint $t) {
            $t->dropIndex(['company_id', 'pickup_reference']);
            $t->dropIndex(['pickup_reference']);
            $t->dropColumn(['pickup_reference', 'unit_price', 'line_note']);
        });
    }
};
