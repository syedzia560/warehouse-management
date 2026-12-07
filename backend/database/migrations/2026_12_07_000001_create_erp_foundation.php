<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('trade_licence')->nullable();
            $t->text('address')->nullable();
            $t->string('email')->nullable();
            $t->string('phone')->nullable();
            $t->string('legal_entity')->nullable();
            $t->boolean('vat_registered')->default(false);
            $t->string('trn')->nullable();
            $t->char('base_currency', 3)->default('AED');
            $t->string('timezone')->default('Asia/Dubai');
            $t->unsignedTinyInteger('financial_year_month')->default(1);
            $t->timestamps();
        });
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
        });
        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
        });
        Schema::create('role_permissions', function (Blueprint $t) {
            $t->foreignId('role_id')->constrained();
            $t->foreignId('permission_id')->constrained();
            $t->primary(['role_id', 'permission_id']);
        });
        Schema::table('users', function (Blueprint $t) {
            $t->foreignId('company_id')->nullable()->constrained();
            $t->foreignId('role_id')->nullable()->constrained();
            $t->boolean('active')->default(true);
        });
        Schema::create('document_sequences', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('prefix', 10);
            $t->unsignedBigInteger('value')->default(0);
            $t->unique(['company_id', 'prefix']);
        });
        Schema::create('warehouses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('name');
            $t->text('address')->nullable();
            $t->timestamps();
        });
        Schema::create('locations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('warehouse_id')->constrained();
            $t->string('name');
            $t->string('code');
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'code']);
        });
        Schema::create('species', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('name');
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'name']);
        });
        foreach (['suppliers', 'customers'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->foreignId('company_id')->constrained();
                $t->string('reference');
                $t->string('name');
                $t->string('contact_person')->nullable();
                $t->string('email')->nullable();
                $t->string('phone')->nullable();
                $t->string('country')->nullable();
                $t->string('emirate')->nullable();
                $t->text('address')->nullable();
                $t->text('notes')->nullable();
                $t->boolean('active')->default(true);
                $t->foreignId('created_by')->constrained('users');
                $t->timestamps();
                $t->unique(['company_id', 'reference']);
                $t->index(['company_id', 'name']);
            });
        }
        Schema::create('vehicles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('reference');
            $t->string('name');
            $t->string('plate_number');
            $t->decimal('capacity_kg', 14, 3)->default(0);
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'plate_number']);
        });
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('code', 20);
            $t->string('name');
            $t->string('type', 20);
            $t->string('system_key')->nullable();
            $t->boolean('active')->default(true);
            $t->timestamps();
            $t->unique(['company_id', 'code']);
            $t->unique(['company_id', 'system_key']);
        });
        Schema::create('financial_periods', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->date('starts_on');
            $t->date('ends_on');
            $t->boolean('locked')->default(true);
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->index(['company_id', 'starts_on', 'ends_on']);
        });
        Schema::create('journal_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('reference');
            $t->date('date');
            $t->string('description', 500);
            $t->string('source_type');
            $t->uuid('idempotency_key');
            $t->string('request_hash', 64);
            $t->foreignId('reverses_id')->nullable()->unique()->constrained('journal_entries');
            $t->char('currency', 3);
            $t->decimal('exchange_rate', 20, 8);
            $t->foreignId('created_by')->constrained('users');
            $t->timestamps();
            $t->unique(['company_id', 'reference']);
            $t->unique(['company_id', 'idempotency_key']);
            $t->index(['company_id', 'date']);
        });
        Schema::create('journal_entry_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('journal_entry_id')->constrained();
            $t->foreignId('account_id')->constrained();
            $t->decimal('debit', 18, 2)->default(0);
            $t->decimal('credit', 18, 2)->default(0);
        });
        Schema::create('owner_capital_transactions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('journal_entry_id')->unique()->constrained();
            $t->string('kind');
            $t->decimal('amount', 18, 2);
            $t->timestamps();
        });
        Schema::create('expenses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('journal_entry_id')->unique()->constrained();
            $t->string('description');
            $t->decimal('amount', 18, 2);
            $t->timestamps();
        });
        Schema::create('audit_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->nullable()->constrained();
            $t->foreignId('user_id')->nullable()->constrained();
            $t->string('action');
            $t->string('entity');
            $t->unsignedBigInteger('entity_id');
            $t->json('details');
            $t->string('ip_address')->nullable();
            $t->timestamp('created_at');
            $t->index(['company_id', 'created_at']);
        });
        // Operational ledger schema: no direct stock write API is exposed in this increment.
        Schema::create('inventory_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->string('reference');
            $t->foreignId('supplier_id')->constrained();
            $t->foreignId('species_id')->constrained('species');
            $t->foreignId('location_id')->constrained('locations');
            $t->string('status');
            $t->timestamp('received_at');
            $t->unique(['company_id', 'reference']);
        });
        Schema::create('stock_movements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('company_id')->constrained();
            $t->foreignId('batch_id')->constrained('inventory_batches');
            $t->integer('pieces');
            $t->decimal('weight_kg', 14, 3);
            $t->decimal('value_aed', 18, 2);
            $t->string('reason');
            $t->uuid('idempotency_key');
            $t->foreignId('created_by')->constrained('users');
            $t->timestamp('created_at');
            $t->unique(['company_id', 'idempotency_key']);
        });
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE journal_entries ADD COLUMN posting_transaction bigint NOT NULL DEFAULT txid_current()');
            DB::statement("ALTER TABLE accounts ADD CONSTRAINT account_type CHECK (type IN ('asset','liability','equity','revenue','expense','cogs'))");
            DB::statement('ALTER TABLE journal_entry_lines ADD CONSTRAINT valid_journal_line CHECK ((debit > 0 AND credit = 0) OR (credit > 0 AND debit = 0))');
            DB::statement("ALTER TABLE journal_entries ADD CONSTRAINT phase_one_currency CHECK (currency = 'AED' AND exchange_rate = 1)");
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION hides_immutable() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'Posted records are immutable; use a reversal'; END; $$;
CREATE TRIGGER immutable_journals BEFORE UPDATE OR DELETE ON journal_entries FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_lines BEFORE UPDATE OR DELETE ON journal_entry_lines FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_audit BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_capital BEFORE UPDATE OR DELETE ON owner_capital_transactions FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_expenses BEFORE UPDATE OR DELETE ON expenses FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE TRIGGER immutable_stock BEFORE UPDATE OR DELETE ON stock_movements FOR EACH ROW EXECUTE FUNCTION hides_immutable();
CREATE OR REPLACE FUNCTION hides_line_insert_guard() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE origin_xid bigint;
BEGIN
  SELECT posting_transaction INTO origin_xid FROM journal_entries WHERE id=NEW.journal_entry_id;
  IF origin_xid <> txid_current() THEN RAISE EXCEPTION 'Cannot append lines to a posted journal'; END IF;
  RETURN NEW;
