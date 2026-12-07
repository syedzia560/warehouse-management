<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->unsignedInteger('auth_version')->default(1);
            $t->text('mfa_secret')->nullable();
            $t->timestamp('mfa_confirmed_at')->nullable();
            $t->bigInteger('mfa_last_counter')->nullable();
            $t->text('mfa_recovery_hashes')->nullable();
        });
        Schema::table('roles', function (Blueprint $t) {
            $t->foreignId('company_id')->nullable()->constrained();
            $t->boolean('is_system')->default(true);
        });
        Schema::table('companies', function (Blueprint $t) {
            $t->string('logo_path')->nullable();
        });
        Schema::create('document_number_formats', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('document_type', 10);
            $t->string('prefix', 20);
            $t->unsignedTinyInteger('padding')->default(6);
            $t->unique(['company_id', 'document_type']);
            $t->unique(['company_id', 'prefix']);
            $t->timestamps();
        });
        Schema::create('currencies', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->char('code', 3);
            $t->string('name');
            $t->boolean('active')->default(true);
            $t->unique(['company_id', 'code']);
            $t->timestamps();
        });
        Schema::create('exchange_rates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('currency_id')->constrained();
            $t->date('date');
            $t->decimal('aed_per_unit', 20, 8);
            $t->foreignId('created_by')->constrained('users');
            $t->timestamp('created_at');
            $t->unique(['currency_id', 'date']);
        });
        Schema::create('master_data', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('category');
            $t->string('code', 30);
            $t->string('name');
            $t->text('description')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'category', 'code']);
        });
        Schema::create('workspace_notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('user_id')->constrained();
            $t->string('title');
            $t->text('body');
            $t->string('kind')->default('info');
            $t->string('event_key')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->unique(['user_id', 'event_key']);
            $t->index(['user_id', 'read_at']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE exchange_rates ADD CONSTRAINT positive_exchange_rate CHECK (aed_per_unit > 0)');
            DB::unprepared('CREATE TRIGGER immutable_exchange_rates BEFORE UPDATE OR DELETE ON exchange_rates FOR EACH ROW EXECUTE FUNCTION hides_immutable()');
        }
    }

    public function down(): void
    {
        foreach (['workspace_notifications', 'master_data', 'exchange_rates', 'currencies', 'document_number_formats'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('companies', fn (Blueprint $t) => $t->dropColumn('logo_path'));
        Schema::table('roles', function (Blueprint $t) {
            $t->dropConstrainedForeignId('company_id');
            $t->dropColumn('is_system');
        });
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['auth_version', 'mfa_secret', 'mfa_confirmed_at', 'mfa_last_counter', 'mfa_recovery_hashes']));
    }
};
