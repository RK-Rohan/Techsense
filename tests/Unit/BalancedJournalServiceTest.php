<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Utils\BalancedJournalService;
use Tests\TestCase;

class BalancedJournalServiceTest extends TestCase
{
    protected $expense;
    protected $bank;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('database.default', 'sqlite');
        Config::set('database.connections.sqlite', [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $schema = Schema::connection('sqlite');
        $schema->create('accounting_accounts', function ($table) {
            $table->bigIncrements('id');
            $table->integer('business_id');
            $table->string('name');
            $table->string('gl_code');
            $table->string('account_primary_type');
            $table->integer('account_sub_type_id')->nullable();
            $table->integer('detail_type_id')->nullable();
            $table->integer('parent_account_id')->nullable();
            $table->string('status')->default('active');
            $table->integer('created_by')->default(1);
            $table->timestamps();
        });
        $schema->create('accounting_acc_trans_mappings', function ($table) {
            $table->bigIncrements('id');
            $table->integer('business_id');
            $table->string('ref_no');
            $table->string('type');
            $table->integer('created_by');
            $table->dateTime('operation_date');
            $table->text('note')->nullable();
            $table->timestamps();
        });
        $schema->create('accounting_accounts_transactions', function ($table) {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('accounting_account_id');
            $table->integer('acc_trans_mapping_id')->nullable();
            $table->integer('transaction_id')->nullable();
            $table->integer('transaction_payment_id')->nullable();
            $table->decimal('amount', 22, 4);
            $table->string('type');
            $table->string('sub_type');
            $table->string('map_type')->nullable();
            $table->integer('created_by');
            $table->dateTime('operation_date');
            $table->text('note')->nullable();
            $table->timestamps();
        });
        $schema->create('transaction_payments', function ($table) {
            $table->bigIncrements('id');
            $table->decimal('amount', 22, 4)->default(0);
        });

        require_once base_path('Modules/Accounting/Database/Migrations/2026_12_29_000001_add_journal_source_and_tax_allocation_fields.php');
        (new \AddJournalSourceAndTaxAllocationFields())->up();

        $this->expense = AccountingAccount::create([
            'business_id' => 1, 'name' => 'Expense', 'gl_code' => '6211',
            'account_primary_type' => 'expenses', 'status' => 'active', 'is_control_ledger' => false,
        ]);
        $this->bank = AccountingAccount::create([
            'business_id' => 1, 'name' => 'Bank', 'gl_code' => '1002',
            'account_primary_type' => 'asset', 'status' => 'active', 'is_control_ledger' => false,
        ]);
    }

    public function test_duplicate_source_is_idempotent_and_edits_are_reversed()
    {
        $journal = new BalancedJournalService();
        $first = $journal->post(1, 'transaction', 9, 'expense', '2026-12-29', 1, $this->lines('10.00'));
        $same = $journal->post(1, 'transaction', 9, 'expense', '2026-12-29', 1, $this->lines('10.00'));
        $this->assertSame($first, $same);
        $this->assertSame(1, DB::table('accounting_acc_trans_mappings')->count());

        $journal->post(1, 'transaction', 9, 'expense', '2026-12-29', 1, $this->lines('12.00'));
        $this->assertSame(3, DB::table('accounting_acc_trans_mappings')->count());
        $this->assertBalanced();

        $journal->remove(1, 'transaction', 9, 'expense', '2026-12-29', 1);
        $this->assertSame(4, DB::table('accounting_acc_trans_mappings')->count());
        $this->assertBalanced();
    }

    public function test_unbalanced_journals_are_rejected()
    {
        $this->expectException(\DomainException::class);
        (new BalancedJournalService())->post(1, 'transaction', 9, 'expense', '2026-12-29', 1, [
            ['accounting_account_id' => $this->expense->id, 'amount' => 10, 'type' => 'debit'],
            ['accounting_account_id' => $this->bank->id, 'amount' => 9, 'type' => 'credit'],
        ]);
    }

    public function test_remove_adopts_and_reverses_an_unlinked_legacy_mapping()
    {
        foreach ($this->lines('5.00') as $line) {
            DB::table('accounting_accounts_transactions')->insert([
                'accounting_account_id' => $line['accounting_account_id'],
                'transaction_id' => 22,
                'amount' => $line['amount'],
                'type' => $line['type'],
                'sub_type' => 'sell',
                'map_type' => $line['type'],
                'created_by' => 1,
                'operation_date' => '2026-12-29 00:00:00',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        (new BalancedJournalService())->remove(1, 'transaction', 22, 'sales_invoice', '2026-12-29', 1);
        $this->assertSame(2, DB::table('accounting_acc_trans_mappings')->count());
        $this->assertSame(4, DB::table('accounting_accounts_transactions')->count());
        $this->assertBalanced();
    }

    protected function lines($amount)
    {
        return [
            ['accounting_account_id' => $this->expense->id, 'amount' => $amount, 'type' => 'debit'],
            ['accounting_account_id' => $this->bank->id, 'amount' => $amount, 'type' => 'credit'],
        ];
    }

    protected function assertBalanced()
    {
        $totals = DB::table('accounting_accounts_transactions')->selectRaw("SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END) as debits, SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END) as credits")->first();
        $this->assertEquals((float) $totals->debits, (float) $totals->credits);
    }
}
