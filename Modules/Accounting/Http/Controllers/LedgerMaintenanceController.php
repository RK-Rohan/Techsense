<?php

namespace Modules\Accounting\Http\Controllers;

use App\Contact;
use App\Models\InvestmentTransaction;
use App\Models\PurchaseShippingPayment;
use App\ShippingLine;
use App\Transaction;
use App\TransactionPayment;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Utils\AccountingLedgerResolver;
use Modules\Accounting\Utils\OperationalPostingService;
use Modules\Accounting\Entities\AccountingAccount;

class LedgerMaintenanceController extends Controller
{
    public function index()
    {
        $this->authorizeAccess();
        return view('accounting::ledger_maintenance', [
            'from' => request('from', now()->startOfYear()->format('Y-m-d')),
            'to' => request('to', now()->endOfYear()->format('Y-m-d')),
            'ledgerResult' => null,
            'mappingResult' => null,
            'ledgerAccounts' => $this->ledgerAccounts(),
            'ledgerSeries' => $this->ledgerSeries(),
            'journalProblems' => $this->journalProblems(),
        ]);
    }

    public function previewLedgers(Request $request)
    {
        $this->authorizeAccess();
        [$from, $to] = $this->dateRange($request);
        $result = $this->scanLedgers($from, $to);
        return view('accounting::ledger_maintenance', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'ledgerResult' => $result, 'mappingResult' => null, 'ledgerAccounts' => $this->ledgerAccounts(), 'ledgerSeries' => $this->ledgerSeries(), 'journalProblems' => $this->journalProblems()]);
    }

    public function createLedgers(Request $request)
    {
        $this->authorizeAccess();
        [$from, $to] = $this->dateRange($request);
        $scan = $this->scanLedgers($from, $to);
        if (! empty($scan['capacity_issues'])) {
            $scan['problems'] = array_merge($scan['problems'], $scan['capacity_issues']);
            return view('accounting::ledger_maintenance', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'ledgerResult' => $scan, 'mappingResult' => null, 'ledgerAccounts' => $this->ledgerAccounts(), 'ledgerSeries' => $this->ledgerSeries(), 'journalProblems' => $this->journalProblems()]);
        }
        $resolver = new AccountingLedgerResolver();
        $created = [];
        try {
            DB::transaction(function () use ($scan, $resolver, &$created) {
                foreach ($scan['missing'] as $row) {
                    if ($row['kind'] === 'customer') {
                        $account = $resolver->customerName($this->businessId(), $row['name']);
                    } elseif ($row['kind'] === 'supplier') {
                        $account = $resolver->supplier($this->businessId(), $row['source_id']);
                    } elseif ($row['kind'] === 'shipping') {
                        $account = $resolver->carrier($this->businessId(), $row['source_id']);
                    } else {
                        $account = $resolver->investor($this->businessId(), $row['source_id']);
                    }
                    $created[] = ['kind' => $row['kind'], 'name' => $account->name, 'code' => $account->gl_code];
                }
            });
        } catch (\DomainException $exception) {
            $scan['capacity_issues'][] = ['reference' => null, 'reason' => $exception->getMessage()];
            $scan['problems'][] = ['reference' => null, 'reason' => $exception->getMessage()];
            return view('accounting::ledger_maintenance', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'ledgerResult' => $scan, 'mappingResult' => null, 'ledgerAccounts' => $this->ledgerAccounts(), 'ledgerSeries' => $this->ledgerSeries(), 'journalProblems' => $this->journalProblems()]);
        }
        $result = $this->scanLedgers($from, $to);
        $result['created'] = $created;
        return view('accounting::ledger_maintenance', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'ledgerResult' => $result, 'mappingResult' => null, 'ledgerAccounts' => $this->ledgerAccounts(), 'ledgerSeries' => $this->ledgerSeries(), 'journalProblems' => $this->journalProblems()]);
    }

    public function previewMappings(Request $request)
    {
        $this->authorizeAccess();
        [$from, $to] = $this->dateRange($request);
        $type = $request->validate(['type' => 'required|in:sell,sell_return,purchase,purchase_return,expense,sell_payment,purchase_payment,expense_payment,shipping_payment,investment'])['type'];
        $result = $this->scanMappings($type, $from, $to);
        return view('accounting::ledger_maintenance', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'ledgerResult' => null, 'mappingResult' => $result, 'ledgerAccounts' => $this->ledgerAccounts(), 'ledgerSeries' => $this->ledgerSeries(), 'journalProblems' => $this->journalProblems()]);
    }

    public function runMappings(Request $request)
    {
        $this->authorizeAccess();
        [$from, $to] = $this->dateRange($request);
        $type = $request->validate(['type' => 'required|in:sell,sell_return,purchase,purchase_return,expense,sell_payment,purchase_payment,expense_payment,shipping_payment,investment'])['type'];
        $scan = $this->scanMappings($type, $from, $to);
        $service = new OperationalPostingService();
        $mapped = [];
        $problems = $scan['problems'];
        foreach ($scan['ready'] as $item) {
            $sourceType = $item['payment'] ? 'transaction_payment' : ($type === 'shipping_payment' ? 'purchase_shipping_payment' : ($type === 'investment' ? 'investment_transaction' : 'transaction'));
            $resultId = (new \Modules\Accounting\Utils\JournalProblemService())->run(
                $this->businessId(), $sourceType, $item['model']->id, $type, $item['reference'],
                function () use ($item, $type, $service) {
                    if ($item['payment']) return $service->payment($item['model']);
                    if ($type === 'shipping_payment') return $service->shippingPayment($item['model']);
                    if ($type === 'investment') return $service->investment($item['model']);
                    return $service->{$type}($item['model']);
                }
            );
            if ($resultId) {
                $mapped[] = ['reference' => $item['reference'], 'id' => $item['model']->id];
            } else {
                $reason = DB::table('accounting_journal_problems')->where('business_id', $this->businessId())
                    ->where('source_type', $sourceType)->where('source_id', $item['model']->id)->value('reason');
                $problems[] = ['reference' => $item['reference'], 'reason' => $reason ?: 'Journal posting did not return a mapping.'];
            }
        }
        $result = $this->scanMappings($type, $from, $to);
        $result['mapped_now'] = $mapped;
        $result['problems'] = $problems;
        return view('accounting::ledger_maintenance', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'ledgerResult' => null, 'mappingResult' => $result, 'ledgerAccounts' => $this->ledgerAccounts(), 'ledgerSeries' => $this->ledgerSeries(), 'journalProblems' => $this->journalProblems()]);
    }

    public function mergeLedgers(Request $request)
    {
        $this->authorizeAccess();
        $data = $request->validate(['source_id' => 'required|integer', 'target_id' => 'required|integer|different:source_id']);
        $businessId = $this->businessId();
        $source = AccountingAccount::where('business_id', $businessId)->where('is_control_ledger', false)->findOrFail($data['source_id']);
        $target = AccountingAccount::where('business_id', $businessId)->where('is_control_ledger', false)->findOrFail($data['target_id']);
        abort_unless((int) $source->parent_account_id === (int) $target->parent_account_id, 422, 'Ledgers must have the same parent account to merge.');
        if (stripos($source->name, 'Marico Bangladesh') === 0 && stripos($target->name, 'Marico Bangladesh') === 0
            && stripos($source->name, 'Dhaka') !== stripos($target->name, 'Dhaka')) {
            abort(422, 'Marico Dhaka and Chattogram ledgers must remain separate.');
        }

        DB::transaction(function () use ($source, $target) {
            DB::table('accounting_accounts_transactions')->where('accounting_account_id', $source->id)
                ->update(['accounting_account_id' => $target->id]);
            if (DB::getSchemaBuilder()->hasTable('accounting_budgets')) {
                $budgets = DB::table('accounting_budgets')->where('accounting_account_id', $source->id)->get();
                foreach ($budgets as $budget) {
                    $current = DB::table('accounting_budgets')->where('accounting_account_id', $target->id)->where('financial_year', $budget->financial_year)->first();
                    if (! $current) {
                        DB::table('accounting_budgets')->where('id', $budget->id)->update(['accounting_account_id' => $target->id]);
                        continue;
                    }
                    $values = [];
                    foreach (['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec', 'quarter_1', 'quarter_2', 'quarter_3', 'quarter_4', 'yearly'] as $column) {
                        $values[$column] = (float) $current->{$column} + (float) $budget->{$column};
                    }
                    DB::table('accounting_budgets')->where('id', $current->id)->update($values);
                    DB::table('accounting_budgets')->where('id', $budget->id)->delete();
                }
            }
            AccountingAccount::where('parent_account_id', $source->id)->update(['parent_account_id' => $target->id]);
            $source->status = 'inactive';
            $source->save();
        });

        return redirect()->route('accounting.ledger-maintenance')->with('status', ['success' => 1, 'msg' => $source->name.' history moved to '.$target->name.'.']);
    }

    protected function scanLedgers(Carbon $from, Carbon $to)
    {
        $businessId = $this->businessId();
        $resolver = new AccountingLedgerResolver();
        $missing = [];
        $problems = [];
        $add = function ($kind, $name, $parentCode, $sourceId, $reference = null) use (&$missing, $resolver, $businessId) {
            $name = trim((string) $name);
            if ($name === '') {
                return;
            }
            if ($resolver->namedSubledgerExists($businessId, $parentCode, $name)) {
                return;
            }
            $key = $kind.'|'.$this->normalizeName($name);
            $missing[$key] = $missing[$key] ?? ['kind' => $kind, 'name' => $name, 'source_id' => $sourceId, 'reference' => $reference];
        };

        $sales = Transaction::where('business_id', $businessId)->where('type', 'sell')->where('status', 'final')->whereBetween('transaction_date', [$from, $to])->get();
        foreach ($sales as $sale) {
            $contact = $sale->contact_id ? Contact::where('business_id', $businessId)->find($sale->contact_id) : null;
            $name = $contact ? $resolver->customerCompanyName($contact) : '';
            if ($name === '') {
                $problems[] = ['reference' => $sale->invoice_no ?: $sale->ref_no, 'reason' => 'Customer company name is blank or missing.'];
            } else {
                $add('customer', $name, '1100', $contact->id, $sale->invoice_no ?: $sale->ref_no);
            }
        }

        $purchases = Transaction::where('business_id', $businessId)->where(function ($query) {
            $query->where(function ($q) { $q->where('type', 'purchase')->where('status', 'received'); })
                ->orWhere(function ($q) { $q->where('type', 'purchase_order')->whereIn('status', ['ordered', 'partial', 'received']); });
        })->whereBetween('transaction_date', [$from, $to])->get();
        foreach ($purchases as $purchase) {
            $contact = $purchase->contact_id ? Contact::where('business_id', $businessId)->find($purchase->contact_id) : null;
            $name = $contact ? $resolver->supplierCompanyName($contact) : '';
            if ($name === '') {
                $problems[] = ['reference' => $purchase->ref_no ?: $purchase->invoice_no, 'amount' => (float) $purchase->final_total, 'reason' => 'Supplier is blank; name will not be guessed.'];
            } else {
                $add('supplier', $name, '2000', $contact->id, $purchase->ref_no ?: $purchase->invoice_no);
            }
            $shippingIds = DB::table('purchase_shipping_allocations')->where('transaction_id', $purchase->id)->pluck('shipping_line_id')->all();
            if (empty($shippingIds)) {
                $shippingIds = $purchase->shipping_line_ids ?: ($purchase->shipping_line_id ? [$purchase->shipping_line_id] : []);
            }
            if ((float) $purchase->shipping_charges > 0 && empty($shippingIds)) {
                $problems[] = ['reference' => $purchase->ref_no ?: $purchase->invoice_no, 'reason' => 'Shipping charge has no selected shipping company.'];
            }
            foreach (array_unique($shippingIds) as $shippingId) {
                $shipping = ShippingLine::where('business_id', $businessId)->find($shippingId);
                if (! $shipping || trim((string) $shipping->name) === '') {
                    $problems[] = ['reference' => $purchase->ref_no ?: $purchase->invoice_no, 'reason' => 'Shipping company name is blank or missing.'];
                    continue;
                }
                $add('shipping', $shipping->name, '2113', $shipping->id, $purchase->ref_no ?: $purchase->invoice_no);
            }
        }

        $investments = InvestmentTransaction::whereBetween('transaction_date', [$from, $to])
            ->whereHas('investment', function ($query) use ($businessId) { $query->where('business_id', $businessId); })
            ->with('investment.investor')->get();
        foreach ($investments as $entry) {
            $investor = optional($entry->investment)->investor;
            if (! $investor || trim((string) $investor->name) === '') {
                $problems[] = ['reference' => 'Investment transaction '.$entry->id, 'reason' => 'Investor name is blank or missing.'];
                continue;
            }
            $add('investor', $investor->name, '2500', $investor->id, 'Investment transaction '.$entry->id);
        }

        $capacityIssues = [];
        $parentByKind = ['customer' => '1100', 'supplier' => '2000', 'shipping' => '2113', 'investor' => '2500'];
        $seriesByParent = collect($this->ledgerSeries())->keyBy('control_code');
        foreach (collect($missing)->groupBy(function ($row) use ($parentByKind) { return $parentByKind[$row['kind']] ?? ''; }) as $parentCode => $rows) {
            if (! $parentCode || ! $seriesByParent->has((string) $parentCode)) continue;
            $series = $seriesByParent->get((string) $parentCode);
            if ($rows->count() > $series['remaining']) {
                $capacityIssues[] = [
                    'reference' => null,
                    'reason' => 'GL series for '.$series['control_name'].' has '.$series['remaining'].' codes remaining but '.$rows->count().' missing ledgers are queued. Bulk creation is blocked to avoid a partial or cross-prefix allocation.',
                ];
            }
        }

        return ['missing' => array_values($missing), 'problems' => $problems, 'capacity_issues' => $capacityIssues, 'created' => []];
    }

    protected function scanMappings($type, Carbon $from, Carbon $to)
    {
        $businessId = $this->businessId();
        $isPayment = in_array($type, ['sell_payment', 'purchase_payment', 'expense_payment'], true);
        $isShippingPayment = $type === 'shipping_payment';
        $isInvestment = $type === 'investment';
        if ($isPayment) {
            $transactionType = $type === 'sell_payment' ? 'sell' : ($type === 'purchase_payment' ? 'purchase' : 'expense');
            $models = TransactionPayment::where('business_id', $businessId)->whereBetween('paid_on', [$from, $to])->with('transaction')->get()
                ->filter(function ($payment) use ($transactionType) { return $payment->transaction && $payment->transaction->type === $transactionType; });
            $sourceType = 'transaction_payment';
        } elseif ($isShippingPayment) {
            $models = PurchaseShippingPayment::where('business_id', $businessId)->whereBetween('paid_on', [$from, $to])->get();
            $sourceType = 'purchase_shipping_payment';
        } elseif ($isInvestment) {
            $models = InvestmentTransaction::whereBetween('transaction_date', [$from, $to])
                ->whereHas('investment', function ($query) use ($businessId) { $query->where('business_id', $businessId); })
                ->with('investment')->get();
            $sourceType = 'investment_transaction';
        } else {
            $status = $type === 'purchase' ? 'received' : 'final';
            $models = Transaction::where('business_id', $businessId)->where('type', $type)->where('status', $status)
                ->whereBetween('transaction_date', [$from, $to])->get();
            $sourceType = 'transaction';
        }

        $ready = [];
        $problems = [];
        $mapped = 0;
        foreach ($models as $model) {
            $purpose = $isPayment ? ($model->is_advance ? 'advance' : 'payment') : ($isShippingPayment ? 'shipping_payment' : ($isInvestment ? 'investment_flow' : [
                'sell' => 'sales_invoice', 'sell_return' => 'sales_return', 'purchase' => 'purchase_receipt',
                'purchase_return' => 'purchase_return', 'expense' => 'expense',
            ][$type]));
            $source = DB::table('accounting_journal_sources')->where('business_id', $businessId)->where('source_type', $sourceType)
                ->where('source_id', $model->id)->where('purpose', $purpose)->first();
            if ($source && $source->current_mapping_id) {
                $mapped++;
                continue;
            }
            $reference = $isPayment ? ($model->payment_ref_no ?: 'Payment '.$model->id) : ($isShippingPayment ? ('Shipping payment '.$model->id) : ($isInvestment ? ('Investment transaction '.$model->id) : ($model->invoice_no ?: $model->ref_no ?: 'Transaction '.$model->id)));
            $reason = $this->mappingProblem($type, $model, $isPayment);
            if ($reason) {
                $problems[] = ['reference' => $reference, 'reason' => $reason];
            } else {
                $ready[] = ['model' => $model, 'payment' => $isPayment, 'reference' => $reference];
            }
        }

        return ['type' => $type, 'total' => $models->count(), 'mapped' => $mapped, 'ready' => $ready, 'problems' => $problems];
    }

    protected function mappingProblem($type, $model, $isPayment)
    {
        if ($isPayment) {
            if (! $model->transaction && (! $model->is_advance || empty($model->payment_for))) {
                return 'Payment has no source invoice or advance contact.';
            }
            $salesDeductionOnly = $model->transaction && $model->transaction->type === 'sell'
                && (float) $model->amount <= 0 && ((float) $model->vds_amount + (float) $model->ait_amount) > 0;
            if (! $salesDeductionOnly && $model->method !== 'advance' && strtolower((string) $model->method) !== 'cash' && empty($model->account_id)) {
                return 'Payment account or payment type is unclear.';
            }
            if ((float) $model->amount < 0 || ((float) $model->amount + (float) $model->vds_amount + (float) $model->ait_amount) <= 0) {
                return 'Payment amount is invalid or zero.';
            }
            if (! $salesDeductionOnly && $model->method !== 'advance') {
                try {
                    (new AccountingLedgerResolver())->cashAccount($this->businessId(), $model->account_id, $model->method);
                } catch (\Throwable $exception) {
                    return $exception->getMessage();
                }
            }
            return null;
        }

        if ($type === 'shipping_payment' && (empty($model->shipping_line_id) || empty($model->account_id) || (float) $model->amount <= 0)) {
            return 'Shipping company, bank/cash account or amount is unclear.';
        }
        if ($type === 'investment' && (empty(optional($model->investment)->investor_id) || empty($model->account_id) || (float) $model->amount <= 0)) {
            return 'Investor, bank/cash account or amount is unclear.';
        }

        if (in_array($type, ['sell', 'purchase', 'purchase_return'], true) && empty($model->contact_id)) {
            return ucfirst($type).' customer/supplier is blank.';
        }
        if ($type === 'sell') {
            $contact = Contact::where('business_id', $this->businessId())->find($model->contact_id);
            if (! $contact || trim((string) $contact->supplier_business_name) === '') {
                return 'Customer company name is missing; contact person name will not be used as the receivable subledger.';
            }
            if ((float) $model->tax_amount > 0 && empty($model->tax_id)) {
                return 'Invoice has a VAT amount but no selected VAT rule.';
            }
            if (DB::table('transaction_sell_lines')->where('transaction_id', $model->id)->whereNull('parent_sell_line_id')
                ->where('item_tax', '>', 0)->whereNull('tax_id')->exists() && empty($model->item_tax_rate_id)) {
                return 'Invoice has an item charge without a selected tax rule; Item Tax cannot be classified safely.';
            }
        }
        if ($type === 'sell_return' && empty($model->return_parent_id)) {
            return 'Sales return has no original sales invoice to reverse.';
        }
        if ($type === 'purchase_return' && empty($model->return_parent_id)) {
            return 'Purchase return has no original purchase to reverse.';
        }
        if ((float) $model->final_total < 0) {
            return 'Final amount is negative.';
        }
        if ((float) $model->final_total <= 0) {
            return 'Final amount is zero; no journal was guessed.';
        }
        if ($type === 'purchase') {
            if ((float) $model->tax_amount > 0 && empty($model->tax_id)) {
                return 'Purchase has a VAT amount but no selected VAT rule.';
            }
            if (DB::table('purchase_lines')->where('transaction_id', $model->id)->where('item_tax', '>', 0)->whereNull('tax_id')->exists() && empty($model->item_tax_rate_id)) {
                return 'Purchase has an item charge without a selected tax rule; Item Tax cannot be classified safely.';
            }
        }
        if ($type === 'expense') {
            if (empty($model->expense_category_id) || ! \App\ExpenseCategory::find($model->expense_category_id)) {
                return 'Expense category is missing; an expense or fixed-asset ledger cannot be selected safely.';
            }
            if ((float) $model->tax_amount > 0 && empty($model->tax_id)) {
                return 'Expense has a tax amount but no selected tax rule.';
            }
        }
        if ($type === 'purchase' && (float) $model->shipping_charges > 0) {
            $hasAllocation = DB::table('purchase_shipping_allocations')->where('transaction_id', $model->id)->exists();
            $shippingIds = $model->shipping_line_ids ?: ($model->shipping_line_id ? [$model->shipping_line_id] : []);
            if (! $hasAllocation && count($shippingIds) !== 1) {
                return 'Shipping charge has no clear carrier allocation.';
            }
        }

        return null;
    }

    protected function dateRange(Request $request)
    {
        $data = $request->validate(['from' => 'required|date', 'to' => 'required|date|after_or_equal:from']);
        return [Carbon::parse($data['from'])->startOfDay(), Carbon::parse($data['to'])->endOfDay()];
    }

    protected function normalizeName($name)
    {
        $name = mb_strtolower(trim((string) $name));
        $name = preg_replace('/\blimited\b/u', 'ltd', $name);
        $name = preg_replace('/[^\pL\pN]+/u', '', $name);
        return $name;
    }

    protected function businessId()
    {
        return request()->session()->get('user.business_id');
    }

    protected function ledgerSeries()
    {
        return (new AccountingLedgerResolver())->seriesSchedule($this->businessId());
    }

    protected function ledgerAccounts()
    {
        return AccountingAccount::where('business_id', $this->businessId())->where('is_control_ledger', false)
            ->where('status', 'active')->orderBy('gl_code')->get(['id', 'gl_code', 'name']);
    }

    protected function journalProblems()
    {
        return DB::table('accounting_journal_problems')->where('business_id', $this->businessId())
            ->where('status', 'open')->orderByDesc('last_seen_at')->limit(200)->get();
    }

    protected function authorizeAccess()
    {
        $businessId = $this->businessId();
        abort_unless(auth()->user()->can('accounting.manage_accounts') &&
            (auth()->user()->can('superadmin') || app(\App\Utils\ModuleUtil::class)->hasThePermissionInSubscription($businessId, 'accounting_module')), 403);
    }
}
