<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddSalesOrderReceiptFulfillment extends Migration
{
    public function up()
    {
        Schema::table('transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('transactions', 'source_quotation_id')) {
                $table->unsignedInteger('source_quotation_id')->nullable()->unique();
            }
            if (! Schema::hasColumn('transactions', 'parent_transaction_id')) {
                $table->unsignedInteger('parent_transaction_id')->nullable()->index();
            }
            if (! Schema::hasColumn('transactions', 'receipt_fulfillment_enabled')) {
                $table->boolean('receipt_fulfillment_enabled')->default(false);
            }
        });
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table('transactions', function (Blueprint $table) {
                $table->foreign('source_quotation_id', 'transactions_source_quotation_fk')->references('id')->on('transactions')->restrictOnDelete();
                $table->foreign('parent_transaction_id', 'transactions_parent_transaction_fk')->references('id')->on('transactions')->restrictOnDelete();
            });
        }

        Schema::table('purchase_lines', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_lines', 'sales_order_line_id')) {
                $table->unsignedInteger('sales_order_line_id')->nullable()->index();
            }
        });
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            Schema::table('purchase_lines', function (Blueprint $table) {
                $table->foreign('sales_order_line_id', 'purchase_lines_sales_order_line_fk')->references('id')->on('transaction_sell_lines')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('sales_order_receipt_allocations')) {
            Schema::create('sales_order_receipt_allocations', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('sales_order_id')->index();
                $table->unsignedInteger('sales_order_line_id')->index();
                $table->unsignedInteger('purchase_order_line_id')->nullable()->index();
                $table->unsignedInteger('purchase_receipt_id')->index();
                $table->unsignedInteger('purchase_receipt_line_id')->index();
                $table->decimal('allocated_quantity', 22, 4);
                $table->decimal('invoiced_quantity', 22, 4)->default(0);
                $table->unsignedInteger('created_by')->nullable();
                $table->timestamps();
                $table->unique(['purchase_receipt_line_id', 'sales_order_line_id'], 'so_receipt_line_allocation_unique');
            });
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                Schema::table('sales_order_receipt_allocations', function (Blueprint $table) {
                    $table->foreign('business_id', 'so_receipt_alloc_business_fk')->references('id')->on('business')->restrictOnDelete();
                    $table->foreign('sales_order_id', 'so_receipt_alloc_order_fk')->references('id')->on('transactions')->restrictOnDelete();
                    $table->foreign('sales_order_line_id', 'so_receipt_alloc_order_line_fk')->references('id')->on('transaction_sell_lines')->restrictOnDelete();
                    $table->foreign('purchase_order_line_id', 'so_receipt_alloc_po_line_fk')->references('id')->on('purchase_lines')->restrictOnDelete();
                    $table->foreign('purchase_receipt_id', 'so_receipt_alloc_receipt_fk')->references('id')->on('transactions')->restrictOnDelete();
                    $table->foreign('purchase_receipt_line_id', 'so_receipt_alloc_receipt_line_fk')->references('id')->on('purchase_lines')->restrictOnDelete();
                });
            }
        }

        if (! Schema::hasTable('sales_order_financial_allocations')) {
            Schema::create('sales_order_financial_allocations', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('sales_order_id')->index();
                $table->unsignedInteger('invoice_id')->index();
                $table->string('allocation_type', 40);
                $table->decimal('amount', 22, 4);
                $table->timestamps();
                $table->unique(['invoice_id', 'allocation_type'], 'so_financial_invoice_type_unique');
            });
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                Schema::table('sales_order_financial_allocations', function (Blueprint $table) {
                    $table->foreign('business_id', 'so_financial_business_fk')->references('id')->on('business')->restrictOnDelete();
                    $table->foreign('sales_order_id', 'so_financial_order_fk')->references('id')->on('transactions')->restrictOnDelete();
                    $table->foreign('invoice_id', 'so_financial_invoice_fk')->references('id')->on('transactions')->restrictOnDelete();
                });
            }
        }

        if (! Schema::hasTable('sales_order_deliveries')) {
            Schema::create('sales_order_deliveries', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('sales_order_id')->index();
                $table->unsignedInteger('invoice_id')->index();
                $table->unsignedInteger('invoice_line_id')->index();
                $table->decimal('quantity', 22, 4);
                $table->string('delivery_number')->nullable();
                $table->dateTime('delivered_at');
                $table->unsignedInteger('delivered_by')->nullable();
                $table->timestamps();
            });
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                Schema::table('sales_order_deliveries', function (Blueprint $table) {
                    $table->foreign('business_id', 'so_delivery_business_fk')->references('id')->on('business')->restrictOnDelete();
                    $table->foreign('sales_order_id', 'so_delivery_order_fk')->references('id')->on('transactions')->restrictOnDelete();
                    $table->foreign('invoice_id', 'so_delivery_invoice_fk')->references('id')->on('transactions')->restrictOnDelete();
                    $table->foreign('invoice_line_id', 'so_delivery_invoice_line_fk')->references('id')->on('transaction_sell_lines')->restrictOnDelete();
                });
            }
        }

        if (! Schema::hasTable('sales_order_fulfillment_requests')) {
            Schema::create('sales_order_fulfillment_requests', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('sales_order_id')->index();
                $table->string('idempotency_key', 64);
                $table->unsignedInteger('invoice_id')->nullable()->index();
                $table->timestamps();
                $table->unique(['business_id', 'idempotency_key'], 'so_fulfillment_request_key_unique');
            });
            if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                Schema::table('sales_order_fulfillment_requests', function (Blueprint $table) {
                    $table->foreign('business_id', 'so_fulfillment_request_business_fk')->references('id')->on('business')->restrictOnDelete();
                    $table->foreign('sales_order_id', 'so_fulfillment_request_order_fk')->references('id')->on('transactions')->restrictOnDelete();
                    $table->foreign('invoice_id', 'so_fulfillment_request_invoice_fk')->references('id')->on('transactions')->restrictOnDelete();
                });
            }
        }
    }

    public function down()
    {
        Schema::dropIfExists('sales_order_receipt_allocations');
        Schema::dropIfExists('sales_order_financial_allocations');
        Schema::dropIfExists('sales_order_deliveries');
        Schema::dropIfExists('sales_order_fulfillment_requests');
        Schema::table('purchase_lines', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_lines', 'sales_order_line_id')) {
                if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                    $table->dropForeign('purchase_lines_sales_order_line_fk');
                }
                $table->dropIndex('purchase_lines_sales_order_line_id_index');
                $table->dropColumn('sales_order_line_id');
            }
        });
        Schema::table('transactions', function (Blueprint $table) {
            if (Schema::hasColumn('transactions', 'source_quotation_id')) {
                if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                    $table->dropForeign('transactions_source_quotation_fk');
                }
                $table->dropUnique('transactions_source_quotation_id_unique');
                $table->dropColumn('source_quotation_id');
            }
            if (Schema::hasColumn('transactions', 'parent_transaction_id')) {
                if (Schema::getConnection()->getDriverName() !== 'sqlite') {
                    $table->dropForeign('transactions_parent_transaction_fk');
                }
                $table->dropIndex('transactions_parent_transaction_id_index');
                $table->dropColumn('parent_transaction_id');
            }
            if (Schema::hasColumn('transactions', 'receipt_fulfillment_enabled')) {
                $table->dropColumn('receipt_fulfillment_enabled');
            }
        });
    }
}
