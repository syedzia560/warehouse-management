<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_assets', function (Blueprint $t) {
            $t->decimal('salvage_value', 14, 2)->default(0)->after('current_value');
            $t->unsignedInteger('useful_life_months')->nullable()->after('salvage_value');
            $t->decimal('depreciation_amount', 14, 2)->default(0)->after('useful_life_months');
            $t->decimal('accumulated_depreciation', 14, 2)->default(0)->after('depreciation_amount');
        });
    }

    public function down(): void
    {
        Schema::table('company_assets', function (Blueprint $t) {
            $t->dropColumn(['salvage_value', 'useful_life_months', 'depreciation_amount', 'accumulated_depreciation']);
        });
    }
};
