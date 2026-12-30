<?php

namespace App\Console\Commands;

use App\ExpenseCategory;
use App\Transaction;
use App\TransactionPayment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Utils\AccountingLedgerResolver;
use Modules\Accounting\Utils\OperationalPostingService;

class MapExpenseJournals extends Command
{
    protected $signature = 'accounting:expense-mapping {--business=1} {--start=2025-07-01} {--end=2026-06-30} {--apply : Apply the reviewed plan} {--plan-hash= : SHA-256 from preview}';
    protected $description = 'Preview or idempotently post mapped expense and payment journals.';

    private $excluded = [
        'EP2026/0314','EP2026/0315','EP2026/0316','EP2026/0317','EP2026/0318','EP2026/0319','EP2026/0320','EP2026/0321','EP2026/0322',
        'EP2026/0330','EP2026/0331','EP2026/0332','EP2026/0333','EP2026/0335','EP2026/0336','EP2026/0337','EP2026/0338','EP2026/0342',
        'EP2026/0351','EP2026/0361','EP2026/0372','EP2026/0382','EP2026/0391','EP2026/0407',
    ];

    private $rules = [
        'salary expense' => ['6220','Salary and Allowances','2116','Salary Payable'],
        'office rent' => ['6217','Rental Expense','2117','Office Rent Payable'],
        'electricity bill' => ['6219','Utility Expense','2118','Electricity Bill Payable'],
        'internet' => ['6233','Telephone, Mobile & Internet Bill','2119','Internet Bill Payable'],
        'ta da' => ['@6210','TA DA Travelling Allowance and Daily Allowance','@TA DA Payable','TA DA Payable'],
        'eid bonus' => ['6222','Festival & Performance Bonus','@Eid Bonus Payable','Eid Bonus Payable'],
        'incentive' => ['6222','Festival & Performance Bonus','@Incentive Payable','Incentive Payable'],
        'office supplies expenses' => ['6237','Printing and Stationery','@Office Supplies Payable','Office Supplies Payable'],
        'profit share' => ['8116','Investor Profit Sharing','@Profit Share Payable','Profit Share Payable'],
        'publicity and promotion' => ['6111','Advertising & Digital Marketing','@Publicity and Promotion Payable','Publicity and Promotion Payable'],
        'tax renew' => ['6250','Trade License & Govt. Registration Renewals','@TAX Renew Payable','TAX Renew Payable'],
        'company joint stock' => ['6250','Trade License & Govt. Registration Renewals','@Company Joint Stock Payable','Company Joint Stock Payable'],
        'repair and maintenance expenses' => ['6246','Repair & Maintenance Expenses','@Repair & Maintenance Payable','Repair & Maintenance Payable'],
        'product repair' => ['6246','Repair & Maintenance Expenses','@Product Repair Payable','Product Repair Payable'],
        'product delivery' => ['5005','Direct Delivery Expenses','@Product Delivery Payable','Product Delivery Payable'],
        'canton fair' => ['6242','Domestic & Foreign Traveling','@Canton Fair Payable','Canton Fair Payable'],
        'md / director / cta' => ['6254',"Directors' Remuneration & Board Meeting Fees",'@MD Director CTA Payable','MD Director CTA Payable'],
        'gmail' => ['6236','Software & Cloud Subscriptions','@Gmail Software Payable','Gmail Software Payable'],
        'office cost' => ['@6210','Administrative Expenses','@Office Cost Payable','Office Cost Payable'],
        'administrative expenses' => ['@6210','Administrative Expenses','@Administrative Expenses Payable','Administrative Expenses Payable'],
        'laptop' => ['1504','Laptop / Computer Equipment','@Laptop Asset Payable','Laptop Asset Payable'],
    ];

