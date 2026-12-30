<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Utils\AccountingLedgerResolver;

class SplitMaricoCityLedgers extends Migration
{
    public function up()
    {
        DB::transaction(function () {
            $businessId = 1;
            $receivable = AccountingAccount::where('business_id', $businessId)->where('gl_code', '1100')->first();
            if (! $receivable) {
                return;
            }

            $contacts = DB::table('contacts')->where('business_id', $businessId)->whereNull('deleted_at')
                ->where(function ($query) {
                    $query->where('supplier_business_name', 'like', '%Marico Bangladesh%')
                        ->orWhere('name', 'like', '%Marico Bangladesh%');
                })->get();
            $contactCities = [];
            foreach ($contacts as $contact) {
                $address = mb_strtolower(implode(' ', array_filter([
                    $contact->city, $contact->state, $contact->address_line_1, $contact->address_line_2, $contact->shipping_address,
                ])));
                if (preg_match('/chattogram|chittagong|mirsharai|mirsarai/', $address)) {
                    $contactCities[$contact->id] = 'Chattogram';
                } elseif (preg_match('/dhaka|gazipur|mouchak|kaliakair|shafipur/', $address)) {
                    $contactCities[$contact->id] = 'Dhaka';
                }
            }
            if (! in_array('Dhaka', $contactCities, true) || ! in_array('Chattogram', $contactCities, true)) {
                return;
            }

            $accounts = AccountingAccount::where('business_id', $businessId)->where('parent_account_id', $receivable->id)
                ->whereRaw('LOWER(name) LIKE ?', ['marico bangladesh%'])->get();
            $dhaka = $accounts->first(function ($account) {
                $name = mb_strtolower($account->name);
                return strpos($name, 'marico') !== false && strpos($name, 'ltd') !== false;
            });
            $chattogram = $accounts->first(function ($account) {
                return strpos(mb_strtolower($account->name), 'limited') !== false;
            });
            $resolver = new AccountingLedgerResolver();
            $dhaka = $dhaka ?: $resolver->customerName($businessId, 'Marico Bangladesh Ltd. Dhaka');
            $chattogram = $chattogram ?: $resolver->customerName($businessId, 'Marico Bangladesh Ltd. Chattogram');
            $oldIds = $accounts->pluck('id')->all();
            $dhaka->name = 'Marico Bangladesh Ltd. Dhaka';
            $dhaka->source_type = 'customer_company';
            $dhaka->source_id = $dhaka->id;
            $dhaka->save();
            $chattogram->name = 'Marico Bangladesh Ltd. Chattogram';
            $chattogram->source_type = 'customer_company';
            $chattogram->source_id = $chattogram->id;
            $chattogram->save();

            foreach ($contactCities as $contactId => $city) {
                $targetId = $city === 'Chattogram' ? $chattogram->id : $dhaka->id;
                $saleIds = DB::table('transactions')->where('business_id', $businessId)->where('type', 'sell')->where('contact_id', $contactId)->pluck('id');
                if ($saleIds->isEmpty()) {
                    continue;
                }
                DB::table('accounting_accounts_transactions')->whereIn('transaction_id', $saleIds)->whereIn('accounting_account_id', $oldIds)
                    ->update(['accounting_account_id' => $targetId]);
                DB::table('accounting_accounts_transactions')->whereIn('transaction_id', $saleIds)->whereIn('accounting_account_id', [$dhaka->id, $chattogram->id])
                    ->where('subledger_type', 'customer_company')->update(['subledger_id' => $targetId]);
                $paymentIds = DB::table('transaction_payments')->whereIn('transaction_id', $saleIds)->pluck('id');
                if ($paymentIds->isNotEmpty()) {
                    DB::table('accounting_accounts_transactions')->whereIn('transaction_payment_id', $paymentIds)->whereIn('accounting_account_id', $oldIds)
                        ->update(['accounting_account_id' => $targetId]);
                    DB::table('accounting_accounts_transactions')->whereIn('transaction_payment_id', $paymentIds)->whereIn('accounting_account_id', [$dhaka->id, $chattogram->id])
                        ->where('subledger_type', 'customer_company')->update(['subledger_id' => $targetId]);
                }
            }
        });
    }

    public function down()
    {
        // City-specific ledger history cannot be safely merged back automatically.
    }
}
