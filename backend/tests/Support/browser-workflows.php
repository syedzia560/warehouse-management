<?php

use App\Http\Controllers\ErpController;
use App\Http\Controllers\OperationsController;
use App\Models\User;
use App\Services\Totp;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || config('database.default') !== 'pgsql' || ! str_ends_with(config('database.connections.pgsql.database'), '_e2e')) {
    throw new RuntimeException('Workflow fixtures require a disposable PostgreSQL _e2e database.');
}
$fixture = DB::transaction(function () {
    $tag = 'E2E-'.Str::upper(Str::random(7));
    $date = now()->timezone('Asia/Dubai')->toDateString();
    $password = 'BrowserWorkflow123!';
    $actor = function (string $role, ?int $company = null, ?int $warehouse = null) use ($tag, $password) {
        $u = User::create(['name' => $tag.' '.$role, 'email' => Str::slug($tag.'-'.$role).'@browser.test', 'password' => $password, 'role_id' => DB::table('roles')->where('name', $role)->whereNull('company_id')->value('id'), 'company_id' => $company]);
        $u->mfa_secret = Totp::encode('12345678901234567890');
        $u->mfa_confirmed_at = now();
        $u->save();
        if ($warehouse) {
            DB::table('user_warehouses')->insert(['user_id' => $u->id, 'warehouse_id' => $warehouse]);
        }

        return $u;
    };
    $owner = $actor('Owner', DB::table('companies')->value('id'));
    auth()->setUser($owner);
    $call = function ($controller, string $method, array $args, array $data = []) use ($owner) {
        $r = Request::create('/api/fixture', 'POST', $data);
        $r->setUserResolver(fn () => $owner);

        return $controller->$method($r, ...$args)->getData(true);
    };
    $erp = new ErpController;
    $ops = new OperationsController;
    if (! $owner->company_id) {
        $call($erp, 'onboarding', [], ['name' => $tag.' Company', 'address' => 'Isolated browser fixture', 'warehouse_name' => $tag.' Initial', 'warehouse_address' => 'Test', 'financial_year_month' => 1, 'vat_registered' => false]);
        $owner->refresh();
    }
    $create = fn (string $resource, array $data) => $call($ops, 'store', [$resource], ['idempotency_key' => (string) Str::uuid(), ...$data])['id'];
    $master = fn (string $resource, array $data) => $call($erp, 'store', [$resource], $data)['id'];
    $a = $create('warehouses', ['name' => $tag.' Warehouse A', 'address' => 'Test A']);
    $b = $create('warehouses', ['name' => $tag.' Warehouse B', 'address' => 'Test B']);
    $la = $master('locations', ['name' => $tag.' Area A', 'code' => $tag.'-A', 'warehouse_id' => $a]);
    $lb = $master('locations', ['name' => $tag.' Area B', 'code' => $tag.'-B', 'warehouse_id' => $b]);
    $supplier = $master('suppliers', ['name' => $tag.' Slaughterhouse']);
    $species = $master('species', ['name' => $tag.' Cow']);
    $vehicle = $master('vehicles', ['name' => $tag.' Truck', 'plate_number' => $tag, 'capacity_kg' => '5000']);
    $customer = $master('customers', ['name' => $tag.' Buyer', 'country' => 'Pakistan']);
    $employee = fn (int $w, string $name) => $create('employees', ['warehouse_id' => $w, 'name' => $tag.' '.$name, 'job_title' => 'Worker', 'starts_on' => $date, 'payment_basis' => 'piece', 'rate' => '2.00']);
    $alice = $employee($a, 'Alice');
    $bob = $employee($a, 'Bob');
    $other = $employee($b, 'Other worker');
    $makeBatch = function (int $w, int $loc, int $driver, bool $finished) use ($create, $call, $ops, $date, $supplier, $species, $vehicle) {
        $trip = $create('trips', ['warehouse_id' => $w, 'date' => $date, 'driver_id' => $driver, 'vehicle_id' => $vehicle, 'allocation_basis' => 'pieces', 'pickups' => [['supplier_id' => $supplier, 'species_id' => $species, 'collected_pieces' => 10, 'collected_kg' => '20.000', 'purchase_basis' => 'free', 'rate' => '0.00']]]);
        $item = DB::table('collection_items')->where('trip_id', $trip)->value('id');
        $call($ops, 'action', ['trips', $trip, 'receive'], ['idempotency_key' => (string) Str::uuid(), 'date' => $date, 'location_id' => $loc, 'items' => [['collection_item_id' => $item, 'received_pieces' => 10, 'accepted_pieces' => 10, 'received_kg' => '20.000', 'accepted_kg' => '20.000']]]);
        $raw = DB::table('inventory_batches')->where('receipt_item_id', DB::table('goods_receipt_items')->where('collection_item_id', $item)->value('id'))->value('id');
        if (! $finished) {
            return $raw;
        }
        $p = $create('processing', ['warehouse_id' => $w, 'date' => $date, 'inputs' => [['batch_id' => $raw, 'pieces' => 10, 'weight_kg' => '20.000']], 'materials' => []]);
        $call($ops, 'action', ['processing', $p, 'complete'], ['idempotency_key' => (string) Str::uuid(), 'date' => $date, 'inspection_passed' => true, 'normal_loss_pieces' => 0, 'abnormal_loss_pieces' => 0, 'outputs' => [['location_id' => $loc, 'pieces' => 10, 'weight_kg' => '18.000', 'grade' => 'A']]]);

        return DB::table('processing_outputs')->where('processing_id', $p)->value('batch_id');
    };
    $batchA = $makeBatch($a, $la, $alice, true);
    $batchA2 = $makeBatch($a, $la, $alice, true);
    $batchB = $makeBatch($b, $lb, $other, false);
    $sale = $create('sales', ['warehouse_id' => $a, 'date' => $date, 'customer_id' => $customer, 'destination' => 'Pakistan / Karachi', 'currency' => 'AED', 'exchange_rate' => '1', 'amount' => '200.00', 'recognition' => 'dispatch']);
    $manager = $actor('Warehouse Manager', $owner->company_id, $a);
    $accountant = $actor('Accountant', $owner->company_id, $a);

    return ['tag' => $tag, 'date' => $date, 'password' => $password, 'owner' => $owner->email, 'manager' => $manager->email, 'accountant' => $accountant->email, 'warehouseA' => $a, 'warehouseB' => $b, 'warehouseAName' => $tag.' Warehouse A', 'warehouseBName' => $tag.' Warehouse B', 'alice' => $tag.' Alice', 'bob' => $tag.' Bob', 'other' => $tag.' Other worker', 'employeeB' => $other, 'batchA' => $batchA, 'batchA2' => $batchA2, 'batchB' => $batchB, 'batchReference' => DB::table('inventory_batches')->where('id', $batchA)->value('reference'), 'sale' => $sale];
});
echo json_encode($fixture, JSON_THROW_ON_ERROR),PHP_EOL;
