<?php

namespace Tests\Unit;

use App\Transaction;
use App\TransactionPayment;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Utils\JournalProblemService;
use Modules\Accounting\Utils\OperationalPostingService;
use Tests\TestCase;

class OperationalJournalRulesTest extends TestCase
{
    protected $customerLedger;
    protected $previousDefaultConnection;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousDefaultConnection = config('database.default');
        Config::set('database.connections.operational_journal_test', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]);
        Config::set('database.default', 'operational_journal_test');
        DB::purge('operational_journal_test');
        DB::setDefaultConnection('operational_journal_test');
        $schema = Schema::connection('operational_journal_test');

        $schema->create('accounting_accounts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->string('name');
            $table->string('gl_code');
            $table->string('account_primary_type');
            $table->unsignedInteger('account_sub_type_id')->nullable();
            $table->unsignedInteger('detail_type_id')->nullable();
            $table->unsignedBigInteger('parent_account_id')->nullable();
            $table->string('status')->default('active');
            $table->boolean('is_control_ledger')->default(false);
            $table->unsignedInteger('created_by')->default(1);
            $table->timestamps();
        });
        $schema->create('accounting_acc_trans_mappings', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->string('ref_no');
            $table->string('type');
            $table->unsignedInteger('created_by');
            $table->dateTime('operation_date');
            $table->text('note')->nullable();
            $table->timestamps();
        });
        $schema->create('accounting_accounts_transactions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('accounting_account_id');
            $table->unsignedBigInteger('acc_trans_mapping_id')->nullable();
            $table->unsignedBigInteger('transaction_id')->nullable();
            $table->unsignedBigInteger('transaction_payment_id')->nullable();
            $table->decimal('amount', 22, 4);
            $table->string('type');
            $table->string('sub_type')->nullable();
            $table->string('map_type')->nullable();
            $table->unsignedBigInteger('created_by')->default(1);
            $table->dateTime('operation_date');
            $table->text('note')->nullable();
            $table->timestamps();
        });
        $schema->create('transaction_payments', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('transaction_id')->nullable();
            $table->decimal('amount', 22, 4)->default(0);
            $table->string('method')->nullable();
            $table->unsignedInteger('account_id')->nullable();
            $table->string('payment_ref_no')->nullable();
            $table->dateTime('paid_on')->nullable();
            $table->unsignedInteger('created_by')->default(1);
            $table->boolean('is_return')->default(false);
            $table->boolean('is_advance')->default(false);
            $table->unsignedInteger('payment_for')->nullable();
            $table->timestamps();
        });
        $schema->create('transactions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->string('type');
            $table->string('status');
            $table->unsignedInteger('contact_id')->nullable();
            $table->dateTime('transaction_date')->nullable();
            $table->unsignedInteger('created_by')->default(1);
            $table->decimal('tax_amount', 22, 4)->default(0);
            $table->unsignedInteger('tax_id')->nullable();
            $table->unsignedInteger('item_tax_rate_id')->nullable();
            $table->decimal('item_tax_amount', 22, 4)->default(0);
            $table->decimal('total_before_tax', 22, 4)->default(0);
            $table->decimal('final_total', 22, 4)->default(0);
            $table->decimal('discount_amount', 22, 4)->default(0);
            $table->string('discount_type')->nullable();
            $table->string('invoice_no')->nullable();
            $table->string('ref_no')->nullable();
            $table->unsignedInteger('expense_category_id')->nullable();
            $table->unsignedBigInteger('return_parent_id')->nullable();
            $table->decimal('shipping_charges', 22, 4)->default(0);
            $table->unsignedInteger('shipping_line_id')->nullable();
            $table->json('shipping_line_ids')->nullable();
            $table->json('purchase_order_ids')->nullable();
            $table->timestamps();
        });
        $schema->create('transaction_sell_lines', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('transaction_id');
            $table->unsignedBigInteger('parent_sell_line_id')->nullable();
            $table->unsignedBigInteger('so_line_id')->nullable();
            $table->decimal('quantity', 22, 4)->default(0);
            $table->decimal('item_tax', 22, 4)->default(0);
            $table->unsignedInteger('tax_id')->nullable();
        });
        $schema->create('contacts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->string('type');
            $table->string('name');
            $table->string('supplier_business_name')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        $schema->create('accounts', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('business_id');
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
        $schema->create('purchase_lines', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('transaction_id');
            $table->decimal('quantity', 22, 4)->default(0);
            $table->decimal('purchase_price', 22, 4)->default(0);
            $table->decimal('item_tax', 22, 4)->default(0);
            $table->unsignedInteger('tax_id')->nullable();
        });
        $schema->create('transaction_sell_lines_purchase_lines', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('sell_line_id');
            $table->unsignedBigInteger('purchase_line_id');
            $table->decimal('quantity', 22, 4)->default(0);
            $table->decimal('qty_returned', 22, 4)->default(0);
        });
        $schema->create('sales_order_deliveries', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->unsignedInteger('sales_order_id');
            $table->unsignedInteger('invoice_id');
            $table->unsignedInteger('invoice_line_id');
            $table->decimal('quantity', 22, 4);
            $table->dateTime('delivered_at');
            $table->timestamps();
        });
        $schema->create('shipping_lines', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
        $schema->create('expense_categories', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });
        $schema->create('investors', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->timestamps();
        });
        $schema->create('investments', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->unsignedBigInteger('investor_id');
            $table->string('invoice_no')->nullable();
            $table->timestamps();
        });
        $schema->create('investment_transactions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('investment_id');
            $table->string('type');
            $table->decimal('amount', 22, 4);
            $table->dateTime('transaction_date');
            $table->unsignedInteger('account_id')->nullable();
            $table->unsignedInteger('created_by')->default(1);
            $table->text('note')->nullable();
            $table->timestamps();
        });

        require_once base_path('Modules/Accounting/Database/Migrations/2026_12_29_000001_add_journal_source_and_tax_allocation_fields.php');
        (new \AddJournalSourceAndTaxAllocationFields())->up();
        require_once base_path('Modules/Accounting/Database/Migrations/2026_12_30_000003_create_accounting_journal_problems.php');
        (new \CreateAccountingJournalProblems())->up();

        $this->addLedger('Accounts Receivable', '1100', 'asset', true);
        $this->addLedger('Supplier Advances', '1400', 'asset', true);
        $this->addLedger('Cash and Bank', '1000', 'asset', true);
        $this->addLedger('BRAC Bank', '1002', 'asset');
        $this->addLedger('Product Sales Revenue', '4001', 'income');
        $this->addLedger('Sales Discount', '4004', 'income');
        $this->addLedger('VAT Payable', '2120', 'liability');
        $this->addLedger('Accounts Payable', '2000', 'liability', true);
        $this->addLedger('Shipping Payable', '2113', 'liability', true);
        $this->addLedger('Supplier Advance Control', '1400', 'asset', true);
        $this->addLedger('Purchases', '5001', 'expenses');
        $this->addLedger('Carriage Inward', '5004', 'expenses');
        $this->addLedger('Cost of Goods Sold', '5110', 'cost_of_goods_sold', true);
        $this->addLedger('Input VAT', '1403', 'asset');
        $this->addLedger('Administrative Expenses', '6200', 'expenses', true);
        $this->addLedger('Expense Payables', '2450', 'liability', true);
        $this->addLedger('Investor Loans', '2500', 'liability', true);
        $this->addLedger('Investor Profit Sharing', '8116', 'expenses');

        DB::table('contacts')->insert([
            'id' => 7, 'business_id' => 1, 'type' => 'customer', 'name' => 'Mr. Contact Person',
            'supplier_business_name' => 'Healthcare Pharmaceuticals Ltd.', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->customerLedger = $this->addLedger('Healthcare Pharmaceuticals Ltd.', '110001', 'asset', false, 1);
        DB::table('transactions')->insert([
            'id' => 33, 'business_id' => 1, 'type' => 'sell', 'status' => 'final', 'contact_id' => 7,
            'transaction_date' => '2026-12-30 00:00:00', 'created_by' => 1, 'tax_amount' => 0, 'tax_id' => null,
            'item_tax_rate_id' => 9, 'item_tax_amount' => 50, 'total_before_tax' => 1050,
            'final_total' => 1050, 'discount_amount' => 0, 'invoice_no' => '2026/TEST-1',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('transaction_sell_lines')->insert([
            'transaction_id' => 33, 'quantity' => 1, 'item_tax' => 50, 'tax_id' => 9,
        ]);
        DB::table('accounts')->insert(['id' => 4, 'business_id' => 1, 'name' => 'BRAC Bank', 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        DB::purge('operational_journal_test');
        Config::set('database.default', $this->previousDefaultConnection);
        DB::setDefaultConnection($this->previousDefaultConnection);
        parent::tearDown();
    }

    public function test_final_sale_posts_explicit_item_vat_to_company_receivable_and_vat_payable()
    {
        $this->assertSame('operational_journal_test', (new AccountingAccount())->getConnection()->getName());
        $this->assertSame(1, AccountingAccount::where('business_id', 1)->where('gl_code', '1100')->where('is_control_ledger', true)->count());
        $transaction = Transaction::findOrFail(33);
        (new OperationalPostingService())->sell($transaction);

        $this->assertLine(33, $this->customerLedger->id, 'debit', 1050, 'customer_company', $this->customerLedger->id);
        $this->assertLine(33, $this->accountId('4001'), 'credit', 1000);
        $this->assertLine(33, $this->accountId('2120'), 'credit', 50);
        $this->assertBalanced();
    }

    public function test_sale_with_unclassified_item_charge_does_not_post_a_journal()
    {
        DB::table('transaction_sell_lines')->where('transaction_id', 33)->update(['tax_id' => null]);
        DB::table('transactions')->where('id', 33)->update(['item_tax_rate_id' => null]);

        try {
            (new OperationalPostingService())->sell(Transaction::findOrFail(33));
            $this->fail('An unclassified item charge must be rejected.');
        } catch (\DomainException $exception) {
            $this->assertStringContainsString('cannot be classified safely', $exception->getMessage());
        }
        $this->assertSame(0, DB::table('accounting_acc_trans_mappings')->count());
        $this->assertSame(0, DB::table('accounting_accounts_transactions')->count());
    }

    public function test_sales_payment_posts_bank_vds_and_ait_against_company_ledger()
    {
        (new OperationalPostingService())->sell(Transaction::findOrFail(33));
        DB::table('transaction_payments')->insert([
            'id' => 55, 'business_id' => 1, 'transaction_id' => 33, 'amount' => 1000,
            'method' => 'bank_transfer', 'account_id' => 4, 'payment_ref_no' => 'SP-TEST',
            'paid_on' => '2026-12-30 00:00:00', 'created_by' => 1, 'is_return' => false,
            'is_advance' => false, 'vds_amount' => 30, 'ait_amount' => 20,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new OperationalPostingService())->payment(TransactionPayment::findOrFail(55));

        $mappingId = DB::table('accounting_journal_sources')->where('source_type', 'transaction_payment')->where('source_id', 55)->where('purpose', 'payment')->value('current_mapping_id');
        $lines = DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $mappingId)->get();
        $this->assertLineIn($lines, $this->accountId('1002'), 'debit', 1000);
        $this->assertLineIn($lines, $this->customerLedger->id, 'credit', 1050, 'customer_company', $this->customerLedger->id);
        $this->assertLineIn($lines, $this->accountNamed('VDS Receivable'), 'debit', 30);
        $this->assertLineIn($lines, $this->accountNamed('AIT Receivable'), 'debit', 20);
        $this->assertBalanced();
    }

    public function test_deduction_only_sales_payment_posts_without_assuming_a_bank_account()
    {
        (new OperationalPostingService())->sell(Transaction::findOrFail(33));
        DB::table('transaction_payments')->insert([
            'id' => 58, 'business_id' => 1, 'transaction_id' => 33, 'amount' => 0,
            'method' => 'other', 'account_id' => null, 'payment_ref_no' => 'SP-TAX-ONLY',
            'paid_on' => '2026-12-30 00:00:00', 'created_by' => 1, 'is_return' => false,
            'is_advance' => false, 'vds_amount' => 50, 'ait_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new OperationalPostingService())->payment(TransactionPayment::findOrFail(58));
        $mappingId = DB::table('accounting_journal_sources')->where('source_type', 'transaction_payment')
            ->where('source_id', 58)->where('purpose', 'payment')->value('current_mapping_id');
        $lines = DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $mappingId)->get();

        $this->assertCount(2, $lines);
        $this->assertLineIn($lines, $this->customerLedger->id, 'credit', 50, 'customer_company', $this->customerLedger->id);
        $this->assertLineIn($lines, $this->accountNamed('VDS Receivable'), 'debit', 50);
        $this->assertBalanced();
    }

    public function test_partial_sales_order_delivery_posts_only_delivered_cost_and_reposts_as_quantity_grows()
    {
        $inventoryLedger = $this->addLedger('Inventory Asset', '130001', 'asset');
        DB::table('transactions')->insert([
            'id' => 34, 'business_id' => 1, 'type' => 'purchase', 'status' => 'received', 'contact_id' => 8,
            'transaction_date' => '2026-12-30 00:00:00', 'created_by' => 1, 'total_before_tax' => 200,
            'final_total' => 220, 'shipping_charges' => 20, 'ref_no' => 'PO-DELIVERY',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('purchase_lines')->insert([
            'id' => 44, 'transaction_id' => 34, 'quantity' => 2, 'purchase_price' => 100,
            'item_tax' => 0,
        ]);
        DB::table('purchase_shipping_allocations')->insert([
            'transaction_id' => 34, 'shipping_line_id' => 3, 'amount' => 20, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sellLineId = DB::table('transaction_sell_lines')->where('transaction_id', 33)->value('id');
        DB::table('transaction_sell_lines')->where('id', $sellLineId)->update(['so_line_id' => 99]);
        DB::table('transaction_sell_lines_purchase_lines')->insert([
            'sell_line_id' => $sellLineId, 'purchase_line_id' => 44, 'quantity' => 1, 'qty_returned' => 0,
        ]);
        DB::table('sales_order_deliveries')->insert([
            'business_id' => 1, 'sales_order_id' => 90, 'invoice_id' => 33, 'invoice_line_id' => $sellLineId,
            'quantity' => 0.4, 'delivered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $posting = new OperationalPostingService();
        $posting->sell(Transaction::findOrFail(33));
        $source = DB::table('accounting_journal_sources')->where('source_type', 'transaction')->where('source_id', 33)->where('purpose', 'delivery_cogs')->first();
        $lines = DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $source->current_mapping_id)->get();
        $cogsId = AccountingAccount::where('name', 'Cost of Goods Sold (Delivered)')->value('id');
        $this->assertLineIn($lines, $cogsId, 'debit', 44);

        DB::table('sales_order_deliveries')->insert([
            'business_id' => 1, 'sales_order_id' => 90, 'invoice_id' => 33, 'invoice_line_id' => $sellLineId,
            'quantity' => 0.6, 'delivered_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $posting->sell(Transaction::findOrFail(33));
        $source = DB::table('accounting_journal_sources')->where('source_type', 'transaction')->where('source_id', 33)->where('purpose', 'delivery_cogs')->first();
        $lines = DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $source->current_mapping_id)->get();
        $this->assertLineIn($lines, $cogsId, 'debit', 110);
        $this->assertLineIn($lines, $inventoryLedger->id, 'credit', 100);
        $this->assertLineIn($lines, $this->accountId('5004'), 'credit', 10);
        $this->assertBalanced();
    }

    public function test_problem_queue_keeps_reason_until_a_successful_repost()
    {
        $problems = new JournalProblemService();
        $problems->record(1, 'transaction', 33, 'sell', '2026/TEST-1', 'Company name is unclear.');
        $problems->record(1, 'transaction', 33, 'sell', '2026/TEST-1', 'Company name is unclear.');

        $problem = DB::table('accounting_journal_problems')->where('source_id', 33)->first();
        $this->assertSame('open', $problem->status);
        $this->assertSame(2, (int) $problem->attempts);
        $this->assertSame('Company name is unclear.', $problem->reason);

        $problems->resolve(1, 'transaction', 33);
        $this->assertSame('resolved', DB::table('accounting_journal_problems')->where('source_id', 33)->value('status'));
    }

    public function test_edit_reverses_and_reposts_once_and_delete_reverses_current_journal()
    {
        $posting = new OperationalPostingService();
        $posting->sell(Transaction::findOrFail(33));
        $source = DB::table('accounting_journal_sources')->where('source_type', 'transaction')->where('source_id', 33)->where('purpose', 'sales_invoice')->first();
        $firstMapping = $source->current_mapping_id;

        DB::table('transactions')->where('id', 33)->update(['item_tax_amount' => 60, 'total_before_tax' => 1060, 'final_total' => 1060]);
        DB::table('transaction_sell_lines')->where('transaction_id', 33)->update(['item_tax' => 60]);
        $posting->sell(Transaction::findOrFail(33));
        $posting->sell(Transaction::findOrFail(33));

        $source = DB::table('accounting_journal_sources')->where('id', $source->id)->first();
        $secondMapping = $source->current_mapping_id;
        $this->assertNotSame((int) $firstMapping, (int) $secondMapping);
        $this->assertSame(3, (int) $source->source_version);
        $this->assertLineIn(DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $secondMapping)->get(), $this->customerLedger->id, 'debit', 1060, 'customer_company', $this->customerLedger->id);
        $this->assertSame(1, DB::table('accounting_acc_trans_mappings')->where('reversal_of_id', $firstMapping)->count());

        (new \Modules\Accounting\Utils\BalancedJournalService())->remove(1, 'transaction', 33, 'sales_invoice', '2026-12-30', 1, 'Deleted test sale');
        $this->assertNull(DB::table('accounting_journal_sources')->where('id', $source->id)->value('current_mapping_id'));
        $this->assertSame(1, DB::table('accounting_acc_trans_mappings')->where('reversal_of_id', $secondMapping)->count());
        $this->assertBalanced();
    }

    public function test_purchase_shipping_expense_and_investor_flows_post_balanced_journals()
    {
        DB::table('contacts')->insert([
            'id' => 8, 'business_id' => 1, 'type' => 'supplier', 'name' => 'Supplier Contact',
            'supplier_business_name' => 'Supplier Ltd.', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('shipping_lines')->insert(['id' => 3, 'business_id' => 1, 'name' => 'Carrier Ltd.', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('transactions')->insert([
            'id' => 34, 'business_id' => 1, 'type' => 'purchase', 'status' => 'received', 'contact_id' => 8,
            'transaction_date' => '2026-12-30 00:00:00', 'created_by' => 1, 'tax_amount' => 50, 'tax_id' => 9,
            'total_before_tax' => 1050, 'final_total' => 1150, 'shipping_charges' => 100,
            'ref_no' => 'PO-TEST', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('purchase_lines')->insert(['transaction_id' => 34, 'quantity' => 1, 'purchase_price' => 1000, 'item_tax' => 0]);
        DB::table('purchase_shipping_allocations')->insert([
            'transaction_id' => 34, 'shipping_line_id' => 3, 'amount' => 100, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $inventoryLedger = $this->addLedger('Inventory Asset', '130001', 'asset');
        $posting = new OperationalPostingService();
        $posting->purchase(Transaction::findOrFail(34));
        $supplierLedgerId = AccountingAccount::where('name', 'Supplier Ltd.')->value('id');
        $carrierLedgerId = AccountingAccount::where('name', 'Carrier Ltd.')->value('id');
        $this->assertLine(34, $inventoryLedger->id, 'debit', 1000);
        $this->assertLine(34, $this->accountId('1403'), 'debit', 50);
        $this->assertLine(34, $this->accountId('5004'), 'debit', 100);
        $this->assertLine(34, $supplierLedgerId, 'credit', 1050, 'supplier', 8);
        $this->assertLine(34, $carrierLedgerId, 'credit', 100, 'shipping_line', 3);

        DB::table('transaction_payments')->insert([
            'id' => 56, 'business_id' => 1, 'transaction_id' => 34, 'amount' => 1050,
            'method' => 'bank_transfer', 'account_id' => 4, 'payment_ref_no' => 'PP-TEST',
            'paid_on' => '2026-12-30 00:00:00', 'created_by' => 1, 'is_return' => false,
            'is_advance' => false, 'vds_amount' => 0, 'ait_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $posting->payment(TransactionPayment::findOrFail(56));
        $purchasePaymentMapping = DB::table('accounting_journal_sources')->where('source_type', 'transaction_payment')->where('source_id', 56)->where('purpose', 'payment')->value('current_mapping_id');
        $purchasePaymentLines = DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $purchasePaymentMapping)->get();
        $this->assertLineIn($purchasePaymentLines, $supplierLedgerId, 'debit', 1050, 'supplier', 8);
        $this->assertLineIn($purchasePaymentLines, $this->accountId('1002'), 'credit', 1050);
        $this->assertBalanced();

        DB::table('transaction_payments')->insert([
            'id' => 59, 'business_id' => 1, 'transaction_id' => null, 'amount' => 250,
            'method' => 'bank_transfer', 'account_id' => 4, 'payment_ref_no' => 'SUP-ADV-TEST',
            'paid_on' => '2026-12-30 00:00:00', 'created_by' => 1, 'is_return' => false,
            'is_advance' => true, 'payment_for' => 8, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $posting->payment(TransactionPayment::findOrFail(59));
        $advanceMapping = DB::table('accounting_journal_sources')->where('source_type', 'transaction_payment')
            ->where('source_id', 59)->where('purpose', 'advance')->value('current_mapping_id');
        $supplierAdvanceId = AccountingAccount::where('source_type', 'supplier_advance')->where('source_id', 8)->value('id');
        $this->assertLineIn(DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $advanceMapping)->get(), $supplierAdvanceId, 'debit', 250, 'supplier', 8);
        $this->assertLineIn(DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $advanceMapping)->get(), $this->accountId('1002'), 'credit', 250);

        DB::table('transactions')->insert([
            'id' => 41, 'business_id' => 1, 'type' => 'purchase_order', 'status' => 'ordered', 'contact_id' => 8,
            'transaction_date' => '2026-12-30 00:00:00', 'created_by' => 1, 'final_total' => 200,
            'ref_no' => 'PO-ADV-TEST', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('transaction_payments')->insert([
            'id' => 60, 'business_id' => 1, 'transaction_id' => 41, 'amount' => 200,
            'method' => 'bank_transfer', 'account_id' => 4, 'payment_ref_no' => 'PO-ADV-PAY-TEST',
            'paid_on' => '2026-12-30 00:00:00', 'created_by' => 1, 'is_return' => false,
            'is_advance' => true, 'vds_amount' => 0, 'ait_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $posting->payment(TransactionPayment::findOrFail(60));
        $poPaymentMapping = DB::table('accounting_journal_sources')->where('source_type', 'transaction_payment')
            ->where('source_id', 60)->where('purpose', 'payment')->value('current_mapping_id');
        $this->assertLineIn(DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $poPaymentMapping)->get(), $supplierAdvanceId, 'debit', 200, 'supplier', 8);
        $this->assertLineIn(DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $poPaymentMapping)->get(), $this->accountId('1002'), 'credit', 200);

        DB::table('transactions')->insert([
            'id' => 42, 'business_id' => 1, 'type' => 'purchase', 'status' => 'received', 'contact_id' => 8,
            'transaction_date' => '2026-12-30 00:00:00', 'created_by' => 1, 'total_before_tax' => 250,
            'final_total' => 250, 'purchase_order_ids' => '[41]', 'ref_no' => 'PO-ADV-RECEIPT-1',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('purchase_lines')->insert(['transaction_id' => 42, 'quantity' => 1, 'purchase_price' => 250, 'item_tax' => 0]);
        $posting->purchase(Transaction::findOrFail(42));
        $firstReceipt = DB::table('accounting_journal_sources')->where('source_type', 'transaction')->where('source_id', 42)->where('purpose', 'purchase_receipt')->value('current_mapping_id');
        $this->assertLineIn(DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $firstReceipt)->get(), $supplierAdvanceId, 'credit', 200, 'supplier', 8);
        $this->assertLineIn(DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $firstReceipt)->get(), $supplierLedgerId, 'credit', 50, 'supplier', 8);

        DB::table('transactions')->insert([
            'id' => 43, 'business_id' => 1, 'type' => 'purchase', 'status' => 'received', 'contact_id' => 8,
            'transaction_date' => '2026-12-30 00:00:00', 'created_by' => 1, 'total_before_tax' => 100,
            'final_total' => 100, 'purchase_order_ids' => '[41]', 'ref_no' => 'PO-ADV-RECEIPT-2',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('purchase_lines')->insert(['transaction_id' => 43, 'quantity' => 1, 'purchase_price' => 100, 'item_tax' => 0]);
        $posting->purchase(Transaction::findOrFail(43));
        $secondReceipt = DB::table('accounting_journal_sources')->where('source_type', 'transaction')->where('source_id', 43)->where('purpose', 'purchase_receipt')->value('current_mapping_id');
        $this->assertLineIn(DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $secondReceipt)->get(), $supplierLedgerId, 'credit', 100, 'supplier', 8);
        $this->assertSame(0, DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $secondReceipt)->where('accounting_account_id', $supplierAdvanceId)->count());

        DB::table('shipping_lines')->insert(['id' => 4, 'business_id' => 1, 'name' => 'Hand Carry', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('transactions')->insert([
            'id' => 36, 'business_id' => 1, 'type' => 'purchase', 'status' => 'received', 'contact_id' => 8,
            'transaction_date' => '2026-12-30 00:00:00', 'created_by' => 1, 'total_before_tax' => 50,
            'final_total' => 90, 'shipping_charges' => 40, 'ref_no' => 'PO-HAND-CARRY',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('purchase_lines')->insert(['transaction_id' => 36, 'quantity' => 1, 'purchase_price' => 50, 'item_tax' => 0]);
        DB::table('purchase_shipping_allocations')->insert([
            'transaction_id' => 36, 'shipping_line_id' => 4, 'amount' => 40, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $posting->purchase(Transaction::findOrFail(36));
        $handCarryLedgerId = AccountingAccount::where('source_type', 'shipping_line')->where('source_id', 4)->value('id');
        $this->assertNotSame($carrierLedgerId, $handCarryLedgerId);
        $this->assertSame('2113002', AccountingAccount::findOrFail($handCarryLedgerId)->gl_code);
        $this->assertLine(36, $inventoryLedger->id, 'debit', 50);
        $this->assertLine(36, $this->accountId('5004'), 'debit', 40);
        $this->assertLine(36, $handCarryLedgerId, 'credit', 40, 'shipping_line', 4);
        $this->assertBalanced();

        DB::table('expense_categories')->insert(['id' => 1, 'business_id' => 1, 'name' => 'Office Supplies', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('transactions')->insert([
            'id' => 35, 'business_id' => 1, 'type' => 'expense', 'status' => 'final', 'expense_category_id' => 1,
            'transaction_date' => '2026-12-30 00:00:00', 'created_by' => 1, 'tax_amount' => 0,
            'total_before_tax' => 300, 'final_total' => 300, 'ref_no' => 'EXP-TEST',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $posting->expense(Transaction::findOrFail(35));
        $expenseId = AccountingAccount::where('name', 'Office Supplies')->value('id');
        $payableId = AccountingAccount::where('name', 'Expense Payable Clearing')->value('id');
        $this->assertLine(35, $expenseId, 'debit', 300);
        $this->assertLine(35, $payableId, 'credit', 300);

        DB::table('transaction_payments')->insert([
            'id' => 57, 'business_id' => 1, 'transaction_id' => 35, 'amount' => 300,
            'method' => 'bank_transfer', 'account_id' => 4, 'payment_ref_no' => 'EP-TEST',
            'paid_on' => '2026-12-30 00:00:00', 'created_by' => 1, 'is_return' => false,
            'is_advance' => false, 'vds_amount' => 0, 'ait_amount' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $posting->payment(TransactionPayment::findOrFail(57));
        $expensePaymentMapping = DB::table('accounting_journal_sources')->where('source_type', 'transaction_payment')->where('source_id', 57)->where('purpose', 'payment')->value('current_mapping_id');
        $expensePaymentLines = DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $expensePaymentMapping)->get();
        $this->assertLineIn($expensePaymentLines, $payableId, 'debit', 300);
        $this->assertLineIn($expensePaymentLines, $this->accountId('1002'), 'credit', 300);

        DB::table('investors')->insert(['id' => 2, 'name' => 'Investor A', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('investments')->insert(['id' => 2, 'business_id' => 1, 'investor_id' => 2, 'invoice_no' => 'INV-TEST', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('investment_transactions')->insert([
            ['id' => 71, 'investment_id' => 2, 'type' => 'investment', 'amount' => 500, 'transaction_date' => '2026-12-30 00:00:00', 'account_id' => 4, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 72, 'investment_id' => 2, 'type' => 'return', 'amount' => 550, 'transaction_date' => '2026-12-30 00:00:00', 'account_id' => 4, 'created_by' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $investorLedgerId = null;
        $posting->investment(\App\Models\InvestmentTransaction::findOrFail(71));
        $investorLedgerId = AccountingAccount::where('name', 'Investor A')->value('id');
        $investmentMapping = DB::table('accounting_journal_sources')->where('source_type', 'investment_transaction')->where('source_id', 71)->value('current_mapping_id');
        $investmentLines = DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $investmentMapping)->get();
        $this->assertLineIn($investmentLines, $this->accountId('1002'), 'debit', 500);
        $this->assertLineIn($investmentLines, $investorLedgerId, 'credit', 500, 'investor', 2);
        $posting->investment(\App\Models\InvestmentTransaction::findOrFail(72));
        $returnMapping = DB::table('accounting_journal_sources')->where('source_type', 'investment_transaction')->where('source_id', 72)->value('current_mapping_id');
        $returnLines = DB::table('accounting_accounts_transactions')->where('acc_trans_mapping_id', $returnMapping)->get();
        $this->assertLineIn($returnLines, $investorLedgerId, 'debit', 500, 'investor', 2);
        $this->assertLineIn($returnLines, $this->accountId('8116'), 'debit', 50);
        $this->assertLineIn($returnLines, $this->accountId('1002'), 'credit', 550);
        $this->assertBalanced();
    }

    protected function addLedger($name, $code, $type, $control = false, $parentId = null)
    {
        $id = DB::table('accounting_accounts')->insertGetId([
            'business_id' => 1, 'name' => $name, 'gl_code' => $code,
            'account_primary_type' => $type, 'parent_account_id' => $parentId,
            'status' => 'active', 'is_control_ledger' => $control,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return AccountingAccount::findOrFail($id);
    }

    protected function accountId($code)
    {
        return AccountingAccount::where('gl_code', (string) $code)->value('id');
    }

    protected function accountNamed($name)
    {
        return AccountingAccount::where('name', $name)->value('id');
    }

    protected function assertLine($transactionId, $accountId, $type, $amount, $subledgerType = null, $subledgerId = null)
    {
        $line = DB::table('accounting_accounts_transactions')->where('transaction_id', $transactionId)
            ->where('accounting_account_id', $accountId)->where('type', $type)->first();
        $this->assertNotNull($line);
        $this->assertEquals($amount, (float) $line->amount);
        if ($subledgerType) {
            $this->assertSame($subledgerType, $line->subledger_type);
            $this->assertSame((int) $subledgerId, (int) $line->subledger_id);
        }
    }

    protected function assertLineIn($lines, $accountId, $type, $amount, $subledgerType = null, $subledgerId = null)
    {
        $line = $lines->first(function ($candidate) use ($accountId, $type) {
            return (int) $candidate->accounting_account_id === (int) $accountId && $candidate->type === $type;
        });
        $this->assertNotNull($line);
        $this->assertEquals($amount, (float) $line->amount);
        if ($subledgerType) {
            $this->assertSame($subledgerType, $line->subledger_type);
            $this->assertSame((int) $subledgerId, (int) $line->subledger_id);
        }
    }

    protected function assertBalanced()
    {
        $totals = DB::table('accounting_accounts_transactions')->selectRaw("SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END) as debits, SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) as credits")->first();
        $this->assertEquals((float) $totals->debits, (float) $totals->credits);
    }
}
