<?php

namespace Tests\Unit;

use App\TaxRate;
use App\Utils\ProductUtil;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ItemAndVatCalculationTest extends TestCase
{
    private string $previousDefaultConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousDefaultConnection = config('database.default');

        config(['database.connections.item_tax_test' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);
        DB::purge('item_tax_test');
        DB::setDefaultConnection('item_tax_test');

        Schema::create('tax_rates', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('business_id');
            $table->string('name');
            $table->decimal('amount', 10, 4);
            $table->boolean('is_tax_group')->default(false);
            $table->boolean('for_tax_group')->default(false);
            $table->softDeletes();
            $table->timestamps();
        });

        TaxRate::create(['business_id' => 1, 'name' => 'Item Tax 5%', 'amount' => 5]);
        TaxRate::create(['business_id' => 1, 'name' => 'VAT 10%', 'amount' => 10]);
    }

    protected function tearDown(): void
    {
        DB::purge('item_tax_test');
        DB::setDefaultConnection($this->previousDefaultConnection);
        parent::tearDown();
    }

    public function test_item_tax_is_added_before_vat_and_vat_uses_tax_inclusive_subtotal(): void
    {
        $product_util = new ProductUtil();
        $products = $product_util->applyItemTaxRate($this->items(), 1, 1, false);
        $total = $product_util->calculateInvoiceTotal($products, 2, ['discount_type' => 'fixed', 'discount_amount' => 0], false);

        $this->assertSame(10500.0, $total['total_before_tax']);
        $this->assertSame(500.0, $total['item_tax_amount']);
        $this->assertSame(1050.0, $total['tax']);
        $this->assertSame(11550.0, $total['final_total']);
    }

    public function test_zero_rates_and_independent_item_tax_and_vat_rates(): void
    {
        $product_util = new ProductUtil();

        $no_item_tax = $product_util->applyItemTaxRate($this->items(), null, 1, false);
        $no_tax_or_vat = $product_util->calculateInvoiceTotal($no_item_tax, null, ['discount_type' => 'fixed', 'discount_amount' => 0], false);
        $this->assertSame(10000.0, $no_tax_or_vat['total_before_tax']);
        $this->assertSame(0.0, $no_tax_or_vat['item_tax_amount']);
        $this->assertSame(0, $no_tax_or_vat['tax']);
        $this->assertSame(10000.0, $no_tax_or_vat['final_total']);

        $vat_only = $product_util->calculateInvoiceTotal($no_item_tax, 2, ['discount_type' => 'fixed', 'discount_amount' => 0], false);
        $this->assertSame(10000.0, $vat_only['total_before_tax']);
        $this->assertSame(0.0, $vat_only['item_tax_amount']);
        $this->assertSame(1000.0, $vat_only['tax']);
        $this->assertSame(11000.0, $vat_only['final_total']);

        $item_tax_only_products = $product_util->applyItemTaxRate($this->items(), 1, 1, false);
        $item_tax_only = $product_util->calculateInvoiceTotal($item_tax_only_products, null, ['discount_type' => 'fixed', 'discount_amount' => 0], false);
        $this->assertSame(10500.0, $item_tax_only['total_before_tax']);
        $this->assertSame(0, $item_tax_only['tax']);
        $this->assertSame(10500.0, $item_tax_only['final_total']);
    }

    public function test_decimal_item_tax_and_vat_are_rounded_consistently(): void
    {
        $product_util = new ProductUtil();
        $products = $product_util->applyItemTaxRate([
            ['unit_price' => 19.99, 'unit_price_inc_tax' => 19.99, 'quantity' => 3, 'item_tax' => 0, 'base_unit_multiplier' => 1],
        ], 1, 1, false);
        $total = $product_util->calculateInvoiceTotal($products, 2, ['discount_type' => 'fixed', 'discount_amount' => 0], false);

        $this->assertSame(0.9995, $products[0]['item_tax']);
        $this->assertSame(62.9685, $total['total_before_tax']);
        $this->assertSame(2.9985, $total['item_tax_amount']);
        $this->assertSame(6.2969, $total['tax']);
        $this->assertSame(69.2654, $total['final_total']);
    }

    public function test_discount_remains_applied_before_order_vat_on_tax_inclusive_subtotal(): void
    {
        $product_util = new ProductUtil();
        $products = $product_util->applyItemTaxRate($this->items(), 1, 1, false);
        $total = $product_util->calculateInvoiceTotal($products, 2, ['discount_type' => 'fixed', 'discount_amount' => 100], false);

        $this->assertSame(10500.0, $total['total_before_tax']);
        $this->assertSame(1040.0, $total['tax']);
        $this->assertSame(11440.0, $total['final_total']);
    }

    private function items(): array
    {
        return [
            ['unit_price' => 6000, 'unit_price_inc_tax' => 6000, 'quantity' => 1, 'item_tax' => 0, 'base_unit_multiplier' => 1],
            ['unit_price' => 2000, 'unit_price_inc_tax' => 2000, 'quantity' => 2, 'item_tax' => 0, 'base_unit_multiplier' => 1],
        ];
    }
}
