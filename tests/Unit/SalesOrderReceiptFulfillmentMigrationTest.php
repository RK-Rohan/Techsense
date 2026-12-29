<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SalesOrderReceiptFulfillmentMigrationTest extends TestCase
{
    protected $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalConnection = config('database.default');
    }

    protected function tearDown(): void
    {
        \DB::setDefaultConnection($this->originalConnection);
        \DB::purge('fulfillment_migration_test');
        parent::tearDown();
    }

    public function test_additive_fulfillment_schema_can_be_applied_to_existing_core_tables()
    {
        config(['database.connections.fulfillment_migration_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        \DB::purge('fulfillment_migration_test');
        \DB::setDefaultConnection('fulfillment_migration_test');
        Schema::create('transactions', function (Blueprint $table) { $table->increments('id'); });
        Schema::create('purchase_lines', function (Blueprint $table) { $table->increments('id'); });
        Schema::create('transaction_sell_lines', function (Blueprint $table) { $table->increments('id'); });

        require_once base_path('database/migrations/2026_12_29_000002_add_sales_order_receipt_fulfillment.php');
        (new \AddSalesOrderReceiptFulfillment())->up();

        $this->assertTrue(Schema::hasColumn('transactions', 'source_quotation_id'));
        $this->assertTrue(Schema::hasColumn('transactions', 'parent_transaction_id'));
        $this->assertTrue(Schema::hasColumn('purchase_lines', 'sales_order_line_id'));
        $this->assertTrue(Schema::hasTable('sales_order_receipt_allocations'));
        $this->assertTrue(Schema::hasTable('sales_order_financial_allocations'));
        $this->assertTrue(Schema::hasTable('sales_order_deliveries'));
        $this->assertTrue(Schema::hasTable('sales_order_fulfillment_requests'));

        (new \AddSalesOrderReceiptFulfillment())->down();
        $this->assertFalse(Schema::hasColumn('transactions', 'source_quotation_id'));
        $this->assertFalse(Schema::hasColumn('purchase_lines', 'sales_order_line_id'));
        $this->assertFalse(Schema::hasTable('sales_order_receipt_allocations'));
    }

    public function test_sales_order_conversion_source_has_a_unique_rollback_safe_link()
    {
        config(['database.connections.fulfillment_migration_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        \DB::purge('fulfillment_migration_test');
        \DB::setDefaultConnection('fulfillment_migration_test');
        Schema::create('transactions', function (Blueprint $table) { $table->increments('id'); });

        require_once base_path('database/migrations/2026_12_29_000003_add_sales_order_source_transaction.php');
        (new \AddSalesOrderSourceTransaction())->up();

        $this->assertTrue(Schema::hasColumn('transactions', 'source_transaction_id'));
        \DB::table('transactions')->insert(['source_transaction_id' => 4]);
        try {
            \DB::table('transactions')->insert(['source_transaction_id' => 4]);
            $this->fail('Duplicate conversion sources must be rejected.');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertTrue(true);
        }

        (new \AddSalesOrderSourceTransaction())->down();
        $this->assertFalse(Schema::hasColumn('transactions', 'source_transaction_id'));
    }
}
