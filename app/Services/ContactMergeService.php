<?php

namespace App\Services;

use App\Contact;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Accounting\Entities\AccountingAccount;

class ContactMergeService
{
    public function findDuplicate($businessId, array $input, $ignoreId = null)
    {
        $name = trim((string) ($input['supplier_business_name'] ?? '')) ?: trim((string) ($input['name'] ?? ''));
        if ($name === '') return null;
        $types = $this->contactTypes($input['type'] ?? '');
        if (empty($types)) return null;
        $candidates = Contact::where('business_id', $businessId)->whereIn('type', array_values(array_unique(array_merge($types, ['both']))))
            ->when($ignoreId, function ($query) use ($ignoreId) { $query->where('id', '!=', $ignoreId); })->get();
        $normalized = $this->normalizeName($name);
        return $candidates->first(function ($contact) use ($normalized) {
            $candidateName = trim((string) $contact->supplier_business_name) ?: trim((string) $contact->name);
            return $this->normalizeName($candidateName) === $normalized;
        });
    }

    public function preview($businessId, $targetId, array $sourceIds)
    {
        $sourceIds = array_values(array_unique(array_map('intval', $sourceIds)));
        $sourceIds = array_values(array_filter($sourceIds, function ($id) use ($targetId) { return $id !== (int) $targetId; }));
        $contacts = Contact::withTrashed()->where('business_id', $businessId)
            ->whereIn('id', array_merge([(int) $targetId], $sourceIds))->get()->keyBy('id');
        if ($contacts->count() !== count($sourceIds) + 1) {
            throw ValidationException::withMessages(['source_ids' => 'Every contact must belong to the current business.']);
        }
        $target = $contacts->get((int) $targetId);
        $sources = collect($sourceIds)->map(function ($id) use ($contacts) { return $contacts->get($id); });
        $this->assertCompatible($target, $sources);

        $allIds = array_merge([(int) $targetId], $sourceIds);
        $transactions = DB::table('transactions')->where('business_id', $businessId)->whereIn('contact_id', $allIds)->get();
        $transactionIds = $transactions->pluck('id')->map('intval')->all();
        $paymentsQuery = DB::table('transaction_payments')->where('business_id', $businessId)
            ->where(function ($query) use ($transactionIds, $allIds) {
                $query->whereIn('payment_for', $allIds);
                if (! empty($transactionIds)) {
                    $query->orWhereIn('transaction_id', $transactionIds);
                }
            });
        $payments = $paymentsQuery->get();
        $paymentIds = $payments->pluck('id')->map('intval')->all();
        $financials = $this->financialTotals($transactions, $payments, $allIds, $contacts);
        $ledgerAccounts = $this->matchingLedgers($businessId, $target, $sources);
        $ledgerIds = $ledgerAccounts->pluck('id')->map('intval')->all();

        $journalQuery = DB::table('accounting_accounts_transactions')->where(function ($query) use ($transactionIds, $paymentIds, $ledgerIds) {
            $hasScope = false;
            if (! empty($transactionIds)) { $query->whereIn('transaction_id', $transactionIds); $hasScope = true; }
            if (! empty($paymentIds)) { $query->orWhereIn('transaction_payment_id', $paymentIds); $hasScope = true; }
            if (! empty($ledgerIds)) { $query->orWhereIn('accounting_account_id', $ledgerIds); $hasScope = true; }
            if (! $hasScope) $query->whereRaw('1 = 0');
        });
        $journalSummary = (clone $journalQuery)->selectRaw("COUNT(*) as line_count, COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE 0 END), 0) as debits, COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE 0 END), 0) as credits")->first();
        $ledgerBalances = [];
        foreach ($ledgerAccounts as $account) {
            $balance = DB::table('accounting_accounts_transactions')->where('accounting_account_id', $account->id)
                ->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) as balance")->value('balance');
            $ledgerBalances[] = ['id' => (int) $account->id, 'code' => $account->gl_code, 'name' => $account->name, 'balance' => (float) $balance];
        }

