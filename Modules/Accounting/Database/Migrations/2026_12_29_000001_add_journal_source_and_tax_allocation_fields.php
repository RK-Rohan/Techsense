<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddJournalSourceAndTaxAllocationFields extends Migration
{
    public function up()
    {
        Schema::table('accounting_acc_trans_mappings', function (Blueprint $table) {
            $table->string('source_type', 80)->nullable()->after('type');
            $table->unsignedBigInteger('source_id')->nullable()->after('source_type');
            $table->string('purpose', 80)->nullable()->after('source_id');
            $table->unsignedInteger('source_version')->nullable()->after('purpose');
            $table->unsignedBigInteger('reversal_of_id')->nullable()->after('source_version');
            $table->index(['business_id', 'source_type', 'source_id'], 'acct_map_source_idx');
        });

        Schema::table('accounting_accounts_transactions', function (Blueprint $table) {
            $table->string('subledger_type', 40)->nullable()->after('map_type');
            $table->unsignedBigInteger('subledger_id')->nullable()->after('subledger_type');
        });

        Schema::table('accounting_accounts', function (Blueprint $table) {
            $table->string('source_type', 40)->nullable()->after('is_control_ledger');
            $table->unsignedBigInteger('source_id')->nullable()->after('source_type');
            $table->unique(['business_id', 'source_type', 'source_id'], 'acct_subledger_source_unique');
        });

        Schema::create('accounting_journal_sources', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->string('source_type', 80);
            $table->unsignedBigInteger('source_id');
            $table->string('purpose', 80);
            $table->unsignedBigInteger('current_mapping_id')->nullable();
            $table->unsignedInteger('source_version')->default(0);
            $table->timestamps();
            $table->unique(['business_id', 'source_type', 'source_id', 'purpose'], 'acct_journal_source_unique');
        });

        Schema::table('transaction_payments', function (Blueprint $table) {
            $table->decimal('vds_amount', 22, 4)->default(0)->after('amount');
            $table->decimal('ait_amount', 22, 4)->default(0)->after('vds_amount');
        });

        Schema::create('purchase_shipping_allocations', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('transaction_id');
            $table->unsignedInteger('shipping_line_id');
            $table->decimal('amount', 22, 4)->default(0);
            $table->timestamps();
            $table->unique(['transaction_id', 'shipping_line_id'], 'purchase_shipping_allocation_unique');
            $table->index('shipping_line_id');
        });

        Schema::create('purchase_shipping_payments', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->unsignedInteger('transaction_id');
            $table->unsignedInteger('shipping_line_id');
            $table->decimal('amount', 22, 4);
            $table->unsignedInteger('account_id')->nullable();
            $table->dateTime('paid_on');
            $table->unsignedInteger('created_by');
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'transaction_id']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('purchase_shipping_allocations');
        Schema::dropIfExists('purchase_shipping_payments');
        Schema::dropIfExists('accounting_journal_sources');

        Schema::table('transaction_payments', function (Blueprint $table) {
            $table->dropColumn(['vds_amount', 'ait_amount']);
        });

        Schema::table('accounting_accounts_transactions', function (Blueprint $table) {
            $table->dropColumn(['subledger_type', 'subledger_id']);
        });

        Schema::table('accounting_accounts', function (Blueprint $table) {
            $table->dropUnique('acct_subledger_source_unique');
            $table->dropColumn(['source_type', 'source_id']);
        });

        Schema::table('accounting_acc_trans_mappings', function (Blueprint $table) {
            $table->dropIndex('acct_map_source_idx');
            $table->dropColumn(['source_type', 'source_id', 'purpose', 'source_version', 'reversal_of_id']);
        });
    }
}
