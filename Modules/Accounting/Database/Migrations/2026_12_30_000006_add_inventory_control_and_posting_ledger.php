<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Entities\AccountingAccountType;

class AddInventoryControlAndPostingLedger extends Migration
{
    public function up()
    {
        $businessIds = AccountingAccount::where('gl_code', '1000')
            ->where('is_control_ledger', true)
            ->pluck('business_id')
            ->unique();

        foreach ($businessIds as $businessId) {
            DB::transaction(function () use ($businessId) {
                $currentAssets = AccountingAccountType::where('business_id', $businessId)
                    ->where('account_type', 'sub_type')
                    ->where('account_primary_type', 'asset')
                    ->where('name', 'Current Assets')
                    ->lockForUpdate()
                    ->first();

                if (! $currentAssets) {
                    throw new RuntimeException('Cannot add Inventory: Current Assets group is missing for business '.$businessId.'.');
                }

                $detail = AccountingAccountType::where('business_id', $businessId)
                    ->where('account_type', 'detail_type')
                    ->where('parent_id', $currentAssets->id)
                    ->where('name', 'Inventory')
                    ->first();

                if (! $detail) {
                    $detail = AccountingAccountType::create([
                        'business_id' => $businessId,
                        'parent_id' => $currentAssets->id,
                        'name' => 'Inventory',
                        'account_type' => 'detail_type',
                        'account_primary_type' => 'asset',
                        'created_by' => 1,
                    ]);
                }

                $control = AccountingAccount::where('business_id', $businessId)
                    ->where('gl_code', '1300')
                    ->lockForUpdate()
                    ->first();

                if ($control && (! $control->is_control_ledger
                    || $control->account_primary_type !== 'asset'
                    || (int) $control->account_sub_type_id !== (int) $currentAssets->id)) {
                    throw new RuntimeException('GL code 1300 is already assigned outside Inventory under Current Assets for business '.$businessId.'.');
                }

                if (! $control) {
                    $control = AccountingAccount::create([
                        'business_id' => $businessId,
                        'name' => 'Inventory',
                        'gl_code' => '1300',
                        'account_primary_type' => 'asset',
                        'account_sub_type_id' => $currentAssets->id,
                        'detail_type_id' => $detail->id,
                        'status' => 'active',
                        'is_control_ledger' => true,
                        'created_by' => 1,
                    ]);
                }

                $posting = AccountingAccount::where('business_id', $businessId)
                    ->where('gl_code', '130001')
                    ->lockForUpdate()
                    ->first();

                if ($posting && ($posting->is_control_ledger || (int) $posting->parent_account_id !== (int) $control->id)) {
                    throw new RuntimeException('GL code 130001 is already assigned outside the Inventory control ledger for business '.$businessId.'.');
                }

                if (! $posting) {
                    AccountingAccount::create([
                        'business_id' => $businessId,
                        'name' => 'Inventory Asset',
                        'gl_code' => '130001',
                        'account_primary_type' => 'asset',
                        'account_sub_type_id' => $currentAssets->id,
                        'detail_type_id' => $detail->id,
                        'parent_account_id' => $control->id,
                        'status' => 'active',
                        'is_control_ledger' => false,
                        'created_by' => 1,
                    ]);
                }
            });
        }
    }

    public function down()
    {
        $controls = AccountingAccount::where('gl_code', '1300')->where('name', 'Inventory')->get();
        foreach ($controls as $control) {
            $posting = AccountingAccount::where('business_id', $control->business_id)
                ->where('gl_code', '130001')->where('parent_account_id', $control->id)->first();
            if ($posting && DB::table('accounting_accounts_transactions')->where('accounting_account_id', $posting->id)->exists()) {
                continue;
            }
            if ($posting) $posting->delete();

            if (DB::table('accounting_accounts_transactions')->where('accounting_account_id', $control->id)->exists()) {
                continue;
            }
            $control->delete();
            AccountingAccountType::where('business_id', $control->business_id)
                ->where('name', 'Inventory')->where('account_type', 'detail_type')->delete();
        }
    }
}
