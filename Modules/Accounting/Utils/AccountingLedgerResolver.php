<?php

namespace Modules\Accounting\Utils;

use App\Account;
use App\Contact;
use App\Models\Investor;
use Modules\Accounting\Entities\AccountingAccount;

/** Resolves posting leaves in the business's existing chart without renumbering it. */
class AccountingLedgerResolver
{
    public function byCode($businessId, $code)
    {
        $account = AccountingAccount::where('business_id', $businessId)->where('gl_code', (string) $code)->where('status', 'active')->first();
        if (! $account || $account->is_control_ledger) {
            throw new \DomainException('No active posting ledger exists for GL code '.$code.'.');
        }

        return $account;
    }

    public function control($businessId, $code, $name, $primaryType)
    {
        $account = AccountingAccount::where('business_id', $businessId)->where('gl_code', (string) $code)->where('is_control_ledger', true)->first();
        if (! $account) {
            $account = AccountingAccount::where('business_id', $businessId)
                ->where('is_control_ledger', true)
                ->where('account_primary_type', $primaryType)
                ->where('name', 'like', '%'.$name.'%')
                ->first();
        }
        if (! $account) {
            throw new \DomainException('The chart is missing the '.$name.' control ledger.');
        }

        return $account;
    }

    public function subledger($businessId, AccountingAccount $parent, $sourceType, $sourceId, $name)
    {
        $account = AccountingAccount::where('business_id', $businessId)
            ->where('source_type', $sourceType)->where('source_id', $sourceId)->first();
        if ($account) {
            if ((int) $account->parent_account_id !== (int) $parent->id) {
                throw new \DomainException('The existing subledger is under a different control ledger.');
            }

            return $account;
        }

        $account = AccountingAccount::where('business_id', $businessId)
            ->where('parent_account_id', $parent->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($name))])
            ->first();

        if ($account) {
            if (empty($account->source_type)) {
                $account->source_type = $sourceType;
                $account->source_id = $sourceId;
                $account->save();
            }

            return $account;
        }

        $account = new AccountingAccount();
        $account->business_id = $businessId;
        $account->name = trim($name) ?: ucfirst($sourceType).' '.$sourceId;
        $account->gl_code = $this->nextUnusedCode($businessId, $parent->gl_code);
        $account->account_primary_type = $parent->account_primary_type;
        $account->account_sub_type_id = $parent->account_sub_type_id;
        $account->detail_type_id = $parent->detail_type_id;
        $account->parent_account_id = $parent->id;
        $account->source_type = $sourceType;
        $account->source_id = $sourceId;
        $account->status = 'active';
        $account->is_control_ledger = false;
        $account->created_by = auth()->id() ?: 1;
        $account->save();

        return $account;
    }

    public function customer($businessId, $contactId)
    {
        $contact = Contact::where('business_id', $businessId)->findOrFail($contactId);
        $parent = $this->control($businessId, '1100', 'receivable', 'asset');
        $companyName = trim((string) $contact->supplier_business_name) ?: trim((string) $contact->name);
        $companyAccount = AccountingAccount::where('business_id', $businessId)
            ->where('parent_account_id', $parent->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($companyName)])->first();
        $legacyAccount = AccountingAccount::where('business_id', $businessId)
            ->where('source_type', 'customer')->where('source_id', $contact->id)->first();
        if ($legacyAccount && trim((string) $legacyAccount->name) !== $companyName) {
            $legacyAccount = null;
        }
        $account = $companyAccount ?: ($legacyAccount ?: $this->customerName($businessId, $companyName));

        if (! $companyAccount) {
            $duplicateNames = AccountingAccount::where('business_id', $businessId)
                ->where('parent_account_id', $parent->id)
                ->whereRaw('LOWER(name) = ?', [mb_strtolower($companyName)])
                ->where('id', '!=', $account->id)->pluck('id');
            AccountingAccount::whereIn('id', $duplicateNames)->update(['status' => 'inactive']);
            if (trim((string) $account->name) !== $companyName) {
                $account->name = $companyName;
            }
            $account->source_type = 'customer_company';
            $account->source_id = $account->id;
            $account->save();
        } elseif ($account->source_type !== 'customer_company' || (int) $account->source_id !== (int) $account->id) {
            $account->source_type = 'customer_company';
            $account->source_id = $account->id;
            $account->save();
        }

        return $account;
    }

    public function customerName($businessId, $companyName)
    {
        $companyName = trim((string) $companyName);
        if ($companyName === '') {
            throw new \DomainException('A customer company name is required for the receivable subledger.');
        }
        $parent = $this->control($businessId, '1100', 'receivable', 'asset');
        $existing = AccountingAccount::where('business_id', $businessId)
            ->where('parent_account_id', $parent->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($companyName)])->first();
        if ($existing) {
            return $existing;
        }

        $account = new AccountingAccount();
        $account->business_id = $businessId;
        $account->name = $companyName;
        $account->gl_code = $this->nextUnusedCode($businessId, $parent->gl_code);
        $account->account_primary_type = $parent->account_primary_type;
        $account->account_sub_type_id = $parent->account_sub_type_id;
        $account->detail_type_id = $parent->detail_type_id;
        $account->parent_account_id = $parent->id;
        $account->source_type = 'customer_company';
        $account->source_id = 0;
        $account->status = 'active';
        $account->is_control_ledger = false;
        $account->created_by = auth()->id() ?: 1;
        $account->save();
        $account->source_id = $account->id;
        $account->save();
        return $account;
    }

    public function supplier($businessId, $contactId)
    {
        $contact = Contact::where('business_id', $businessId)->findOrFail($contactId);
        $parent = $this->control($businessId, '2000', 'payable', 'liability');

        return $this->subledger($businessId, $parent, 'supplier', $contact->id, $contact->name);
    }

    public function carrier($businessId, $shippingLineId)
    {
        $carrier = \App\ShippingLine::where('business_id', $businessId)->findOrFail($shippingLineId);
        $parent = AccountingAccount::where('business_id', $businessId)->where('gl_code', '2113')->first();
        if (! $parent) {
            $parent = $this->control($businessId, '2000', 'payable', 'liability');
        }

        return $this->subledger($businessId, $parent, 'shipping_line', $carrier->id, $carrier->name);
    }

    public function investor($businessId, $investorId)
    {
        $investor = Investor::findOrFail($investorId);
        $parent = $this->control($businessId, '2500', 'short term loan', 'liability');

        return $this->subledger($businessId, $parent, 'investor', $investor->id, $investor->name);
    }

    public function cashAccount($businessId, $legacyAccountId = null, $method = null)
    {
        $legacy = null;
        if ($legacyAccountId) {
            $legacy = Account::where('business_id', $businessId)->find($legacyAccountId);
        }

        $legacyName = strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) optional($legacy)->name));
        if (strpos($legacyName, 'bracbank') !== false) {
            return $this->byCode($businessId, '1002');
        }
        if (strpos($legacyName, 'mercantilebank') !== false) {
            return $this->byCode($businessId, '1003');
        }
        if (in_array($legacyName, ['cash', 'cashinhand', 'officecash', 'pettycash'], true)
            || strtolower((string) $method) === 'cash') {
            return $this->byCode($businessId, '1001');
        }

        if ($legacy) {
            $parent = $this->control($businessId, '1000', 'cash', 'asset');
            return $this->subledger($businessId, $parent, 'cash_account', $legacy->id, $legacy->name);
        }

        $code = '1002';
        try {
            return $this->byCode($businessId, $code);
        } catch (\DomainException $exception) {
            return $parent->child_accounts()->where('status', 'active')->firstOrFail();
        }
    }

    public function ensureLeafUnder($businessId, AccountingAccount $parent, $name, $primaryType = null)
    {
        $account = AccountingAccount::where('business_id', $businessId)->where('parent_account_id', $parent->id)->where('name', $name)->first();
        if ($account && ! $account->is_control_ledger) {
            return $account;
        }

        return $this->subledger($businessId, $parent, 'system_ledger', abs(crc32($name)), $name);
    }

    protected function nextUnusedCode($businessId, $parentCode)
    {
        $prefix = preg_replace('/\D/', '', (string) $parentCode);
        for ($i = 1; $i < 100000; $i++) {
            $candidate = $prefix.str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            if (! AccountingAccount::where('business_id', $businessId)->where('gl_code', $candidate)->exists()) {
                return $candidate;
            }
        }

        throw new \DomainException('No unused GL code is available under '.$parentCode.'.');
    }
}