        $transactionTypes = $transactions->groupBy('type')->map(function ($items) {
            return ['count' => $items->count(), 'amount' => (float) $items->sum('final_total')];
        })->all();
        $deliveryCount = $this->linkedCount('sales_order_deliveries', $transactionIds, ['sales_order_id', 'invoice_id']);
        $mushakCount = $this->linkedCount('mushak_invoices', $transactionIds, ['transaction_id', 'sell_id']);
        $mediaCount = Schema::hasTable('media') ? DB::table('media')->where('business_id', $businessId)
            ->where('model_type', Contact::class)->whereIn('model_id', $allIds)->count() : 0;
        $notesCount = Schema::hasTable('document_and_notes') ? DB::table('document_and_notes')->where('business_id', $businessId)
            ->where('notable_type', Contact::class)->whereIn('notable_id', $allIds)->count() : 0;
        $contactPersonCount = Schema::hasTable('contact_persons') ? DB::table('contact_persons')->whereIn('contact_id', $allIds)->count() : 0;
        $directCounts = [
            'bookings' => $this->directCount('bookings', 'contact_id', $allIds),
            'agent_customer' => $this->directCount('agent_transactions', 'customer_id', $allIds),
            'agent_supplier' => $this->directCount('agent_transactions', 'supplier_id', $allIds),
            'user_contact_access' => $this->directCount('user_contact_access', 'contact_id', $allIds),
        ];

