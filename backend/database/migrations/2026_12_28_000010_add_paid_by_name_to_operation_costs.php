<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('operation_costs', function (Blueprint $t) {
            $t->string('paid_by_name', 120)->nullable()->after('description');
        });
    }

    public function down(): void
    {
        Schema::table('operation_costs', function (Blueprint $t) {
            $t->dropColumn('paid_by_name');
        });
    }
};
