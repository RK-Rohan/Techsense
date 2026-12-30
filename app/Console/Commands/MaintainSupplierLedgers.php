<?php

namespace App\Console\Commands;

use App\Contact;
use App\Services\ContactMergeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Utils\AccountingLedgerResolver;

class MaintainSupplierLedgers extends Command
{
    protected $signature = 'accounting:supplier-ledgers {--business=1} {--apply : Apply the supplier-only plan} {--plan-hash= : SHA-256 from the reviewed preview}';
    protected $description = 'Preview or apply idempotent supplier ledger creation and duplicate handling.';

    private $aliases = [
        'xierke trading' => 'Xierke Trading Co., Ltd',
        'metler toledo' => 'Mettler Toledo',
        'mettler toledo load cell' => 'Mettler Toledo',
        'acrel + cazozzi' => 'ACREL',
        'belimo + danfoss' => 'Belimo',
        'festo+airtac+p+f' => 'Festo',
        'freya+katherine+others' => 'Freya',
        'e+l invt veichi frecon 汇川' => 'E+L',
        'ifm + omron + e+h' => 'IFM',
        'kriwan/degreec/e+e/vaisala' => 'KRIWAN',
        'lingyun electronics (autonics) + tbl' => 'Lingyun Electronics (Autonics)',
        'microsonic + bitzer' => 'Microsonic',
        'printer + cartridge' => 'Printer',
        'radix + bapi' => 'RADIX',
        'sesame+luson+alibaba' => 'SESAME',
        'valve + sensor + fan' => 'Valve',
        'xinxian+tbl' => 'XINXIAN',
        'yaskawa inverter+tbl' => 'Yaskawa Inverter',
    ];

    private $generic = ['stock item', 'suppliers', 'techsense bangladesh ltd'];

