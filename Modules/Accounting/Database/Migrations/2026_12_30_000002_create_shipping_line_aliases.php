<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Utils\AccountingLedgerResolver;

class CreateShippingLineAliases extends Migration
{
    public function up()
    {
        Schema::create('shipping_line_aliases', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id');
            $table->unsignedInteger('shipping_line_id');
            $table->string('alias', 191);
            $table->string('normalized_alias', 191);
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();
            $table->unique(['business_id', 'normalized_alias'], 'shipping_alias_business_name_unique');
            $table->index(['shipping_line_id']);
        });

        $groups = [
            'Hand Carry' => ['CN TO BD HAND CARRY'],
            'Moittry' => ['CN TO BD by AIR - MOITTRY', 'Moitrry', 'CN TO BD by AIR - MOITTRY + India', 'CN TO BD BY AIR', 'CN to BD Shipping cost Moitry'],
        ];
        foreach ($groups as $canonicalName => $aliases) {
            $shippingLines = DB::table('shipping_lines')->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($canonicalName)])->get();
            foreach ($shippingLines as $shippingLine) {
                foreach (array_merge([$canonicalName], $aliases) as $alias) {
                    $normalized = preg_replace('/[^\pL\pN]+/u', '', mb_strtolower(trim($alias)));
                    DB::table('shipping_line_aliases')->insertOrIgnore([
                        'business_id' => $shippingLine->business_id,
                        'shipping_line_id' => $shippingLine->id,
                        'alias' => $alias,
                        'normalized_alias' => $normalized,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }

                $carrierLedger = (new AccountingLedgerResolver())->carrier($shippingLine->business_id, $shippingLine->id);
                $parent = AccountingAccount::where('business_id', $shippingLine->business_id)->where('gl_code', '2000')->first();
                if (! $parent) {
                    continue;
                }
                $normalizedAliases = array_map(function ($name) {
                    return preg_replace('/[^\pL\pN]+/u', '', mb_strtolower(trim($name)));
                }, array_merge([$canonicalName], $aliases));
                $oldLedgers = AccountingAccount::where('business_id', $shippingLine->business_id)->where('parent_account_id', $parent->id)
                    ->where('is_control_ledger', false)->get()->filter(function ($account) use ($normalizedAliases) {
                        $normalized = preg_replace('/[^\pL\pN]+/u', '', mb_strtolower(trim($account->name)));
                        return in_array($normalized, $normalizedAliases, true);
                    });
                foreach ($oldLedgers as $oldLedger) {
                    DB::table('accounting_accounts_transactions')->where('accounting_account_id', $oldLedger->id)->update([
                        'accounting_account_id' => $carrierLedger->id,
                        'subledger_type' => 'shipping_line',
                        'subledger_id' => $shippingLine->id,
                    ]);
                    $oldLedger->status = 'inactive';
                    $oldLedger->save();
                }
            }
        }
    }

    public function down()
    {
        Schema::dropIfExists('shipping_line_aliases');
    }
}
