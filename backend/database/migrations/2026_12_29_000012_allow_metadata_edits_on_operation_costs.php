<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS immutable_operation_costs ON operation_costs;
CREATE OR REPLACE FUNCTION hides_operation_costs_guard() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION 'Posted records are immutable; use a reversal';
    END IF;
    IF NEW.id IS DISTINCT FROM OLD.id
        OR NEW.company_id IS DISTINCT FROM OLD.company_id
        OR NEW.warehouse_id IS DISTINCT FROM OLD.warehouse_id
        OR NEW.bill_id IS DISTINCT FROM OLD.bill_id
        OR NEW.reference IS DISTINCT FROM OLD.reference
        OR NEW.date IS DISTINCT FROM OLD.date
        OR NEW.amount IS DISTINCT FROM OLD.amount
        OR NEW.trip_id IS DISTINCT FROM OLD.trip_id
        OR NEW.processing_id IS DISTINCT FROM OLD.processing_id
        OR NEW.container_id IS DISTINCT FROM OLD.container_id
        OR NEW.employee_id IS DISTINCT FROM OLD.employee_id
        OR NEW.journal_entry_id IS DISTINCT FROM OLD.journal_entry_id
        OR NEW.created_at IS DISTINCT FROM OLD.created_at
    THEN
        RAISE EXCEPTION 'Posted records are immutable; use a reversal';
    END IF;
    RETURN NEW;
END; $$;
CREATE TRIGGER immutable_operation_costs BEFORE UPDATE OR DELETE ON operation_costs FOR EACH ROW EXECUTE FUNCTION hides_operation_costs_guard();
SQL);
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared(<<<'SQL'
DROP TRIGGER IF EXISTS immutable_operation_costs ON operation_costs;
DROP FUNCTION IF EXISTS hides_operation_costs_guard();
CREATE TRIGGER immutable_operation_costs BEFORE UPDATE OR DELETE ON operation_costs FOR EACH ROW EXECUTE FUNCTION hides_immutable();
SQL);
        }
    }
};