    public function handle()
    {
        $businessId = (int) $this->option('business');
        $parent = AccountingAccount::where('business_id', $businessId)->where('gl_code', '2000')->where('is_control_ledger', true)->first();
        if (! $parent) {
            $this->error('Trade & Other Payables (2000) is missing.');
            return 1;
        }

        $plan = $this->plan($businessId, $parent);
        $planHash = hash('sha256', json_encode($plan, JSON_UNESCAPED_UNICODE));
        if (! $this->option('apply')) {
            $plan['plan_hash'] = $planHash;
            $this->line(json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            return 0;
        }

        if (! $this->option('plan-hash') || ! hash_equals($planHash, (string) $this->option('plan-hash'))) {
            $this->error('Apply stopped because the preview hash is missing or stale. Run preview again and pass its plan_hash.');
            return 1;
        }

        if ($plan['code_collisions']) {
            $this->error('A supplier-series code collision exists. Nothing was changed.');
            $this->line(json_encode($plan['code_collisions'], JSON_PRETTY_PRINT));
            return 1;
        }

        $before = null;
        $beforeCodes = AccountingAccount::where('business_id', $businessId)->where('parent_account_id', $parent->id)->pluck('id')->map('intval')->all();
        $merged = [];
        $created = [];
        $handledContactIds = [];
        $after = null;

        DB::transaction(function () use ($businessId, $parent, $planHash, &$plan, &$before, &$after, &$merged, &$created, &$handledContactIds, $beforeCodes) {
            AccountingAccount::where('business_id',$businessId)->lockForUpdate()->findOrFail($parent->id);
            $freshPlan = $this->plan($businessId, $parent);
            if (! hash_equals($planHash, hash('sha256', json_encode($freshPlan, JSON_UNESCAPED_UNICODE)))) {
                throw new \RuntimeException('The supplier preview changed before apply. No changes were kept; rerun the preview.');
            }
            $plan = $freshPlan;
            $before = $this->invariants($businessId);
            $mergeService = app(ContactMergeService::class);
            foreach ($plan['contact_merges'] as $group) {
                $result = $mergeService->merge($businessId, $group['target_contact_id'], $group['source_contact_ids'], 1);
                $repointedByContact = [];
                foreach ($group['source_contact_ids'] as $sourceContactId) {
                    $repointedByContact[$sourceContactId] = [
                        'transaction_rows' => count($result['manifest']['moved_rows']['transactions'][$sourceContactId] ?? []),
                        'payment_rows' => count($result['manifest']['moved_rows']['transaction_payments'][$sourceContactId] ?? []),
                        'journal_lines' => 0,
                    ];
                    foreach (($result['manifest']['moved_rows']['accounting_accounts_transactions'] ?? []) as $ledgerId => $lineIds) {
                        $ledgerSnapshot = collect($result['manifest']['ledger_snapshots'] ?? [])->first(function ($row) use ($ledgerId) { return (int)($row['id'] ?? 0) === (int)$ledgerId; });
                        if ($ledgerSnapshot && (int)($ledgerSnapshot['source_id'] ?? 0) === (int)$sourceContactId) {
                            $repointedByContact[$sourceContactId]['journal_lines'] += count($lineIds);
                        }
                    }
                }
                $merged[] = [
                    'old_names' => $group['old_names'], 'final_name' => $group['final_name'],
                    'target_contact_id' => $group['target_contact_id'],
                    'transaction_rows_repointed' => array_sum(array_map('count', $result['manifest']['moved_rows']['transactions'] ?? [])),
                    'payment_rows_repointed' => array_sum(array_map('count', $result['manifest']['moved_rows']['transaction_payments'] ?? [])),
                    'journal_lines_repointed' => array_sum(array_map('count', $result['manifest']['moved_rows']['accounting_accounts_transactions'] ?? [])),
                    'repointed_by_contact' => $repointedByContact,
                    'ledger_code' => $this->ledgerCode($businessId, $parent->id, $group['final_name']),
                ];
                $handledContactIds = array_merge($handledContactIds, $group['source_contact_ids'], [$group['target_contact_id']]);
            }

            foreach ($plan['rename_contacts'] as $rename) {
                $contact = Contact::where('business_id', $businessId)->find($rename['contact_id']);
                if (! $contact) continue;
                if (trim((string) $contact->supplier_business_name) !== '') $contact->supplier_business_name = $rename['final_name'];
                else $contact->name = $rename['final_name'];
                $contact->save();
                $handledContactIds[] = (int) $contact->id;
            }

            $resolver = app(AccountingLedgerResolver::class);
            foreach ($plan['final_suppliers'] as $supplier) {
                $contact = Contact::where('business_id', $businessId)->whereIn('type', ['supplier', 'both'])
                    ->where(function ($query) use ($supplier) {
                        $query->where('supplier_business_name', $supplier['final_name'])->orWhere(function ($q) use ($supplier) {
                            $q->where(function ($n) { $n->whereNull('supplier_business_name')->orWhere('supplier_business_name', ''); })
                                ->where('name', $supplier['final_name']);
                        });
                    })->orderBy('id')->first();
                if (! $contact && ! empty($supplier['contact_ids'])) {
                    $contact = Contact::where('business_id', $businessId)->whereIn('id', $supplier['contact_ids'])->orderBy('id')->first();
                }
                if (! $contact) throw new \RuntimeException('No active supplier contact remains for '.$supplier['final_name'].'.');
                $existing = $this->ledger($businessId, $parent->id, $supplier['final_name']);
                $account = $resolver->supplier($businessId, $contact->id);
                if (! $existing && ! in_array((int) $account->id, $beforeCodes, true)) {
                    $created[] = ['name' => $account->name, 'code' => $account->gl_code];
                }
            }
            foreach ($merged as &$merge) $merge['ledger_code'] = $this->ledgerCode($businessId, $parent->id, $merge['final_name']);
            unset($merge);
            $after = $this->invariants($businessId);
            foreach (['trial_balance_debits','trial_balance_credits','purchase_total','purchase_payment_total','purchase_transactions','purchase_payment_records','journal_lines'] as $key) {
                if (abs((float) $before[$key] - (float) $after[$key]) > 0.0001) throw new \RuntimeException('Post-apply invariant failed for '.$key.'.');
            }
        }, 3);

        $final = $this->plan($businessId, $parent);
        $handledNames = [];
        foreach ($plan['duplicates_and_mixed'] as $record) {
            $merge = collect($merged)->first(function ($item) use ($record) { return $item['final_name'] === $record['final_name']; });
            $contactRepoint = $merge['repointed_by_contact'][$record['contact_id']] ?? [];
            $handledNames[] = [
                'kind'=>$record['class'],'old_name'=>$record['source_name'],'final_name'=>$record['final_name'],
                'ledger_code'=>$this->ledgerCode($businessId,$parent->id,$record['final_name']),
                'purchase_count'=>$record['purchase_count'],'purchase_amount'=>$record['purchase_amount'],
                'transaction_rows_repointed'=>$contactRepoint['transaction_rows'] ?? 0,
                'payment_rows_repointed'=>$contactRepoint['payment_rows'] ?? 0,
                'journal_lines_repointed'=>$contactRepoint['journal_lines'] ?? 0,
            ];
        }
        $this->line(json_encode([
            'plan_hash'=>$planHash,'preview' => $plan, 'created' => $created, 'merged' => $merged, 'handled_names'=>$handledNames,
            'after' => $after, 'final_missing_names' => $final['missing_count'],
            'final_missing_except_generic' => $final['missing_non_generic_count'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        return $final['missing_non_generic_count'] === 0 ? 0 : 1;
    }

    private function plan($businessId, AccountingAccount $parent)
    {
        $rows = DB::table('transactions as t')->join('contacts as c', function ($join) {
                $join->on('c.id', '=', 't.contact_id')->on('c.business_id', '=', 't.business_id');
            })->where('t.business_id', $businessId)->whereNull('c.deleted_at')
            ->whereIn('c.type', ['supplier', 'both'])
            ->where(function ($query) {
                $query->where(function ($q) { $q->where('t.type', 'purchase')->where('t.status', 'received'); })
                    ->orWhere(function ($q) { $q->where('t.type', 'purchase_order')->whereIn('t.status', ['ordered', 'partial', 'received']); });
            })->groupBy('c.id', 'c.name', 'c.supplier_business_name')
            ->selectRaw("c.id, TRIM(CASE WHEN COALESCE(c.supplier_business_name,'')='' THEN c.name ELSE c.supplier_business_name END) as source_name, COUNT(DISTINCT t.id) as purchase_count, COALESCE(SUM(t.final_total),0) as purchase_amount")
            ->orderBy('source_name')->get();
        $accounts = AccountingAccount::where('business_id', $businessId)->where('parent_account_id', $parent->id)->where('is_control_ledger', false)->get();
        $contactNames = Contact::where('business_id', $businessId)->whereIn('type', ['supplier','both'])->get();
        $records = [];
        foreach ($rows as $row) {
            $source = trim((string) $row->source_name);
            if ($source === '' || $this->accountByName($accounts, $source)) continue;
            $final = $this->finalName($source);
            $class = in_array($this->key($source), $this->generic, true) ? 'generic' : (isset($this->aliases[$this->key($source)]) ? (in_array($this->key($source), ['xierke trading','metler toledo','mettler toledo load cell'], true) ? 'duplicate' : 'mixed') : 'normal');
            $records[] = ['contact_id'=>(int)$row->id,'source_name'=>$source,'final_name'=>$final,'class'=>$class,'purchase_count'=>(int)$row->purchase_count,'purchase_amount'=>(float)$row->purchase_amount];
        }

        $finalGroups = [];
        foreach ($records as $record) {
            if (in_array($record['class'], ['generic'], true)) continue;
            $key = $this->accountKey($record['final_name']);
            $finalGroups[$key] = $finalGroups[$key] ?? ['final_name'=>$record['final_name'],'contact_ids'=>[],'records'=>[]];
            $finalGroups[$key]['contact_ids'][] = $record['contact_id'];
            $finalGroups[$key]['records'][] = $record;
        }
        $finalSuppliers = array_values($finalGroups);
        usort($finalSuppliers, function ($a, $b) {
            if (strcasecmp($a['final_name'], 'SAGTAR UPS') === 0) return -1;
            if (strcasecmp($b['final_name'], 'SAGTAR UPS') === 0) return 1;
            return strcasecmp($a['final_name'], $b['final_name']);
        });
        $contactMerges = [];
        $renameContacts = [];
        foreach ($finalSuppliers as $supplier) {
            $targetContacts = $contactNames->filter(function ($contact) use ($supplier) {
                return $this->accountKey(trim((string) ($contact->supplier_business_name ?: $contact->name))) === $this->accountKey($supplier['final_name']);
            })->values();
            $sources = array_values(array_diff($supplier['contact_ids'], $targetContacts->pluck('id')->map('intval')->all()));
            if ($targetContacts->count() === 1 && ! empty($sources)) {
                $sourceRecords = array_filter($supplier['records'], function ($record) use ($sources) { return in_array($record['contact_id'], $sources, true); });
                $contactMerges[] = ['final_name'=>$supplier['final_name'],'target_contact_id'=>(int)$targetContacts->first()->id,'source_contact_ids'=>$sources,'old_names'=>array_values(array_unique(array_map(function ($r) { return $r['source_name']; }, $sourceRecords)))];
            } else {
                foreach ($supplier['records'] as $record) {
                    if ($record['source_name'] !== $supplier['final_name'] && ! in_array($record['contact_id'], $targetContacts->pluck('id')->map('intval')->all(), true)) {
                        $renameContacts[$record['contact_id']] = ['contact_id'=>$record['contact_id'],'old_name'=>$record['source_name'],'final_name'=>$supplier['final_name']];
                    }
                }
            }
        }

        $mergePreviews = [];
        foreach ($contactMerges as $group) {
            $preview = app(ContactMergeService::class)->preview($businessId, $group['target_contact_id'], $group['source_contact_ids']);
            $mergePreviews[] = [
                'final_name'=>$group['final_name'],'target_contact_id'=>$group['target_contact_id'],'source_contact_ids'=>$group['source_contact_ids'],
                'transactions_by_type'=>$preview['transactions_by_type'],
                'journal_line_count'=>$preview['counts']['journal_lines'],
                'journal_debits'=>$preview['amounts']['journal_debits'],'journal_credits'=>$preview['amounts']['journal_credits'],
                'purchase_payments_total'=>$preview['amounts']['sales_payments_total'],
            ];
        }

        $series = AccountingAccount::where('business_id', $businessId)->get(['gl_code'])->filter(function ($account) { return preg_match('/^210[0-9]{3}$/', (string) $account->gl_code); })->sortByDesc(function ($account) { return (int)$account->gl_code; })->first();
        $sagtarAccounts = AccountingAccount::where('business_id',$businessId)->get()->filter(function($account){return $this->accountKey($account->name)===$this->accountKey('SAGTAR UPS');})->values();
        $codeCollisions = [];
        foreach ($sagtarAccounts as $account) {
            if ((int)$account->parent_account_id !== (int)$parent->id) $codeCollisions[] = ['ledger'=>$account->name,'code'=>$account->gl_code,'reason'=>'SAGTAR UPS exists outside Trade & Other Payables'];
        }
        $next = $series ? ((int)$series->gl_code + 1) : 210001;
        $newNames = [];
        foreach ($finalSuppliers as $supplier) {
            if (! $this->ledger($businessId, $parent->id, $supplier['final_name'])) $newNames[$this->accountKey($supplier['final_name'])] = $supplier['final_name'];
        }
        $newLedgerNames = array_values($newNames);
        usort($newLedgerNames, function ($a, $b) {
            if (strcasecmp($a, 'SAGTAR UPS') === 0) return -1;
            if (strcasecmp($b, 'SAGTAR UPS') === 0) return 1;
            return strcasecmp($a, $b);
        });
        $nextCodes = [];
        foreach ($newLedgerNames as $name) {
            while (AccountingAccount::where('business_id',$businessId)->where('gl_code',(string)$next)->exists()) $next++;
            $nextCodes[] = ['name'=>$name,'code'=>(string)$next];
            $next++;
        }
        $sagtarAccounts = $sagtarAccounts->map(function($account){return ['id'=>(int)$account->id,'name'=>$account->name,'code'=>$account->gl_code,'parent_id'=>$account->parent_account_id,'status'=>$account->status];})->values();
        return [
            'business_id'=>$businessId,'parent'=>$parent->name,'scan_all_dates'=>true,
            'last_used_supplier_code'=>$series ? $series->gl_code : null,
            'plan_hash'=>null,
            'missing_count'=>count($records),'missing_non_generic_count'=>count(array_filter($records,function($r){return $r['class']!=='generic';})),
            'blank_supplier_names'=>DB::table('transactions as t')->join('contacts as c','c.id','=','t.contact_id')->where('t.business_id',$businessId)->whereNull('c.deleted_at')->whereIn('c.type',['supplier','both'])->whereRaw("TRIM(CASE WHEN COALESCE(c.supplier_business_name,'')='' THEN c.name ELSE c.supplier_business_name END) = ''")->where(function($q){$q->where(function($x){$x->where('t.type','purchase')->where('t.status','received');})->orWhere(function($x){$x->where('t.type','purchase_order')->whereIn('t.status',['ordered','partial','received']);});})->distinct('t.id')->count('t.id'),
            'generic_exclusions'=>array_values(array_filter($records,function($r){return $r['class']==='generic';})),
            'new_ledger_count'=>count($newLedgerNames),'new_ledgers'=>$nextCodes,
            'duplicate_count'=>count(array_filter($records,function($r){return $r['class']==='duplicate';})),
            'mixed_count'=>count(array_filter($records,function($r){return $r['class']==='mixed';})),
            'sagtar_existing_accounts'=>$sagtarAccounts,
            'baseline_invariants'=>$this->invariants($businessId),
            'duplicates_and_mixed'=>array_values(array_filter($records,function($r){return in_array($r['class'],['duplicate','mixed'],true);})),
            'contact_merges'=>$contactMerges,'rename_contacts'=>array_values($renameContacts),
            'contact_merge_previews'=>$mergePreviews,
            'final_suppliers'=>$finalSuppliers,'code_collisions'=>$codeCollisions,
        ];
    }

    private function invariants($businessId)
    {
        $trial = DB::table('accounting_accounts_transactions as at')->join('accounting_accounts as a','a.id','=','at.accounting_account_id')->where('a.business_id',$businessId)
            ->selectRaw("COUNT(*) as journal_lines, COALESCE(SUM(CASE WHEN at.type='debit' THEN at.amount ELSE 0 END),0) as trial_balance_debits, COALESCE(SUM(CASE WHEN at.type='credit' THEN at.amount ELSE 0 END),0) as trial_balance_credits")->first();
        $purchase = DB::table('transactions')->where('business_id',$businessId)->where(function($q){$q->where(function($x){$x->where('type','purchase')->where('status','received');})->orWhere(function($x){$x->where('type','purchase_order')->whereIn('status',['ordered','partial','received']);});})->selectRaw('COUNT(*) as purchase_transactions, COALESCE(SUM(final_total),0) as purchase_total')->first();
        $payments = DB::table('transaction_payments as p')->join('transactions as t','t.id','=','p.transaction_id')->where('p.business_id',$businessId)->where('t.type','purchase')->selectRaw('COUNT(*) as purchase_payment_records, COALESCE(SUM(p.amount),0) as purchase_payment_total')->first();
        return array_merge((array)$trial,(array)$purchase,(array)$payments);
    }

    private function finalName($name) { return $this->aliases[$this->key($name)] ?? $name; }
    private function key($name) { return mb_strtolower(trim(preg_replace('/\s+/u',' ',(string)$name))); }
    private function accountKey($name)
    {
        $name = mb_strtolower(trim((string)$name));
        $name = preg_replace('/\blimited\b/u','ltd',$name);
        $name = preg_replace('/\bprivate\b/u','pvt',$name);
        $name = str_replace('&',' and ',$name);
        return preg_replace('/[^\pL\pN]+/u','',$name);
    }
    private function accountByName($accounts, $name)
    {
        return $accounts->first(function($account) use ($name) { return $this->accountKey($account->name) === $this->accountKey($name); });
    }
    private function ledger($businessId, $parentId, $name)
    {
        return AccountingAccount::where('business_id',$businessId)->where('parent_account_id',$parentId)->where('is_control_ledger',false)->get()->first(function($account) use ($name) { return $this->accountKey($account->name) === $this->accountKey($name); });
    }
    private function ledgerCode($businessId,$parentId,$name) { $account=$this->ledger($businessId,$parentId,$name); return $account ? $account->gl_code : null; }
}