END; $$;
CREATE TRIGGER journal_line_insert_guard BEFORE INSERT ON journal_entry_lines FOR EACH ROW EXECUTE FUNCTION hides_line_insert_guard();
CREATE OR REPLACE FUNCTION hides_balanced() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE entry_id bigint; d numeric; c numeric; n bigint; bad bigint;
BEGIN
  IF TG_TABLE_NAME = 'journal_entries' THEN entry_id := NEW.id; ELSE entry_id := NEW.journal_entry_id; END IF;
  SELECT COALESCE(SUM(debit),0),COALESCE(SUM(credit),0),COUNT(*) INTO d,c,n FROM journal_entry_lines WHERE journal_entry_id=entry_id;
  SELECT COUNT(*) INTO bad FROM journal_entry_lines l JOIN journal_entries j ON j.id=l.journal_entry_id JOIN accounts a ON a.id=l.account_id WHERE j.id=entry_id AND j.company_id<>a.company_id;
  IF n < 2 OR d<>c OR d<=0 OR bad>0 THEN RAISE EXCEPTION 'Journal must balance and use company accounts'; END IF;
  RETURN NEW;
END; $$;
CREATE CONSTRAINT TRIGGER balanced_entry AFTER INSERT ON journal_entries DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION hides_balanced();
CREATE CONSTRAINT TRIGGER balanced_lines AFTER INSERT ON journal_entry_lines DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION hides_balanced();
SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP FUNCTION IF EXISTS hides_line_insert_guard() CASCADE');
            DB::statement('DROP FUNCTION IF EXISTS hides_balanced() CASCADE');
            DB::statement('DROP FUNCTION IF EXISTS hides_immutable() CASCADE');
        }
        foreach (['stock_movements', 'inventory_batches', 'audit_logs', 'expenses', 'owner_capital_transactions', 'journal_entry_lines', 'journal_entries', 'financial_periods', 'accounts', 'vehicles', 'customers', 'suppliers', 'species', 'locations', 'warehouses', 'document_sequences'] as $table) {
            Schema::dropIfExists($table);
        }
        Schema::table('users', function (Blueprint $t) {
            $t->dropConstrainedForeignId('company_id');
            $t->dropConstrainedForeignId('role_id');
            $t->dropColumn('active');
        });
        foreach (['role_permissions', 'permissions', 'roles', 'companies'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