        return [
            'business_id' => (int) $businessId,
            'target' => $this->contactSummary($target, $financials['by_contact'][$target->id] ?? []),
            'sources' => $sources->map(function ($contact) use ($financials) { return $this->contactSummary($contact, $financials['by_contact'][$contact->id] ?? []); })->values()->all(),
            'contact_ids' => $allIds,
            'transactions_by_type' => $transactionTypes,
            'counts' => [
                'quotations' => $transactions->filter(function ($row) { return (bool) $row->is_quotation || $row->status === 'quotation'; })->count(),
                'sales_invoices' => $transactions->where('type', 'sell')->where('status', 'final')->where('is_quotation', 0)->count(),
                'sales_payments' => $payments->filter(function ($row) { return (int) $row->is_advance === 0 && (int) $row->is_return === 0; })->count(),
                'returns' => $transactions->whereIn('type', ['sell_return', 'purchase_return'])->count(),
                'deliveries' => $deliveryCount,
                'mushak' => $mushakCount,
                'documents' => $mediaCount,
                'notes' => $notesCount,
                'contact_persons' => $contactPersonCount,
                'advance_payments' => $payments->where('is_advance', 1)->count(),
                'opening_balance_transactions' => $transactions->where('type', 'opening_balance')->count(),
                'journal_lines' => (int) ($journalSummary->line_count ?? 0),
            ],
            'amounts' => [
                'quotation_total' => (float) $transactions->filter(function ($row) { return (bool) $row->is_quotation || $row->status === 'quotation'; })->sum('final_total'),
                'sales_invoice_total' => (float) $transactions->where('type', 'sell')->where('status', 'final')->where('is_quotation', 0)->sum('final_total'),
                'returns_total' => (float) $transactions->whereIn('type', ['sell_return','purchase_return'])->sum('final_total'),
                'sales_payments_total' => (float) $payments->where('is_advance', 0)->sum(function ($payment) {
                    $settled = (float) $payment->amount + (float) ($payment->vds_amount ?? 0) + (float) ($payment->ait_amount ?? 0);
                    return (int) $payment->is_return ? -$settled : $settled;
                }),
                'contact_due_total' => (float) collect($financials['by_contact'])->sum('contact_due'),
                'source_contact_due' => (float) collect($sources)->sum(function ($contact) use ($financials) { return (float) ($financials['by_contact'][$contact->id]['contact_due'] ?? 0); }),
                'opening_balance_total' => (float) $financials['opening_balance_total'],
                'opening_balance_paid' => (float) $financials['opening_balance_paid'],
                'opening_balance_net' => (float) $financials['opening_balance_total'] - (float) $financials['opening_balance_paid'],
                'advance_total' => (float) $financials['advance_total'],
                'payment_received_total' => (float) $financials['payment_received_total'],
                'vat_deducted_total' => (float) $payments->where('is_advance', 0)->sum('vds_amount'),
                'ait_deducted_total' => (float) $payments->where('is_advance', 0)->sum('ait_amount'),
                'journal_debits' => (float) ($journalSummary->debits ?? 0),
                'journal_credits' => (float) ($journalSummary->credits ?? 0),
                'ledger_balance_total' => (float) collect($ledgerBalances)->sum('balance'),
            ],
            'ledgers' => $ledgerBalances,
            'tax_values' => $this->taxValues($contacts),
        ];
    }

    public function merge($businessId, $targetId, array $sourceIds, $userId)
    {
        $sourceIds = array_values(array_filter(array_unique(array_map('intval', $sourceIds)), function ($id) use ($targetId) { return $id !== (int) $targetId; }));
        if (empty($sourceIds)) throw ValidationException::withMessages(['source_ids' => 'Choose at least one source contact.']);
        return DB::transaction(function () use ($businessId, $targetId, $sourceIds, $userId) {
            $before = $this->preview($businessId, $targetId, $sourceIds);
            $allIds = $before['contact_ids'];
            $target = Contact::where('business_id', $businessId)->lockForUpdate()->findOrFail($targetId);
            $sources = Contact::where('business_id', $businessId)->whereIn('id', $sourceIds)->lockForUpdate()->get();
            $mergedTypes = collect(array_merge([$target->type], $sources->pluck('type')->all()))
                ->flatMap(function ($type) { return $this->contactTypes($type); })->unique()->values();
            $transactionIds = DB::table('transactions')->where('business_id', $businessId)->whereIn('contact_id', $allIds)->pluck('id')->all();
            $paymentIds = DB::table('transaction_payments')->where('business_id', $businessId)
                ->where(function ($query) use ($transactionIds, $allIds) {
                    $query->whereIn('payment_for', $allIds);
                    if (! empty($transactionIds)) $query->orWhereIn('transaction_id', $transactionIds);
                })->pluck('id')->all();
            $ledgerAccounts = $this->matchingLedgers($businessId, $target, $sources);
            $ledgerTargets = [];
            foreach ($ledgerAccounts->groupBy('parent_account_id') as $parentId => $accounts) {
                $ledgerTargets[$parentId] = $accounts->sortByDesc(function ($account) {
                    return abs((float) DB::table('accounting_accounts_transactions')->where('accounting_account_id', $account->id)
                        ->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) as balance")->value('balance'));
                })->first();
            }
            $manifest = ['before' => $before, 'contacts' => [], 'ledger_snapshots' => $ledgerAccounts->map(function ($account) { return $account->getAttributes(); })->all(), 'moved_rows' => [], 'ledger_target_ids' => collect($ledgerTargets)->map(function ($account) { return (int) $account->id; })->all(), 'ledger_account_ids' => $ledgerAccounts->pluck('id')->map('intval')->all(), 'created_notes' => [], 'created_contact_persons' => [], 'created_access_rows' => []];
            foreach ($sources as $source) $manifest['contacts'][(int) $source->id] = $source->getAttributes();
            $manifest['contacts'][(int) $target->id] = $target->getAttributes();
            $audit = DB::table('contact_merge_audits')->insertGetId([
                'business_id' => $businessId, 'target_contact_id' => $targetId,
                'source_contact_ids' => json_encode(array_values(array_map('intval', $sourceIds))),
                'status' => 'running', 'payload' => json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR),
                'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
            ]);

            $targetDue = (float) $target->balance;
            foreach ($sources as $source) {
                $targetDue += (float) $source->balance;
                $profile = $this->profileSnapshot($source);
                $noteId = DB::table('document_and_notes')->insertGetId([
                    'business_id' => $businessId, 'notable_id' => $target->id, 'notable_type' => Contact::class,
                    'heading' => 'Merged contact details: '.$source->contact_id,
                    'description' => json_encode($profile, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR),
                    'is_private' => 0, 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
                ]);
                $manifest['created_notes'][] = $noteId;
                if (trim((string) $source->name) !== '' || trim((string) $source->mobile) !== '') {
                    $person = DB::table('contact_persons')->where('contact_id', $target->id)->where('name', $source->name)->where('mobile', $source->mobile)->first();
                    if (! $person) {
                        $personId = DB::table('contact_persons')->insertGetId([
                            'contact_id' => $target->id, 'name' => trim((string) $source->name) ?: (string) $source->supplier_business_name,
                            'mobile' => $source->mobile, 'sort_order' => 0, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                        $manifest['created_contact_persons'][] = $personId;
                    }
                }
                if (Schema::hasTable('contact_persons')) {
                    $personIds = DB::table('contact_persons')->where('contact_id', $source->id)->pluck('id')->all();
                    $manifest['moved_rows']['contact_persons'][$source->id] = $personIds;
                    DB::table('contact_persons')->whereIn('id', $personIds)->update(['contact_id' => $target->id]);
                }
                foreach ([['bookings','contact_id'], ['agent_transactions','customer_id'], ['agent_transactions','supplier_id']] as [$table, $column]) {
                    $this->moveRows($manifest, $table, $column, $source->id, $target->id);
                }
                $this->moveUserAccess($manifest, $source->id, $target->id);
                if (Schema::hasTable('media')) $this->moveRows($manifest, 'media', 'model_id', $source->id, $target->id, ['business_id' => $businessId, 'model_type' => Contact::class]);
                if (Schema::hasTable('document_and_notes')) $this->moveRows($manifest, 'document_and_notes', 'notable_id', $source->id, $target->id, ['business_id' => $businessId, 'notable_type' => Contact::class]);
                $this->moveRows($manifest, 'transactions', 'contact_id', $source->id, $target->id, ['business_id' => $businessId]);
                $this->moveRows($manifest, 'transaction_payments', 'payment_for', $source->id, $target->id, ['business_id' => $businessId]);
                $source->balance = 0;
                $source->contact_status = 'inactive';
                $source->deleted_at = now();
                $source->save();
            }
            $target->type = $mergedTypes->count() > 1 ? 'both' : $mergedTypes->first();
            $target->balance = $targetDue;
            if (trim((string) $target->supplier_business_name) === '') $target->supplier_business_name = trim((string) $target->name);
            $target->save();

            foreach ($ledgerAccounts->groupBy('parent_account_id') as $parentId => $accounts) {
                $targetLedger = $ledgerTargets[$parentId];
                $parentCode = AccountingAccount::where('business_id', $businessId)->where('id', $parentId)->value('gl_code');
                $ledgerIds = $accounts->pluck('id')->map('intval')->all();
                foreach ($ledgerIds as $ledgerId) {
                    if ($ledgerId === (int) $targetLedger->id) continue;
                    $manifest['moved_rows']['accounting_accounts_transactions'][$ledgerId] = DB::table('accounting_accounts_transactions')->where('accounting_account_id', $ledgerId)->pluck('id')->all();
                }
                DB::table('accounting_accounts_transactions')->whereIn('accounting_account_id', $ledgerIds)->update(['accounting_account_id' => $targetLedger->id]);
                DB::table('accounting_accounts_transactions')->where('subledger_type', 'customer_company')->whereIn('subledger_id', $ledgerIds)->update(['subledger_id' => $targetLedger->id]);
                DB::table('accounting_accounts_transactions')->whereIn('subledger_type', ['customer','supplier'])->whereIn('subledger_id', $sourceIds)->update(['subledger_id' => $target->id]);
                $duplicateLedgerIds = array_values(array_diff($ledgerIds, [(int) $targetLedger->id]));
                if (! empty($duplicateLedgerIds)) {
                    $remainingJournalLines = DB::table('accounting_accounts_transactions')->whereIn('accounting_account_id', $duplicateLedgerIds)->count();
                    if ($remainingJournalLines > 0) {
                        throw new \RuntimeException('Duplicate ledger cleanup stopped because journal lines remain on a source ledger.');
                    }
                    AccountingAccount::where('business_id', $businessId)->whereIn('id', $duplicateLedgerIds)->delete();
                }
                $targetLedger->name = trim((string) $target->supplier_business_name) ?: $target->name;
                if ((string) $parentCode === '1400') {
                    $targetLedger->source_type = 'supplier_advance';
                    $targetLedger->source_id = $target->id;
                } elseif ((string) $parentCode === '2000') {
                    $targetLedger->source_type = 'supplier';
                    $targetLedger->source_id = $target->id;
                } else {
                    $targetLedger->source_type = 'customer_company';
                    $targetLedger->source_id = $targetLedger->id;
                }
                $targetLedger->status = 'active';
                $targetLedger->save();
            }

            $after = $this->preview($businessId, $target->id, []);
            $this->assertPreserved($before, $after);
            $manifest['after'] = $after;
            $manifest['source_snapshots'] = array_map(function ($row) { return $this->profileSnapshot((object) $row); }, array_values(array_filter($manifest['contacts'], function ($row) use ($target) { return (int) $row['id'] !== (int) $target->id; })));
            DB::table('contact_merge_audits')->where('id', $audit)->update([
                'status' => 'completed', 'payload' => json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), 'updated_at' => now(),
            ]);
            return ['audit_id' => $audit, 'before' => $before, 'after' => $after, 'manifest' => $manifest];
        }, 3);
    }

    private function assertCompatible(Contact $target, $sources)
    {
        $targetTypes = $this->contactTypes($target->type);
        foreach ($sources as $source) {
            if (empty(array_intersect($targetTypes, $this->contactTypes($source->type)))) {
                throw ValidationException::withMessages(['source_ids' => 'Customer contacts can only merge with customers, and suppliers with suppliers.']);
            }
        }
    }

    private function assertPreserved(array $before, array $after)
    {
        foreach (['quotations','sales_invoices','sales_payments','returns','deliveries','mushak','advance_payments','opening_balance_transactions','journal_lines'] as $key) {
            if ((int) ($before['counts'][$key] ?? 0) !== (int) ($after['counts'][$key] ?? 0)) {
                throw new \RuntimeException('Contact merge invariant failed: '.$key.' count changed.');
            }
        }
        if ($before['transactions_by_type'] !== $after['transactions_by_type']) {
            throw new \RuntimeException('Contact merge invariant failed: transaction counts or totals changed.');
        }
        foreach (['quotation_total','sales_invoice_total','returns_total','sales_payments_total','contact_due_total','opening_balance_total','opening_balance_paid','advance_total','payment_received_total','vat_deducted_total','ait_deducted_total','journal_debits','journal_credits','ledger_balance_total'] as $key) {
            if (abs((float) ($before['amounts'][$key] ?? 0) - (float) ($after['amounts'][$key] ?? 0)) > 0.0001) {
                throw new \RuntimeException('Contact merge invariant failed: '.$key.' changed.');
            }
        }
    }

    private function contactTypes($type)
    {
        return array_values(array_intersect(['customer','supplier'], preg_split('/[^a-z]+/i', strtolower((string) $type))));
    }

    private function contactSummary(Contact $contact, array $financial = [])
    {
        return [
            'id' => (int) $contact->id, 'contact_code' => $contact->contact_id, 'name' => $contact->name,
            'company' => $contact->supplier_business_name, 'type' => $contact->type, 'status' => $contact->contact_status,
            'address' => implode(', ', array_filter([$contact->address_line_1, $contact->address_line_2, $contact->city, $contact->state, $contact->zip_code])),
            'email' => $contact->email, 'mobile' => $contact->mobile, 'tax_number' => $contact->tax_number,
            'balance' => (float) $contact->balance, 'contact_due' => (float) ($financial['contact_due'] ?? 0),
            'opening_balance_net' => (float) ($financial['opening_balance_net'] ?? 0), 'deleted_at' => $contact->deleted_at,
        ];
    }

    private function financialTotals($transactions, $payments, array $contactIds, $contacts)
    {
        $paymentsByTransaction = $payments->where('transaction_id', '>', 0)->groupBy('transaction_id');
        $byContact = [];
        $totals = ['opening_balance_total' => 0.0, 'opening_balance_paid' => 0.0, 'advance_total' => 0.0, 'payment_received_total' => 0.0];
        foreach ($contactIds as $contactId) {
            $contactRows = $transactions->where('contact_id', $contactId);
            $salesTotal = (float) $contactRows->where('type', 'sell')->where('status', 'final')->where('is_quotation', 0)->sum('final_total');
            $purchaseTotal = (float) $contactRows->where('type', 'purchase')->where('status', 'received')->sum('final_total');
            $openingTotal = (float) $contactRows->where('type', 'opening_balance')->sum('final_total');
            $ledgerDiscount = (float) $contactRows->where('type', 'ledger_discount')->sum('final_total');
            $salesPaid = 0.0; $purchasePaid = 0.0; $openingPaid = 0.0;
            foreach ($contactRows as $transaction) {
                $txnPayments = $paymentsByTransaction->get($transaction->id, collect());
                $net = (float) $txnPayments->sum(function ($payment) {
                    $value = (float) $payment->amount + (float) ($payment->vds_amount ?? 0) + (float) ($payment->ait_amount ?? 0);
                    return (int) $payment->is_return ? -$value : $value;
                });
                if ($transaction->type === 'sell' && $transaction->status === 'final' && ! (bool) $transaction->is_quotation) $salesPaid += $net;
                if ($transaction->type === 'purchase' && $transaction->status === 'received') $purchasePaid += $net;
                if ($transaction->type === 'opening_balance') $openingPaid += $net;
            }
            $advanceNet = (float) $payments->where('payment_for', $contactId)->where('is_advance', 1)->where('is_return', 0)->sum('amount')
                - (float) $payments->where('payment_for', $contactId)->where('is_advance', 1)->where('is_return', 1)->sum('amount');
            $contact = $contacts->get($contactId);
            $due = $contact && in_array('supplier', $this->contactTypes($contact->type), true)
                ? $purchaseTotal - $purchasePaid - $ledgerDiscount
                : $salesTotal - $salesPaid - $ledgerDiscount;
            $byContact[$contactId] = ['contact_due' => $due, 'opening_balance_net' => $openingTotal - $openingPaid];
            $totals['opening_balance_total'] += $openingTotal;
            $totals['opening_balance_paid'] += $openingPaid;
            $totals['advance_total'] += $advanceNet;
        }
        $totals['payment_received_total'] = (float) $payments->where('is_advance', 0)->where('is_return', 0)->sum('amount');
        return ['by_contact' => $byContact] + $totals;
    }

    private function taxValues($contacts)
    {
        $values = [];
        foreach ($contacts as $contact) {
            foreach (array_merge(['tax_number' => $contact->tax_number], array_combine(
                array_map(function ($i) { return 'custom_field'.$i; }, range(1, 10)),
                array_map(function ($i) use ($contact) { return $contact->{'custom_field'.$i} ?? null; }, range(1, 10))
            )) as $field => $value) {
                $value = trim((string) $value);
                if ($value !== '') $values[$field][$value] = true;
            }
        }
        return array_map(function ($fieldValues) { return array_keys($fieldValues); }, $values);
    }

    private function profileSnapshot($contact)
    {
        $row = (array) $contact;
        return array_intersect_key($row, array_flip(['id','contact_id','name','supplier_business_name','email','mobile','alternate_number','tax_number','address_line_1','address_line_2','city','state','country','zip_code','custom_field1','custom_field2','custom_field3','custom_field4','custom_field5','custom_field6','custom_field7','custom_field8','custom_field9','custom_field10']));
    }

    private function matchingLedgers($businessId, Contact $target, $sources)
    {
        $types = collect(array_merge([$target->type], collect($sources)->pluck('type')->all()))
            ->flatMap(function ($type) { return $this->contactTypes($type); })->unique();
        $parentCodes = [];
        if ($types->contains('customer')) $parentCodes[] = '1100';
        if ($types->contains('supplier')) $parentCodes = array_merge($parentCodes, ['2000', '1400']);
        $parent = AccountingAccount::where('business_id', $businessId)->whereIn('gl_code', $parentCodes)->get();
        $contactIds = collect($sources)->pluck('id')->push($target->id)->map('intval')->all();
        $names = collect($sources)->push($target)->map(function ($contact) { return $this->normalizeName($contact->supplier_business_name ?: $contact->name); })->filter()->unique()->all();
        $mergeAllMaricoBranches = collect($names)->contains(function ($name) { return strpos($name, 'maricobangladesh') === 0; });
        return AccountingAccount::where('business_id', $businessId)->whereIn('parent_account_id', $parent->pluck('id'))
            ->where('is_control_ledger', false)->where('status', 'active')->get()->filter(function ($account) use ($contactIds, $names, $mergeAllMaricoBranches) {
                $normalizedAccountName = $this->normalizeName($account->name);
                return (in_array($account->source_type, ['customer','supplier','customer_company','supplier_advance'], true) && in_array((int) $account->source_id, $contactIds, true))
                    || in_array($normalizedAccountName, $names, true)
                    || ($mergeAllMaricoBranches && strpos($normalizedAccountName, 'maricobangladesh') === 0);
            })->values();
    }

    private function normalizeName($name)
    {
        $name = mb_strtolower(trim((string) $name));
        $name = preg_replace('/\blimited\b/u', 'ltd', $name);
        return preg_replace('/[^\pL\pN]+/u', '', $name);
    }

    private function linkedCount($table, array $transactionIds, array $columns)
    {
        if (! Schema::hasTable($table) || empty($transactionIds)) return 0;
        $available = array_filter($columns, function ($column) use ($table) { return Schema::hasColumn($table, $column); });
        if (empty($available)) return 0;
        return DB::table($table)->where(function ($query) use ($transactionIds, $available) {
            foreach ($available as $index => $column) {
                if ($index === 0) $query->whereIn($column, $transactionIds);
                else $query->orWhereIn($column, $transactionIds);
            }
        })->count();
    }

    private function directCount($table, $column, array $ids)
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, $column) ? DB::table($table)->whereIn($column, $ids)->count() : 0;
    }

    private function moveRows(array &$manifest, $table, $column, $sourceId, $targetId, array $additional = [])
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) return;
        $query = DB::table($table)->where($column, $sourceId);
        foreach ($additional as $field => $value) $query->where($field, $value);
        $ids = (clone $query)->pluck('id')->all();
        if (empty($ids)) return;
        $manifest['moved_rows'][$table][$sourceId] = array_values(array_unique(array_merge($manifest['moved_rows'][$table][$sourceId] ?? [], $ids)));
        $query->update([$column => $targetId]);
    }

    private function moveUserAccess(array &$manifest, $sourceId, $targetId)
    {
        if (! Schema::hasTable('user_contact_access')) return;
        $rows = DB::table('user_contact_access')->where('contact_id', $sourceId)->get();
        foreach ($rows as $row) {
            $existing = DB::table('user_contact_access')->where('user_id', $row->user_id)->where('contact_id', $targetId)->first();
            if ($existing) {
                DB::table('user_contact_access')->where('id', $row->id)->delete();
                $manifest['moved_rows']['user_contact_access_deleted'][$sourceId][] = (array) $row;
            } else {
                DB::table('user_contact_access')->where('id', $row->id)->update(['contact_id' => $targetId]);
                $manifest['moved_rows']['user_contact_access'][$sourceId][] = (int) $row->id;
            }
        }
    }
}
