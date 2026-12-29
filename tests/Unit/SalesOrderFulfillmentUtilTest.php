<?php

namespace Tests\Unit;

use App\Models\SalesOrderReceiptAllocation;
use App\Transaction;
use App\Utils\SalesOrderFulfillmentUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SalesOrderFulfillmentUtilTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.fulfillment_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('fulfillment_test');
        DB::setDefaultConnection('fulfillment_test');
        Schema::create('transactions', function (Blueprint $table) {
            $table->increments('id');
            $table->string('type');
        });
        Schema::create('transaction_sell_lines', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('transaction_id');
            $table->decimal('quantity', 22, 4);
            $table->decimal('so_quantity_invoiced', 22, 4)->default(0);
        });
        Schema::create('sales_order_receipt_allocations', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('sales_order_id');
            $table->unsignedInteger('sales_order_line_id');
            $table->unsignedInteger('purchase_receipt_id');
            $table->decimal('allocated_quantity', 22, 4);
            $table->decimal('invoiced_quantity', 22, 4)->default(0);
        });
    }

    protected function tearDown(): void
    {
        DB::setDefaultConnection(config('database.default'));
        DB::purge('fulfillment_test');
        parent::tearDown();
    }

    public function test_it_accepts_quantity_within_order_and_receipt_allocation()
    {
        DB::table('transaction_sell_lines')->insert(['id' => 21, 'transaction_id' => 10, 'quantity' => 10, 'so_quantity_invoiced' => 2]);
        DB::table('sales_order_receipt_allocations')->insert([
            'sales_order_id' => 10, 'sales_order_line_id' => 21, 'purchase_receipt_id' => 31,
            'allocated_quantity' => 7, 'invoiced_quantity' => 2,
        ]);
        $order = new Transaction();
        $order->id = 10;
        $order->type = 'sales_order';

        app(SalesOrderFulfillmentUtil::class)->consumeAllocations($order, [21 => 5]);
        $this->assertTrue(true);
    }

    public function test_it_rejects_quantity_above_received_allocation()
    {
        DB::table('transaction_sell_lines')->insert(['id' => 21, 'transaction_id' => 10, 'quantity' => 10, 'so_quantity_invoiced' => 2]);
        DB::table('sales_order_receipt_allocations')->insert([
            'sales_order_id' => 10, 'sales_order_line_id' => 21, 'purchase_receipt_id' => 31,
            'allocated_quantity' => 7, 'invoiced_quantity' => 2,
        ]);
        $order = new Transaction();
        $order->id = 10;
        $order->type = 'sales_order';

        $this->expectException(ValidationException::class);
        app(SalesOrderFulfillmentUtil::class)->consumeAllocations($order, [21 => 5.0001]);
    }
}
