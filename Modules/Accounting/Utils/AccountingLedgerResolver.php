<?php

namespace Modules\Accounting\Utils;

use App\Account;
use App\Contact;
use App\Models\Investor;
use Modules\Accounting\Entities\AccountingAccount;

/** Resolves posting leaves in the business's existing chart without renumbering it. */
class AccountingLedgerResolver
{
    const MAX_SUBLEDGER_SEQUENCE = 999999;
    const WARN_WHEN_REMAINING = 1000;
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
        $name = trim((string) $name);
        if ($name === '') {
            throw new \DomainException('A name is required to create an accounting subledger.');
        }
        $account = AccountingAccount::where('business_id', $businessId)
            ->where('source_type', $sourceType)->where('source_id', $sourceId)->first();
        if ($account) {
            if ((int) $account->parent_account_id !== (int) $parent->id) {
                throw new \DomainException('The existing subledger is under a different control ledger.');
            }

            if ($account->name !== $name) {
                $account->name = $name;
                $account->save();
            }
            return $account;
        }

        $normalizedName = $this->normalizeName($name);
        $account = AccountingAccount::where('business_id', $businessId)->where('parent_account_id', $parent->id)
            ->get()->first(function ($candidate) use ($normalizedName) {
                return $this->normalizeName($candidate->name) === $normalizedName;
            });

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
        $account->name = $name;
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
        $companyName = $this->customerCompanyName($contact);
        $companyAccount = AccountingAccount::where('business_id', $businessId)
            ->where('parent_account_id', $parent->id)
            ->get()->first(function ($candidate) use ($companyName) {
                return $this->normalizeName($candidate->name) === $this->normalizeName($companyName);
            });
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

    public function customerCompanyName(Contact $contact)
    {
        $companyName = trim((string) $contact->supplier_business_name) ?: trim((string) $contact->name);
        if ($this->isMarico($companyName)) {
            $city = $this->maricoCity($contact);
            if ($city) {
                return 'Marico Bangladesh Ltd. '.$city;
            }
        }

        return $companyName;
    }

    public function supplierCompanyName(Contact $contact)
    {
        return trim((string) $contact->supplier_business_name) ?: trim((string) $contact->name);
    }

    public function namedSubledgerExists($businessId, $parentCode, $name)
    {
        if (trim((string) $name) === '') {
            return false;
        }
        $parent = AccountingAccount::where('business_id', $businessId)->where('gl_code', (string) $parentCode)->first();
        if (! $parent) {
            return false;
        }
        $normalizedName = $this->normalizeName($name);
        return AccountingAccount::where('business_id', $businessId)->where('parent_account_id', $parent->id)
            ->get()->contains(function ($candidate) use ($normalizedName) {
                return $this->normalizeName($candidate->name) === $normalizedName;
            });
    }

    public function customerName($businessId, $companyName)
    {
        $companyName = trim((string) $companyName);
        if ($companyName === '') {
            throw new \DomainException('A customer company name is required for the receivable subledger.');
        }
        $parent = $this->control($businessId, '1100', 'receivable', 'asset');
        $normalizedName = $this->normalizeName($companyName);
        $existing = AccountingAccount::where('business_id', $businessId)->where('parent_account_id', $parent->id)
            ->get()->first(function ($candidate) use ($normalizedName) {
                return $this->normalizeName($candidate->name) === $normalizedName;
            });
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
        return $this->subledger($businessId, $parent, 'supplier', $contact->id, $this->supplierCompanyName($contact));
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
        [$prefix, $minimumWidth] = $this->seriesForParent($parentCode);
        $used = [];
        AccountingAccount::where('business_id', $businessId)->where('gl_code', 'like', $prefix.'%')
            ->pluck('gl_code')->each(function ($code) use ($prefix, &$used) {
                $suffix = substr((string) $code, strlen($prefix));
                if ($suffix !== '' && ctype_digit($suffix)) {
                    $used[(int) $suffix] = true;
                }
            });
        for ($i = 1; $i <= self::MAX_SUBLEDGER_SEQUENCE; $i++) {
            $candidate = $prefix.str_pad((string) $i, $minimumWidth, '0', STR_PAD_LEFT);
            if (! isset($used[$i])) {
                return $candidate;
            }
        }

        throw new \DomainException('No unused GL code is available under '.$parentCode.'.');
    }

    public function seriesWarnings($businessId)
    {
        $warnings = [];
        foreach (['2000', '1100', '1400', '2113', '2500', '2450', '1500', '1600'] as $parentCode) {
            $parent = AccountingAccount::where('business_id', $businessId)->where('gl_code', $parentCode)->first();
            if (! $parent) {
                continue;
            }
            try {
                $nextCode = $this->nextUnusedCode($businessId, $parentCode);
                [$prefix] = $this->seriesForParent($parentCode);
                $nextSequence = (int) substr($nextCode, strlen($prefix));
                $remaining = self::MAX_SUBLEDGER_SEQUENCE - $nextSequence + 1;
                if ($remaining <= self::WARN_WHEN_REMAINING) {
                    $warnings[] = ['ledger' => $parent->name, 'next_code' => $nextCode, 'remaining' => max(0, $remaining)];
                }
            } catch (\DomainException $exception) {
                $warnings[] = ['ledger' => $parent->name, 'next_code' => null, 'remaining' => 0];
            }
        }

        return $warnings;
    }

    protected function seriesForParent($parentCode)
    {
        $parentCode = preg_replace('/\D/', '', (string) $parentCode);
        $definitions = [
            '2000' => ['21', 4], '1100' => ['11', 4], '1400' => ['14', 4],
            '2113' => ['2113', 3], '2500' => ['25', 4], '2450' => ['2450', 3],
            '1500' => ['15', 4], '1600' => ['16', 4],
        ];

        return $definitions[$parentCode] ?? [$parentCode, 4];
    }

    protected function normalizeName($name)
    {
        $name = mb_strtolower(trim((string) $name));
        $name = preg_replace('/\blimited\b/u', 'ltd', $name);
        $name = preg_replace('/\bprivate\b/u', 'pvt', $name);
        $name = str_replace('&', ' and ', $name);
        return preg_replace('/[^\pL\pN]+/u', '', $name);
    }

    protected function isMarico($name)
    {
        return strpos($this->normalizeName($name), 'maricobangladesh') === 0;
    }

    protected function maricoCity(Contact $contact)
    {
        $address = mb_strtolower(implode(' ', array_filter([
            $contact->city, $contact->state, $contact->address_line_1, $contact->address_line_2, $contact->shipping_address,
        ])));
        if (preg_match('/chattogram|chittagong|mirsharai|mirsarai/', $address)) {
            return 'Chattogram';
        }
        if (preg_match('/dhaka|gazipur|mouchak|kaliakair|shafipur/', $address)) {
            return 'Dhaka';
        }

        return null;
    }
}