    public function handle()
    {
        $businessId = (int) $this->option('business');
        try {
            $plan = $this->buildPlan($businessId);
        } catch (\Throwable $e) {
            $this->error('Preview stopped: '.$e->getMessage());
            return 1;
        }
        $hash = hash('sha256', json_encode($plan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (! $this->option('apply')) {
            $plan['plan_hash'] = $hash;
            $this->line(json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return 0;
        }
        if (! $this->option('plan-hash') || ! hash_equals($hash, (string) $this->option('plan-hash'))) {
            $this->error('Apply stopped: plan hash is missing or stale. Nothing changed.');
            return 1;
        }
        if ($plan['errors']) {
            $this->error('Apply stopped: preview contains errors. Nothing changed.');
            return 1;
        }

        $result = ['created_ledgers'=>[], 'new_expense_journals'=>0, 'corrected_expense_journals'=>0, 'new_payment_journals'=>0, 'already_mapped_expenses'=>0, 'already_mapped_payments'=>0];
        try {
            DB::transaction(function () use ($businessId, $hash, &$result) {
                $fresh = $this->buildPlan($businessId);
                if (! hash_equals($hash, hash('sha256', json_encode($fresh, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))) {
                    throw new \RuntimeException('Live source data changed after preview. No changes were kept; preview again.');
                }
                $before = $this->trialBalance($businessId);
                $this->ensureRequiredLedgers($businessId, $result['created_ledgers']);
                $posting = app(OperationalPostingService::class);
                foreach ($fresh['expenses'] as $row) {
                    $transaction = Transaction::where('business_id',$businessId)->findOrFail($row['id']);
                    if (!$row['expense']['already_mapped']) { $posting->expense($transaction); $result['new_expense_journals']++; }
                    elseif ($row['expense']['needs_correction']) { $posting->expense($transaction); $result['corrected_expense_journals']++; }
                    else $result['already_mapped_expenses']++;
                    foreach ($row['payments'] as $paymentRow) {
                        $payment = TransactionPayment::where('business_id',$businessId)->findOrFail($paymentRow['id']);
                        if ($paymentRow['already_mapped']) $result['already_mapped_payments']++;
                        else { $posting->payment($payment); $result['new_payment_journals']++; }
                    }
                }
                $after = $this->trialBalance($businessId);
                if (abs($before['debit'] - $before['credit']) > 0.0001 || abs($after['debit'] - $after['credit']) > 0.0001) {
                    throw new \RuntimeException('Trial Balance is not balanced before and after; transaction rolled back.');
                }
                if (abs(($after['debit'] - $before['debit']) - ($after['credit'] - $before['credit'])) > 0.0001) {
                    throw new \RuntimeException('Trial Balance debit and credit deltas differ; transaction rolled back.');
                }
                $result['trial_balance_before'] = $before;
                $result['trial_balance_after'] = $after;
                $result['trial_balance_increase'] = ['debit'=>round($after['debit']-$before['debit'],4),'credit'=>round($after['credit']-$before['credit'],4)];
                $result['source_expense_amount_mapped'] = $fresh['eligible_expense_amount'];
                $result['source_payment_amount_mapped'] = $fresh['payment_amount'];
            }, 3);
        } catch (\Throwable $e) {
            $this->error('Apply failed and rolled back: '.$e->getMessage());
            return 1;
        }
        $result['plan_hash'] = $hash;
        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return 0;
    }

    private function buildPlan($businessId)
    {
        $resolver = app(AccountingLedgerResolver::class);
        $rows = DB::table('transactions as t')->leftJoin('expense_categories as ec','ec.id','=','t.expense_category_id')
            ->where('t.business_id',$businessId)->where('t.type','expense')->where('t.status','final')
            ->whereBetween('t.transaction_date',[$this->option('start'),$this->option('end')])->orderBy('t.transaction_date')->orderBy('t.ref_no')
            ->get(['t.id','t.ref_no','t.invoice_no','t.transaction_date','t.expense_category_id','ec.name as category','t.final_total','t.tax_amount','t.tax_id','t.created_by']);
        $errors = [];
        $eligible = [];
        $allByCategory = [];
        foreach ($rows as $r) {
            $ref = $r->ref_no ?: $r->invoice_no;
            $key = mb_strtolower(trim((string) $r->category));
            if (! isset($this->rules[$key])) continue;
            $allByCategory[$key] = ($allByCategory[$key] ?? 0) + 1;
            if (in_array($ref, $this->excluded, true)) continue;
            $eligible[] = $r;
        }
        $sourceIds = collect($eligible)->pluck('id')->all();
        $payments = $sourceIds ? DB::table('transaction_payments as p')->leftJoin('accounts as a','a.id','=','p.account_id')->where('p.business_id',$businessId)->whereIn('p.transaction_id',$sourceIds)->orderBy('p.transaction_id')->orderBy('p.paid_on')->orderBy('p.id')->get(['p.id','p.transaction_id','p.paid_on','p.amount','p.method','p.account_id','a.name as account_name','p.is_return','p.is_advance']) : collect();
        $paymentIds = $payments->pluck('id')->all();
        $sourceKeys = array_merge($sourceIds, $paymentIds);
        $sources = $sourceKeys ? DB::table('accounting_journal_sources')->where('business_id',$businessId)->whereIn('source_type',['transaction','transaction_payment'])->whereIn('source_id',$sourceKeys)->get()->keyBy(function($s){return $s->source_type.'|'.$s->source_id.'|'.$s->purpose;}) : collect();
        $accounts = AccountingAccount::where('business_id',$businessId)->get()->keyBy('id');
        $accountsByCode = $accounts->keyBy(function($account){ return (string)$account->gl_code; });
        if (!$accountsByCode->has('1504')) $accountsByCode->put('1504',(object)['id'=>null,'gl_code'=>'1504','name'=>'Laptop / Computer Equipment','status'=>'planned','is_control_ledger'=>false,'parent_account_id'=>null]);
        $cashCache = [];
        $plannedPayables = [];
        $plannedExpenseLeaves = [];
        $next2450 = $resolver->nextCodeForParent($businessId,'2450');
        $next6210 = $resolver->nextCodeForParent($businessId,'6210');
        $parent2450 = $accountsByCode->get('2450');
        $parent6210 = $accountsByCode->get('6210');
        foreach ($this->rules as $rule) {
            if (strpos($rule[2],'@')===0 && $parent2450) {
                $exists=$accounts->first(function($account)use($parent2450,$rule){return (int)$account->parent_account_id===(int)$parent2450->id && $account->name===$rule[3] && !$account->is_control_ledger && $account->status==='active';});
                if (!$exists && !isset($plannedPayables[$rule[3]])) { $plannedPayables[$rule[3]]=$next2450; $seq=(int)substr($next2450,4)+1; $next2450='2450'.str_pad((string)$seq,2,'0',STR_PAD_LEFT); }
            }
            if (strpos($rule[0],'@')===0 && $parent6210) {
                $exists=$accounts->first(function($account)use($parent6210,$rule){return (int)$account->parent_account_id===(int)$parent6210->id && $account->name===$rule[1] && !$account->is_control_ledger && $account->status==='active';});
                if (!$exists && !isset($plannedExpenseLeaves[$rule[1]])) { $plannedExpenseLeaves[$rule[1]]=$next6210; $seq=(int)substr($next6210,2)+1; $next6210='62'.str_pad((string)$seq,4,'0',STR_PAD_LEFT); }
            }
        }
        $expenseRows = [];
        $expenseAmount = 0; $alreadyExpenses = 0; $newExpenses = 0; $correctedExpenses = 0; $paymentAmount = 0; $alreadyPayments = 0; $newPayments = 0;
        foreach ($eligible as $r) {
            $ref = $r->ref_no ?: $r->invoice_no;
            $category = trim((string)$r->category); $key = mb_strtolower($category); $rule = $this->rules[$key];
            $amount = round((float)$r->final_total, 4); $tax = min(round((float)$r->tax_amount,4),$amount);
            if ($amount <= 0) $errors[] = $ref.': expense amount must be positive.';
            if ($tax > 0 && empty($r->tax_id)) $errors[] = $ref.': tax amount has no selected tax rule.';
            $debit = $this->resolveAccount($businessId, $rule[0], $rule[1], $errors, $ref.' expense debit', $accountsByCode, $plannedExpenseLeaves, $next6210);
            $payable = $this->resolvePayable($businessId, $rule[2], $rule[3], $accounts, $plannedPayables, $next2450);
            $expenseSource = $sources->get('transaction|'.$r->id.'|expense');
            $expenseMapped = $expenseSource && $expenseSource->current_mapping_id;
            $expenseLines = [
                ['side'=>'debit','amount'=>$amount-$tax,'account_code'=>$debit ? $debit->gl_code : null,'account_name'=>$debit ? $debit->name : null],
                ['side'=>'credit','amount'=>$amount,'account_code'=>$payable ? $payable->gl_code : null,'account_name'=>$payable ? $payable->name : null],
            ];
            if ($tax > 0) { $vat=$this->resolveAccount($businessId,'1403','Prepaid Corporate Tax / Input VAT',$errors,$ref.' input VAT',$accountsByCode,$plannedExpenseLeaves,$next6210); $expenseLines[]=['side'=>'debit','amount'=>$tax,'account_code'=>$vat?$vat->gl_code:null,'account_name'=>$vat?$vat->name:null]; }
            $actualLines=[];
            if ($expenseMapped) {
                $actualLines=DB::table('accounting_accounts_transactions as l')->join('accounting_accounts as a','a.id','=','l.accounting_account_id')->where('l.acc_trans_mapping_id',$expenseSource->current_mapping_id)->orderBy('l.type')->orderBy('a.gl_code')->get(['l.type','l.amount','a.gl_code','a.name'])->map(function($line){return ['side'=>$line->type,'amount'=>round((float)$line->amount,4),'account_code'=>$line->gl_code,'account_name'=>$line->name];})->all();
            }
            $needsCorrection=(bool)$expenseMapped && !$this->sameLines($expenseLines,$actualLines);
            if ($expenseMapped && !$needsCorrection) $alreadyExpenses++;
            elseif ($needsCorrection) $correctedExpenses++;
            else $newExpenses++;
            $expenseAmount += $amount;
            $paymentRows=[];
            foreach ($payments->where('transaction_id',$r->id) as $p) {
                $pSource=$sources->get('transaction_payment|'.$p->id.'|payment'); $pMapped=$pSource&&$pSource->current_mapping_id;
                $pAmount=round((float)$p->amount,4); $paymentAmount += $pAmount;
                if ($pMapped) $alreadyPayments++; else $newPayments++;
                $cashKey=(string)$p->account_id.'|'.(string)$p->method;
                try { if (!array_key_exists($cashKey,$cashCache)) $cashCache[$cashKey]=$resolver->cashAccount($businessId,$p->account_id,$p->method); $cash=$cashCache[$cashKey]; }
                catch (\Throwable $e) { $cash=null; $errors[]=$ref.' payment '.$p->id.': '.$e->getMessage(); }
                if ((bool)$p->is_return) $errors[]=$ref.' payment '.$p->id.': return payment needs a separately reviewed sign rule.';
                if ((bool)$p->is_advance) $errors[]=$ref.' payment '.$p->id.': advance payment is not expected for an expense.';
                if ($pAmount <= 0) $errors[]=$ref.' payment '.$p->id.': amount must be positive.';
                $paymentRows[]=['id'=>(int)$p->id,'date'=>$p->paid_on,'amount'=>$pAmount,'method'=>$p->method,'legacy_account'=>$p->account_name,'account_id'=>$p->account_id,'already_mapped'=>(bool)$pMapped,'debit'=>['side'=>'debit','amount'=>$pAmount,'account_code'=>$payable?$payable->gl_code:null,'account_name'=>$payable?$payable->name:null],'credit'=>['side'=>'credit','amount'=>$pAmount,'account_code'=>$cash?$cash->gl_code:null,'account_name'=>$cash?$cash->name:null]];
            }
            $expenseRows[]=['id'=>(int)$r->id,'reference'=>$ref,'date'=>$r->transaction_date,'category'=>$category,'amount'=>$amount,'tax_amount'=>$tax,'expense'=>['already_mapped'=>(bool)$expenseMapped,'needs_correction'=>$needsCorrection,'existing_lines'=>$actualLines,'lines'=>$expenseLines],'payments'=>$paymentRows];
        }
        $excludedExisting=DB::table('accounting_journal_sources as s')->join('transactions as t','t.id','=','s.source_id')->where('s.business_id',$businessId)->where('s.source_type','transaction')->where('s.purpose','expense')->whereNotNull('s.current_mapping_id')->whereIn('t.ref_no',$this->excluded)->count();
        $unmappedExcluded=DB::table('transactions as t')->where('t.business_id',$businessId)->where('t.type','expense')->whereBetween('t.transaction_date',[$this->option('start'),$this->option('end')])->whereIn('t.ref_no',$this->excluded)->count()-$excludedExisting;
        if ($unmappedExcluded < 0) $errors[]='Excluded mapping count is inconsistent.';
        return ['business_id'=>$businessId,'date_range'=>[$this->option('start'),$this->option('end')],'excluded_references'=>$this->excluded,'excluded_existing_mapped_count'=>$excludedExisting,'eligible_expense_count'=>count($expenseRows),'eligible_expense_amount'=>round($expenseAmount,4),'new_expense_journal_count'=>$newExpenses,'corrected_expense_journal_count'=>$correctedExpenses,'already_mapped_expense_count'=>$alreadyExpenses,'payment_count'=>$newPayments+$alreadyPayments,'payment_amount'=>round($paymentAmount,4),'new_payment_journal_count'=>$newPayments,'already_mapped_payment_count'=>$alreadyPayments,'remaining_clear_category_count_after_plan'=>0,'category_source_counts'=>$allByCategory,'expenses'=>$expenseRows,'errors'=>$errors];
    }

    private function sameLines(array $planned,array $actual)
    {
        $normalize=function($lines){
            $result=[];
            foreach($lines as $line){$key=$line['side'].'|'.$line['account_code'];$result[$key]=($result[$key]??0)+(float)$line['amount'];}
            ksort($result); foreach($result as &$amount)$amount=round($amount,4); return $result;
        };
        return $normalize($planned)===$normalize($actual);
    }

    private function resolveAccount($businessId,$code,$name,&$errors,$context,$accountsByCode,&$plannedLeaves,&$nextCode)
    {
        if (strpos((string)$code,'@')===0) {
            $parent=$accountsByCode->get(substr($code,1));
            if (!$parent) { $errors[]=$context.': parent control ledger '.$code.' is missing.'; return null; }
            $found=$accountsByCode->first(function($account)use($parent,$name){return (int)$account->parent_account_id===(int)$parent->id && $account->name===$name && !$account->is_control_ledger && $account->status==='active';});
            if ($found) return $found;
            if (!isset($plannedLeaves[$name])) { $errors[]=$context.': no planned GL code for '.$name.'.'; return null; }
            return (object)['id'=>null,'gl_code'=>$plannedLeaves[$name],'name'=>$name,'status'=>'planned'];
        }
        $account=$accountsByCode->get((string)$code);
        if (!$account || (!in_array($account->status,['active','planned'],true)) || $account->is_control_ledger) { $errors[]=$context.': No active posting ledger exists for GL code '.$code.'.'; return null; }
        return $account;
    }

    private function resolvePayable($businessId,$code,$name,$accounts,&$plannedPayables,&$nextCode)
    {
        if (strpos((string)$code,'@')!==0) {
            $account=$accounts->first(function($account)use($code){return (string)$account->gl_code===(string)$code;});
            if (!$account || $account->status!=='active' || $account->is_control_ledger) return null;
            return $account;
        }
        $parent=$accounts->first(function($account){return (string)$account->gl_code==='2450' && $account->is_control_ledger;});
        if (!$parent) return null;
        $found=$accounts->first(function($account)use($parent,$name){return (int)$account->parent_account_id===(int)$parent->id && $account->name===$name && !$account->is_control_ledger && $account->status==='active';});
        if ($found) return $found;
        if (!isset($plannedPayables[$name])) return null;
        return (object)['id'=>null,'gl_code'=>$plannedPayables[$name],'name'=>$name,'status'=>'planned'];
    }

    private function ensureRequiredLedgers($businessId,&$created)
    {
        $resolver=app(AccountingLedgerResolver::class);
        foreach ($this->rules as $rule) {
            if (strpos($rule[2],'@')===0) {
                $parent=$resolver->control($businessId,'2450','expense','liability');
                $before=AccountingAccount::where('business_id',$businessId)->where('parent_account_id',$parent->id)->where('name',$rule[3])->first();
                $account=$resolver->subledger($businessId,$parent,'expense_payable',abs(crc32($rule[3])),$rule[3]);
                if (!$before) $created[]=['code'=>$account->gl_code,'name'=>$account->name,'parent'=>'2450'];
            }
            if (strpos($rule[0],'@')===0) {
                $parent=$resolver->control($businessId,'6210','administrative','expenses');
                $before=AccountingAccount::where('business_id',$businessId)->where('parent_account_id',$parent->id)->where('name',$rule[1])->first();
                $account=$resolver->ensureLeafUnder($businessId,$parent,$rule[1]);
                if (!$before) $created[]=['code'=>$account->gl_code,'name'=>$account->name,'parent'=>'6210'];
            }
        }
        $asset=AccountingAccount::where('business_id',$businessId)->where('gl_code','1504')->first();
        if (!$asset) {
            $parent=$resolver->control($businessId,'1500','property plant','asset');
            $asset=new AccountingAccount(); $asset->business_id=$businessId; $asset->name='Laptop / Computer Equipment'; $asset->gl_code='1504';
            $asset->account_primary_type=$parent->account_primary_type; $asset->account_sub_type_id=$parent->account_sub_type_id; $asset->detail_type_id=$parent->detail_type_id;
            $asset->parent_account_id=$parent->id; $asset->status='active'; $asset->is_control_ledger=false; $asset->created_by=auth()->id()?:1; $asset->save();
            $created[]=['code'=>'1504','name'=>$asset->name,'parent'=>'1500'];
        } elseif ((int)$asset->parent_account_id !== (int)$resolver->control($businessId,'1500','property plant','asset')->id || $asset->name !== 'Laptop / Computer Equipment' || $asset->is_control_ledger) {
            throw new \DomainException('GL 1504 is occupied by an account other than the requested Laptop asset ledger.');
        }
    }

    private function trialBalance($businessId)
    {
        $row=DB::table('accounting_accounts_transactions as l')->join('accounting_acc_trans_mappings as m','m.id','=','l.acc_trans_mapping_id')->where('m.business_id',$businessId)
            ->selectRaw("COALESCE(SUM(CASE WHEN l.type='debit' THEN l.amount ELSE 0 END),0) as debit_total")
            ->selectRaw("COALESCE(SUM(CASE WHEN l.type='credit' THEN l.amount ELSE 0 END),0) as credit_total")->first();
        return ['debit'=>round((float)$row->debit_total,4),'credit'=>round((float)$row->credit_total,4)];
    }
}
