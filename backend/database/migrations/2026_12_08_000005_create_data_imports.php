<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_imports', function (Blueprint $t) {
            $t->id();
            $t->uuid('key')->unique();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('warehouse_id')->nullable()->constrained();
            $t->string('resource');
            $t->string('file_hash', 64);
            $t->date('date');
            $t->json('rows');
            $t->json('errors');
            $t->json('result')->nullable();
            $t->string('status')->default('preview');
            $t->timestamp('expires_at');
            $t->timestamps();
            $t->index(['company_id', 'resource', 'file_hash']);
        });
    }

    public function down(): void
    {
        if (DB::table('data_imports')->where('status', 'committed')->exists()) {
            throw new RuntimeException('Committed imports exist; retain their audit history.');
        }
        Schema::dropIfExists('data_imports');
    }
};
