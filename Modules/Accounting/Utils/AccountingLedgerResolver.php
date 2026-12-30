<?php

namespace Modules\Accounting\Utils;

use App\Account;
use App\Contact;
use App\Models\Investor;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\AccountingAccount;

/** Resolves posting leaves in the business's existing chart without renumbering it. */
class AccountingLedgerResolver
{
    const MAX_SUBLEDGER_SEQUENCE = 500;
    const WARN_WHEN_USED = 450;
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
        return DB::transaction(function () use ($businessId, $parent, $sourceType, $sourceId, $name) {
            $parent = AccountingAccount::where('business_id', $businessId)->lockForUpdate()->findOrFail($parent->id);
            if ($parent->status !== 'active') {
                throw new \DomainException('The selected control ledger is inactive; activate it before creating or resolving a subledger.');
            }
            $account = AccountingAccount::where('business_id', $businessId)
                ->where('source_type', $sourceType)->where('source_id', $sourceId)->lockForUpdate()->first();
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
                ->lockForUpdate()->get()->first(function ($candidate) use ($normalizedName) {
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
        }, 3);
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
        return trim((string) $contact->supplier_business_name);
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
        return DB::transaction(function () use ($businessId, $companyName) {
            $parent = AccountingAccount::where('business_id', $businessId)->where('gl_code', '1100')->lockForUpdate()->firstOrFail();
            $normalizedName = $this->normalizeName($companyName);
            $existing = AccountingAccount::where('business_id', $businessId)->where('parent_account_id', $parent->id)
                ->lockForUpdate()->get()->first(function ($candidate) use ($normalizedName) {
                    return $this->normalizeName($candidate->name) === $normalizedName;
                });
            if ($existing) return $existing;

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
        }, 3);
    }

    public function supplier($businessId, $contactId)
    {
        $contact = Contact::where('business_id', $businessId)->findOrFail($contactId);
        $parent = $this->control($businessId, '2000', 'payable', 'liability');
        $name = $this->supplierCompanyName($contact);
        $canonicalName = $this->supplierLedgerName($name);
        if (in_array(mb_strtolower($canonicalName), ['stock item', 'suppliers', 'techsense bangladesh ltd'], true)) {
            throw new \DomainException('Generic or own-company names are not supplier ledger names.');
        }
        if ($canonicalName !== $name) {
            if (trim((string) $contact->supplier_business_name) !== '') $contact->supplier_business_name = $canonicalName;
            else $contact->name = $canonicalName;
            $contact->save();
        }

        $normalizedName = $this->normalizeName($canonicalName);
        $named = AccountingAccount::where('business_id', $businessId)->where('parent_account_id', $parent->id)->where('is_control_ledger', false)
            ->get()->filter(function ($account) use ($normalizedName) { return $this->normalizeName($account->name) === $normalizedName; });
        $activeNamed = $named->where('status', 'active')->values();
        if ($activeNamed->count() > 1) throw new \DomainException('More than one active supplier ledger matches '.$canonicalName.'.');
        $target = $activeNamed->first() ?: $named->first();
        $source = AccountingAccount::where('business_id', $businessId)->where('source_type', 'supplier')->where('source_id', $contact->id)->first();

        if ($target) {
            if ($source && (int) $source->id !== (int) $target->id) {
                if ((int) $source->parent_account_id !== (int) $parent->id) {
                    throw new \DomainException('The supplier contact has a ledger outside Trade & Other Payables.');
                }
                $this->mergeSupplierLedgerHistory($source, $target);
            }
            if ($target->status !== 'active') {
                $target->status = 'active';
                $target->save();
            }
            if (empty($target->source_type)) {
                $target->source_type = 'supplier';
                $target->source_id = $contact->id;
                $target->save();
            }
            return $target;
        }

        if ($source) {
            if ((int) $source->parent_account_id !== (int) $parent->id) {
                throw new \DomainException('The supplier contact has a ledger outside Trade & Other Payables.');
            }
            if ($source->name !== $canonicalName) {
                $source->name = $canonicalName;
                $source->status = 'active';
                $source->save();
            }
            return $source;
        }

        return $this->subledger($businessId, $parent, 'supplier', $contact->id, $canonicalName);
    }

    private function supplierLedgerName($name)
    {
        $name = trim((string) $name);
        if (preg_match('/^\+[^+]+\+$/u', $name)) return $name;
        if (preg_match('/^E\+L(?:\s|$)/iu', $name)) return 'E+L';
        $protected = str_replace('E+L', 'E__PLUS__L', $name);
        $first = preg_split('/\s*\/\s*|\s*\+\s*/u', $protected, 2)[0] ?? $protected;
        return trim(str_replace('E__PLUS__L', 'E+L', $first));
    }

    private function mergeSupplierLedgerHistory(AccountingAccount $source, AccountingAccount $target)
    {
        DB::transaction(function () use ($source, $target) {
            $source = AccountingAccount::where('business_id', $source->business_id)->lockForUpdate()->findOrFail($source->id);
            $target = AccountingAccount::where('business_id', $target->business_id)->lockForUpdate()->findOrFail($target->id);
            $before = DB::table('accounting_accounts_transactions')->where('accounting_account_id', $source->id)
                ->selectRaw("COUNT(*) as lines, COALESCE(SUM(CASE WHEN type='debit' THEN amount ELSE 0 END),0) as debits, COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE 0 END),0) as credits")->first();
            DB::table('accounting_accounts_transactions')->where('accounting_account_id', $source->id)->update(['accounting_account_id' => $target->id]);
            if (DB::table('accounting_accounts_transactions')->where('accounting_account_id', $source->id)->count() !== 0) {
                throw new \RuntimeException('Supplier duplicate journal lines remain after repointing.');
            }
            $after = DB::table('accounting_accounts_transactions')->where('accounting_account_id', $target->id)
                ->selectRaw("COUNT(*) as lines, COALESCE(SUM(CASE WHEN type='debit' THEN amount ELSE 0 END),0) as debits, COALESCE(SUM(CASE WHEN type='credit' THEN amount ELSE 0 END),0) as credits")->first();
            if ((int) $after->lines < (int) $before->lines || (float) $after->debits + 0.0001 < (float) $before->debits || (float) $after->credits + 0.0001 < (float) $before->credits) {
                throw new \RuntimeException('Supplier duplicate journal totals were not preserved.');
            }
            if (DB::getSchemaBuilder()->hasTable('accounting_budgets')) {
                foreach (DB::table('accounting_budgets')->where('accounting_account_id', $source->id)->get() as $budget) {
                    $current = DB::table('accounting_budgets')->where('accounting_account_id', $target->id)->where('financial_year', $budget->financial_year)->first();
                    if (! $current) {
                        DB::table('accounting_budgets')->where('id', $budget->id)->update(['accounting_account_id' => $target->id]);
                        continue;
                    }
                    $values = [];
                    foreach (['jan','feb','mar','apr','may','jun','jul','aug','sep','oct','nov','dec','quarter_1','quarter_2','quarter_3','quarter_4','yearly'] as $column) $values[$column] = (float)$current->{$column} + (float)$budget->{$column};
                    DB::table('accounting_budgets')->where('id', $current->id)->update($values);
                    DB::table('accounting_budgets')->where('id', $budget->id)->delete();
                }
            }
            AccountingAccount::where('parent_account_id', $source->id)->update(['parent_account_id' => $target->id]);
            $source->status = 'inactive';
            $source->save();
        }, 3);
    }

    /** Resolve the inventory asset used when receiving stock purchases. */
    public function purchaseProductAccount($businessId)
    {
        foreach (['Inventory Asset', 'Inventory'] as $name) {
            $matches = AccountingAccount::where('business_id', $businessId)
                ->where('status', 'active')->where('is_control_ledger', false)
                ->where('account_primary_type', 'asset')
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                ->get();
            if ($matches->count() > 1) {
                throw new \DomainException('More than one active '.$name.' asset ledger exists; product posting is ambiguous.');
            }
            if ($matches->count() === 1) {
                return $matches->first();
            }
        }

        return $this->byCode($businessId, '5001');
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
            if (! $legacy) {
                throw new \DomainException('The selected Payment Account does not exist in this business.');
            }
        }

        $methodName = strtolower(trim((string) $method));
        if (! $legacy) {
            if ($methodName === 'cash') {
                return $this->byCode($businessId, '1001');
            }
            throw new \DomainException('A specific bank or cash Payment Account is required; the system will not assume a bank account.');
        }

        $legacyName = strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) optional($legacy)->name));
        if (strpos($legacyName, 'bracbank') !== false) {
            if ($methodName === 'cash') throw new \DomainException('Payment method is Cash but Payment Account is BRAC Bank.');
            return $this->byCode($businessId, '1002');
        }
        if (strpos($legacyName, 'mercantilebank') !== false) {
            if ($methodName === 'cash') throw new \DomainException('Payment method is Cash but Payment Account is Mercantile Bank.');
            return $this->byCode($businessId, '1003');
        }
        if (in_array($legacyName, ['cash', 'cashinhand', 'officecash', 'pettycash'], true)) {
            if ($methodName !== 'cash') throw new \DomainException('Payment Account is Cash but the selected payment method is not Cash.');
            return $this->byCode($businessId, '1001');
        }

        $parent = $this->control($businessId, '1000', 'cash', 'asset');
        $normalizedName = $this->normalizeName($legacy->name);
        $matches = AccountingAccount::where('business_id', $businessId)->where('parent_account_id', $parent->id)
            ->where('status', 'active')->where('is_control_ledger', false)->get()
            ->filter(function ($candidate) use ($normalizedName) {
                return $this->normalizeName($candidate->name) === $normalizedName;
            });
        if ($matches->count() === 1) {
            return $matches->first();
        }
        throw new \DomainException('Payment Account "'.$legacy->name.'" does not resolve to one exact active bank or cash ledger.');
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
        if ((string) $parentCode === '2000') {
            $lastSequence = 0;
            AccountingAccount::where('business_id', $businessId)->where('gl_code', 'like', $prefix.'%')->pluck('gl_code')
                ->each(function ($code) use ($prefix, $minimumWidth, &$lastSequence) {
                    if (preg_match('/^'.preg_quote($prefix, '/').'([0-9]{'.$minimumWidth.'})$/', (string) $code, $matches)) {
                        $lastSequence = max($lastSequence, (int) $matches[1]);
                    }
                });
            for ($i = $lastSequence + 1; $i <= self::MAX_SUBLEDGER_SEQUENCE; $i++) {
                $candidate = $prefix.str_pad((string) $i, $minimumWidth, '0', STR_PAD_LEFT);
                if (! AccountingAccount::where('business_id', $businessId)->where('gl_code', $candidate)->exists()) return $candidate;
            }
            throw new \DomainException('Supplier GL series is full after code '.$prefix.str_pad((string) $lastSequence, $minimumWidth, '0', STR_PAD_LEFT).'.');
        }
        $used = [];
        AccountingAccount::where('business_id', $businessId)->where('gl_code', 'like', $prefix.'%')
            ->pluck('gl_code')->each(function ($code) use ($prefix, $minimumWidth, &$used) {
                if (preg_match('/^'.preg_quote($prefix, '/').'([0-9]{'.$minimumWidth.'})$/', (string) $code, $matches)) {
                    $sequence = (int) $matches[1];
                    if ($sequence >= 1 && $sequence <= self::MAX_SUBLEDGER_SEQUENCE) $used[$sequence] = true;
                }
            });
        for ($i = 1; $i <= self::MAX_SUBLEDGER_SEQUENCE; $i++) {
            $candidate = $prefix.str_pad((string) $i, $minimumWidth, '0', STR_PAD_LEFT);
            if (! isset($used[$i])) {
                return $candidate;
            }
        }

        throw new \DomainException('GL series for control '.$parentCode.' is full (500 of 500 codes used). No new subledger can be created.');
    }

    public function nextCodeForParent($businessId, $parentCode)
    {
        return $this->nextUnusedCode($businessId, $parentCode);
    }

    public function validateCodeForParent($businessId, $parentCode, $code, $exceptAccountId = null)
    {
        [$prefix, $width] = $this->seriesForParent($parentCode);
        if (! preg_match('/^'.preg_quote($prefix, '/').'([0-9]{'.$width.'})$/', (string) $code, $matches)
            || (int) $matches[1] < 1 || (int) $matches[1] > self::MAX_SUBLEDGER_SEQUENCE) {
            throw new \DomainException('GL code must be in the assigned 500-code prefix series '.$this->rangeForParent($parentCode).'.');
        }

        $duplicate = AccountingAccount::where('business_id', $businessId)->where('gl_code', (string) $code)
            ->when($exceptAccountId, function ($query) use ($exceptAccountId) { $query->where('id', '!=', $exceptAccountId); })->exists();
        if ($duplicate) throw new \DomainException('GL code '.$code.' is already assigned to another account.');
        return true;
    }

    public function seriesSchedule($businessId)
    {
        $schedule = [];
        $definitions = $this->seriesDefinitions();
        foreach (AccountingAccount::where('business_id', $businessId)->where('is_control_ledger', true)->get(['gl_code', 'name']) as $control) {
            $controlCode = (string) $control->gl_code;
            if (! isset($definitions[$controlCode])) $definitions[$controlCode] = [$controlCode, 3, $control->name.' subledgers'];
        }
        foreach ($definitions as $parentCode => $definition) {
            $parent = AccountingAccount::where('business_id', $businessId)->where('gl_code', (string) $parentCode)->first();
            if (! $parent) continue;
            [$prefix, $width, $label] = $definition;
            $start = $prefix.str_pad('1', $width, '0', STR_PAD_LEFT);
            $end = $prefix.str_pad((string) self::MAX_SUBLEDGER_SEQUENCE, $width, '0', STR_PAD_LEFT);
            $allCodes = AccountingAccount::where('business_id', $businessId)->where('gl_code', 'like', $prefix.'%')->pluck('gl_code');
            $occupied = [];
            foreach ($allCodes as $code) {
                if (preg_match('/^'.preg_quote($prefix, '/').'([0-9]{'.$width.'})$/', (string) $code, $matches)) {
                    $sequence = (int) $matches[1];
                    if ($sequence >= 1 && $sequence <= self::MAX_SUBLEDGER_SEQUENCE) $occupied[$sequence] = true;
                }
            }
            $next = null;
            for ($i = 1; $i <= self::MAX_SUBLEDGER_SEQUENCE; $i++) {
                if (! isset($occupied[$i])) { $next = $prefix.str_pad((string) $i, $width, '0', STR_PAD_LEFT); break; }
            }
            $used = count($occupied);
            $schedule[] = [
                'head' => $parent->account_primary_type, 'control_code' => (string) $parentCode,
                'control_name' => $parent->name, 'subledger_type' => $label, 'prefix' => $prefix,
                'range_start' => $start, 'range_end' => $end, 'capacity' => self::MAX_SUBLEDGER_SEQUENCE,
                'used' => $used, 'remaining' => self::MAX_SUBLEDGER_SEQUENCE - $used,
                'next_code' => $next, 'warning' => $used >= self::WARN_WHEN_USED,
                'full' => $used >= self::MAX_SUBLEDGER_SEQUENCE,
            ];
        }
        return $schedule;
    }

    public function seriesWarnings($businessId)
    {
        return array_values(array_filter($this->seriesSchedule($businessId), function ($series) {
            return $series['warning'] || $series['full'];
        }));
    }

    protected function seriesForParent($parentCode)
    {
        $parentCode = preg_replace('/\D/', '', (string) $parentCode);
        $definition = $this->seriesDefinitions()[$parentCode] ?? null;
        if ($definition) return [$definition[0], $definition[1]];
        if ($parentCode === '') throw new \DomainException('A numeric parent control code is required for subledger allocation.');
        return [$parentCode, 3];
    }

    protected function rangeForParent($parentCode)
    {
        [$prefix, $width] = $this->seriesForParent($parentCode);
        return $prefix.str_pad('1', $width, '0', STR_PAD_LEFT).'-'.$prefix.str_pad((string) self::MAX_SUBLEDGER_SEQUENCE, $width, '0', STR_PAD_LEFT);
    }

    protected function seriesDefinitions()
    {
        return [
            '1000' => ['10', 4, 'Cash and bank subledgers'],
            '1100' => ['11', 4, 'Customer receivable'],
            '1300' => ['13', 4, 'Inventory assets'],
            '1400' => ['14', 4, 'Supplier advances'],
            '1500' => ['15', 4, 'Fixed assets'],
            '1600' => ['16', 4, 'Intangible assets'],
            '1700' => ['17', 4, 'Investments'],
            '2000' => ['21', 4, 'Supplier payables'],
            '2113' => ['2113', 3, 'Shipping and carriage payable'],
            '2400' => ['24', 4, 'Other payables'],
            '2450' => ['245', 3, 'Expense payables'],
            '2500' => ['25', 4, 'Investor loans'],
            '2600' => ['26', 4, 'Accrued liabilities'],
            '2700' => ['27', 4, 'Customer advances'],
            '2800' => ['28', 4, 'Tax and short-term debt'],
            '2900' => ['29', 4, 'Long-term loans'],
            '3000' => ['30', 4, 'Contributed capital'],
            '3100' => ['31', 4, 'Retained earnings'],
            '3300' => ['33', 4, 'Reserves'],
            '4000' => ['40', 4, 'Sales and revenue'],
            '5110' => ['51', 4, 'Cost of goods sold'],
            '6110' => ['61', 4, 'Selling expenses'],
            '6210' => ['62', 4, 'Administrative expenses'],
            '7110' => ['71', 4, 'Financial income'],
            '7210' => ['72', 4, 'Disposal and foreign exchange gains'],
            '8110' => ['81', 4, 'Finance costs'],
        ];
    }

    protected function normalizeName($name)
    {
        $name = mb_strtolower(trim((string) $name));
        $name = preg_replace('/\blimited\b/u', 'ltd', $name);
        $name = preg_replace('/\bprivate\b/u', 'pvt', $name);
        $name = str_replace('&', ' and ', $name);
        return preg_replace('/[^\pL\pN]+/u', '', $name);
    }

}
