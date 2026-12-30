<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Entities\AccountingAccount;

class ConsolidateBankAndCashLedgers extends Migration
{
    public function up()
    {
        DB::transaction(function () {
            $definitions = [
                '1002' => ['brac bank', 'brac bank plc'],
                '1003' => ['mercantile bank', 'mercantile bank plc'],
                '1001' => ['cash', 'cash in hand', 'office cash', 'petty cash'],
            ];

            foreach (AccountingAccount::whereIn('gl_code', array_keys($definitions))->where('is_control_ledger', false)->get() as $canonical) {
                $aliases = $definitions[(string) $canonical->gl_code];
                $duplicates = AccountingAccount::where('business_id', $canonical->business_id)
                    ->where('is_control_ledger', false)
                    ->where('id', '!=', $canonical->id)
                    ->where(function ($query) use ($aliases) {
                        foreach ($aliases as $alias) {
                            $query->orWhereRaw('LOWER(TRIM(name)) = ?', [$alias]);
                        }
                    })->get();

                foreach ($duplicates as $duplicate) {
                    DB::table('accounting_accounts_transactions')
                        ->where('accounting_account_id', $duplicate->id)
                        ->update(['accounting_account_id' => $canonical->id]);

                    if (Schema::hasTable('accounting_budgets')) {
                        $duplicateBudgets = DB::table('accounting_budgets')->where('accounting_account_id', $duplicate->id)->get();
                        foreach ($duplicateBudgets as $budget) {
                            $matching = DB::table('accounting_budgets')->where('accounting_account_id', $canonical->id)
                                ->where('financial_year', $budget->financial_year)->first();
                            if ($matching) {
                                $amounts = [];
                                foreach (['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec', 'quarter_1', 'quarter_2', 'quarter_3', 'quarter_4', 'yearly'] as $column) {
                                    $amounts[$column] = (float) $matching->{$column} + (float) $budget->{$column};
                                }
                                DB::table('accounting_budgets')->where('id', $matching->id)->update($amounts);
                                DB::table('accounting_budgets')->where('id', $budget->id)->delete();
                            } else {
                                DB::table('accounting_budgets')->where('id', $budget->id)->update(['accounting_account_id' => $canonical->id]);
                            }
                        }
                    }

                    AccountingAccount::where('parent_account_id', $duplicate->id)->update(['parent_account_id' => $canonical->parent_account_id]);
                    $duplicate->delete();
                }
            }

            // Keep the legacy Payment Account ids referenced by old payments while
            // aligning their labels with the canonical chart accounts.
            DB::table('accounts')->where('business_id', 1)->whereRaw('LOWER(TRIM(name)) = ?', ['brac bank plc'])
                ->update(['name' => 'BRAC Bank']);
            DB::table('accounts')->where('business_id', 1)->whereRaw('LOWER(TRIM(name)) = ?', ['mercantile bank plc'])
                ->update(['name' => 'Mercantile Bank']);

            // Consolidate Office Cash into the existing Cash In Hand payment account.
            $cashAccounts = DB::table('accounts')->where('business_id', 1)->whereNull('deleted_at')->get(['id', 'name']);
            $cashCanonical = $cashAccounts->first(function ($account) {
                return strtolower(trim($account->name)) === 'cash in hand';
            });
            $officeCash = $cashAccounts->first(function ($account) {
                return strtolower(trim($account->name)) === 'office cash';
            });
            if ($officeCash && $cashCanonical) {
                foreach (['account_transactions', 'investment_transactions', 'purchase_shipping_payments', 'transaction_payments'] as $table) {
                    if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'account_id')) {
                        continue;
                    }
                    DB::table($table)->where('account_id', $officeCash->id)->update(['account_id' => $cashCanonical->id]);
                }
                DB::table('accounts')->where('id', $officeCash->id)->update(['is_closed' => 1, 'deleted_at' => now()]);
            }
        });
    }

    public function down()
    {
        // Account history and journal lines are consolidated irreversibly by design.
    }
}
