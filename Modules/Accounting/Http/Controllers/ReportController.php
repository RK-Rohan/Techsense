<?php

namespace Modules\Accounting\Http\Controllers;

use App\BusinessLocation;
use App\Utils\BusinessUtil;
use App\Utils\ModuleUtil;
use App\Exports\TrialBalanceExport;
use Barryvdh\DomPDF\Facade\Pdf;
use DB;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Utils\AccountingUtil;
use Modules\Accounting\Utils\TrialBalanceCalculator;
use Maatwebsite\Excel\Facades\Excel;

class ReportController extends Controller
{
    protected $accountingUtil;

    protected $businessUtil;

    /**
     * Constructor
     *
     * @return void
     */
    public function __construct(AccountingUtil $accountingUtil, BusinessUtil $businessUtil,
    ModuleUtil $moduleUtil)
    {
        $this->accountingUtil = $accountingUtil;
        $this->businessUtil = $businessUtil;
        $this->moduleUtil = $moduleUtil;
    }

    /**
     * Display a listing of the resource.
     *
     * @return Response
     */
    public function index()
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') ||
            $this->moduleUtil->hasThePermissionInSubscription($business_id, 'accounting_module')) ||
            ! (auth()->user()->can('accounting.view_reports'))) {
            abort(403, 'Unauthorized action.');
        }

        $first_account = AccountingAccount::where('business_id', $business_id)
                            ->where('status', 'active')
                            ->first();
        $ledger_url = null;
        if (! empty($first_account)) {
            $ledger_url = route('accounting.ledger', $first_account);
        }

        return view('accounting::report.index')
            ->with(compact('ledger_url'));
    }

    /** Download a business-scoped transaction and journal inventory for AI-assisted mapping review. */
    public function transactionMappingExport()
    {
        $businessId = request()->session()->get('user.business_id');
        if (! (auth()->user()->can('superadmin') ||
            $this->moduleUtil->hasThePermissionInSubscription($businessId, 'accounting_module')) ||
            ! auth()->user()->can('accounting.view_reports')) {
            abort(403, 'Unauthorized action.');
        }

        $transactions = DB::table('transactions as t')
            ->leftJoin('contacts as c', 'c.id', '=', 't.contact_id')
            ->leftJoin('expense_categories as ec', 'ec.id', '=', 't.expense_category_id')
            ->leftJoin('accounting_accounts_transactions as aat', 'aat.transaction_id', '=', 't.id')
            ->leftJoin('accounting_accounts as aa', 'aa.id', '=', 'aat.accounting_account_id')
            ->where('t.business_id', $businessId)
            ->whereIn('t.type', ['sell', 'purchase', 'expense', 'sell_return', 'purchase_return'])
            ->groupBy('t.id', 't.type', 't.status', 't.transaction_date', 't.ref_no', 't.invoice_no', 't.final_total', 't.tax_amount', 't.contact_id', 'c.name', 'ec.name')
            ->selectRaw("'transaction' as source_kind, t.id as source_id, t.type, t.status, t.transaction_date as source_date, COALESCE(NULLIF(t.invoice_no, ''), t.ref_no) as reference, c.name as counterparty, ec.name as expense_category, t.final_total as amount, t.tax_amount as tax_amount, COUNT(DISTINCT aat.id) as journal_line_count, GROUP_CONCAT(DISTINCT CONCAT(aa.gl_code, ' ', aa.name, ' ', aat.type, ' ', aat.amount) SEPARATOR ' | ') as existing_journal")
            ->get();

        $payments = DB::table('transaction_payments as p')
            ->leftJoin('transactions as t', 't.id', '=', 'p.transaction_id')
            ->leftJoin('contacts as c', 'c.id', '=', DB::raw('COALESCE(t.contact_id, p.payment_for)'))
            ->leftJoin('accounting_accounts_transactions as aat', 'aat.transaction_payment_id', '=', 'p.id')
            ->leftJoin('accounting_accounts as aa', 'aa.id', '=', 'aat.accounting_account_id')
            ->where('p.business_id', $businessId)
            ->where(function ($query) {
                $query->whereIn('t.type', ['sell', 'purchase', 'expense', 'sell_return', 'purchase_return'])
                    ->orWhere(function ($advance) {
                        $advance->whereNull('t.id')->where('p.is_advance', 1);
                    });
            })
            ->whereNull('p.parent_id')
            ->groupBy('p.id', 't.type', 'p.paid_on', 'p.payment_ref_no', 'p.amount', 'p.vds_amount', 'p.ait_amount', 'p.method', 'p.is_advance', 'c.name')
            ->selectRaw("'payment' as source_kind, p.id as source_id, CONCAT(COALESCE(t.type, IF(c.type = 'supplier', 'supplier_advance', 'customer_advance')), '_payment') as type, IF(p.is_advance = 1, 'advance', 'posted') as status, p.paid_on as source_date, p.payment_ref_no as reference, c.name as counterparty, '' as expense_category, p.amount as amount, (COALESCE(p.vds_amount, 0) + COALESCE(p.ait_amount, 0)) as tax_amount, COUNT(DISTINCT aat.id) as journal_line_count, GROUP_CONCAT(DISTINCT CONCAT(aa.gl_code, ' ', aa.name, ' ', aat.type, ' ', aat.amount) SEPARATOR ' | ') as existing_journal")
            ->get();

        $investmentRows = DB::table('investment_transactions as it')
            ->join('investments as i', 'i.id', '=', 'it.investment_id')
            ->join('investors as inv', 'inv.id', '=', 'i.investor_id')
            ->leftJoin('accounting_journal_sources as js', function ($join) {
                $join->on('js.source_id', '=', 'it.id')->where('js.source_type', '=', 'investment_transaction')->where('js.purpose', '=', 'investment_flow');
            })
            ->leftJoin('accounting_accounts_transactions as aat', 'aat.acc_trans_mapping_id', '=', 'js.current_mapping_id')
            ->leftJoin('accounting_accounts as aa', 'aa.id', '=', 'aat.accounting_account_id')
            ->where('i.business_id', $businessId)
            ->groupBy('it.id', 'it.type', 'it.transaction_date', 'i.invoice_no', 'inv.name', 'it.amount')
            ->selectRaw("'investment' as source_kind, it.id as source_id, CONCAT('investor_', it.type) as type, it.type as status, it.transaction_date as source_date, i.invoice_no as reference, inv.name as counterparty, '' as expense_category, it.amount as amount, 0 as tax_amount, COUNT(DISTINCT aat.id) as journal_line_count, GROUP_CONCAT(DISTINCT CONCAT(aa.gl_code, ' ', aa.name, ' ', aat.type, ' ', aat.amount) SEPARATOR ' | ') as existing_journal")
            ->get();

        $shippingRows = DB::table('purchase_shipping_payments as sp')
            ->leftJoin('shipping_lines as sl', 'sl.id', '=', 'sp.shipping_line_id')
            ->leftJoin('accounting_journal_sources as js', function ($join) {
                $join->on('js.source_id', '=', 'sp.id')->where('js.source_type', '=', 'purchase_shipping_payment')->where('js.purpose', '=', 'shipping_payment');
            })
            ->leftJoin('accounting_accounts_transactions as aat', 'aat.acc_trans_mapping_id', '=', 'js.current_mapping_id')
            ->leftJoin('accounting_accounts as aa', 'aa.id', '=', 'aat.accounting_account_id')
            ->where('sp.business_id', $businessId)
            ->groupBy('sp.id', 'sp.paid_on', 'sp.transaction_id', 'sl.name', 'sp.amount')
            ->selectRaw("'shipping_payment' as source_kind, sp.id as source_id, 'shipping_payment' as type, 'posted' as status, sp.paid_on as source_date, CONCAT('Purchase ', sp.transaction_id) as reference, sl.name as counterparty, '' as expense_category, sp.amount as amount, 0 as tax_amount, COUNT(DISTINCT aat.id) as journal_line_count, GROUP_CONCAT(DISTINCT CONCAT(aa.gl_code, ' ', aa.name, ' ', aat.type, ' ', aat.amount) SEPARATOR ' | ') as existing_journal")
            ->get();

        $rows = $transactions->concat($payments)->concat($investmentRows)->concat($shippingRows)->sortBy([['source_date', 'asc'], ['source_kind', 'asc'], ['source_id', 'asc']]);
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['source_kind', 'source_id', 'transaction_type', 'status', 'date', 'reference', 'customer_supplier', 'expense_category', 'amount', 'tax_or_withholding_amount', 'journal_line_count', 'existing_journal_lines', 'recommended_mapping']);
        foreach ($rows as $row) {
            fputcsv($stream, [
                $row->source_kind, $row->source_id, $row->type, $row->status, $row->source_date, $row->reference,
                $row->counterparty, $row->expense_category, $row->amount, $row->tax_amount, $row->journal_line_count,
                $row->existing_journal,
                $this->mappingRecommendation($row->type, $row->status, $row->tax_amount),
            ]);
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="transaction-mapping-review-'.$businessId.'-'.date('Ymd').'.csv"',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    protected function mappingRecommendation($type, $status, $taxAmount)
    {
        if ($type === 'sell') return 'Debit 1130 customer subledger for invoice total; credit 4001 for VAT-exclusive sales; credit 2120 only for invoice VAT; payment is separate.';
        if ($type === 'purchase') return 'When received: debit 5001 product net and 1403 input VAT when shown; debit 5004 carriage by carrier; credit 2111 supplier product/tax due and 2113 carrier due; apply supplier advances separately.';
        if ($type === 'expense') return 'Debit expense category ledger (6210 group); debit 1403 for input VAT when shown; credit cash/bank for paid amount or expense payable for unpaid balance.';
        if ($type === 'sell_return') return 'Reverse customer receivable and sales revenue/VAT proportionally; reverse inventory/COGS for returned goods when received.';
        if ($type === 'purchase_return') return 'Debit supplier payable; credit purchase/stock and reverse 1403 input VAT when applicable.';
        if ($type === 'sell_payment') return 'Debit actual cash/bank plus VDS receivable 1400 and AIT receivable 1400; credit customer receivable 1130 for total settled. Advance method clears customer deposit.';
        if ($type === 'purchase_payment') return 'Debit supplier payable 2111/2114/2115 or supplier advance 1402; credit selected cash/bank account. Never post unpaid balance to cash.';
        if ($type === 'customer_advance_payment') return 'Debit cash/bank; credit customer deposits and advances 2731 with customer subledger.';
        if ($type === 'supplier_advance_payment') return 'Debit supplier advances 1402 with supplier subledger; credit cash/bank.';
        if ($type === 'investor_investment' || $type === 'investor_top_up') return 'Debit cash/bank; credit short term loan investor subledger.';
        if ($type === 'investor_return') return 'Debit short term loan investor subledger for principal and 8116 investor profit sharing for profit; credit cash/bank.';
        if ($type === 'shipping_payment') return 'Debit 2113 carrier subledger; credit selected cash/bank account.';
        return 'Review source document and map each debit and credit line; debit must equal credit.';
    }

    /**
     * Trial Balance
     *
     * @return Response
     */
    public function trialBalance()
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') ||
            $this->moduleUtil->hasThePermissionInSubscription($business_id, 'accounting_module')) ||
            ! (auth()->user()->can('accounting.view_reports'))) {
            abort(403, 'Unauthorized action.');
        }

        if (! empty(request()->start_date) && ! empty(request()->end_date)) {
            $start_date = request()->validate(['start_date' => 'required|date_format:Y-m-d'])['start_date'];
            $end_date = request()->validate(['end_date' => 'required|date_format:Y-m-d'])['end_date'];
            if ($start_date > $end_date) {
                abort(422, 'Start date must be on or before end date.');
            }
        } else {
            $fy = $this->businessUtil->getCurrentFinancialYear($business_id);
            $start_date = $fy['start'];
            $end_date = $fy['end'];
        }

        $accounts = AccountingAccount::where('business_id', $business_id)
            ->orderBy('gl_code')->orderBy('name')->get(['id', 'parent_account_id', 'gl_code', 'name', 'account_primary_type', 'is_control_ledger']);
        $posted = DB::table('accounting_accounts_transactions as aat')
            ->join('accounting_accounts as account', 'account.id', '=', 'aat.accounting_account_id')
            ->where('account.business_id', $business_id)
            ->whereDate('aat.operation_date', '<=', $end_date)
            ->groupBy('aat.accounting_account_id')
            ->select('aat.accounting_account_id')
            ->selectRaw("SUM(CASE WHEN DATE(aat.operation_date) < ? AND aat.type = 'debit' THEN aat.amount WHEN DATE(aat.operation_date) < ? AND aat.type = 'credit' THEN -aat.amount ELSE 0 END) as opening_net", [$start_date, $start_date])
            ->selectRaw("SUM(CASE WHEN DATE(aat.operation_date) >= ? AND aat.type = 'debit' THEN aat.amount ELSE 0 END) as period_debit", [$start_date])
            ->selectRaw("SUM(CASE WHEN DATE(aat.operation_date) >= ? AND aat.type = 'credit' THEN aat.amount ELSE 0 END) as period_credit", [$start_date])
            ->get()->keyBy('accounting_account_id');

        $byId = [];
        foreach ($accounts as $account) {
            // Eloquent's overloaded attributes do not reliably support appending to array properties.
            // Use plain report nodes so children_nodes mutations persist during hierarchy assembly.
            $account = (object) $account->getAttributes();
            $movement = $posted->get($account->id);
            $opening = $movement ? $movement->opening_net : '0.0000';
            $debit = $movement ? $movement->period_debit : '0.0000';
            $credit = $movement ? $movement->period_credit : '0.0000';
            foreach (TrialBalanceCalculator::balances($opening, $debit, $credit) as $field => $value) $account->{$field} = $value;
            $account->children_nodes = [];
            $account->has_direct_postings = $movement !== null;
            $byId[$account->id] = $account;
        }

        $primaryTypes = \Modules\Accounting\Entities\AccountingAccountType::accounting_primary_type($business_id);
        foreach ($byId as $account) {
            $parent = $byId[$account->parent_account_id] ?? null;
            if ($parent && $parent->account_primary_type === $account->account_primary_type) {
                $parent->children_nodes[] = $account;
            }
        }
        // Roll balances from leaves to ancestors. Direct postings remain on parents and are counted once.
        foreach ($byId as $account) {
            if (empty($byId[$account->parent_account_id]) || $byId[$account->parent_account_id]->account_primary_type !== $account->account_primary_type) {
                TrialBalanceCalculator::rollup($account);
            }
        }
        $roots = [];
        foreach ($primaryTypes as $key => $definition) {
            $members = array_values(array_filter($byId, function ($account) use ($key) { return $account->account_primary_type === $key; }));
            $root = (object) ['id' => 'type-'.$key, 'gl_code' => '', 'name' => $definition['label'], 'children_nodes' => [], 'is_primary_type' => true,
                'opening_debit' => '0.0000', 'opening_credit' => '0.0000', 'period_debit' => '0.0000', 'period_credit' => '0.0000', 'closing_debit' => '0.0000', 'closing_credit' => '0.0000'];
            foreach ($members as $account) {
                $parent = $byId[$account->parent_account_id] ?? null;
                if (!$parent || $parent->account_primary_type !== $key) $root->children_nodes[] = $account;
            }
            foreach ($root->children_nodes as $child) {
                foreach (['opening_debit', 'opening_credit', 'period_debit', 'period_credit', 'closing_debit', 'closing_credit'] as $field) $root->{$field} = TrialBalanceCalculator::add($root->{$field}, $child->{$field});
            }
            $roots[] = $root;
        }
        $summary = ['opening_debit' => '0.0000', 'opening_credit' => '0.0000', 'period_debit' => '0.0000', 'period_credit' => '0.0000', 'closing_debit' => '0.0000', 'closing_credit' => '0.0000'];
        foreach ($byId as $account) {
            if (empty($byId[$account->parent_account_id]) || $byId[$account->parent_account_id]->account_primary_type !== $account->account_primary_type) {
                foreach ($summary as $field => $value) $summary[$field] = TrialBalanceCalculator::add($summary[$field], $account->{$field});
            }
        }
        $summary['difference'] = TrialBalanceCalculator::subtract($summary['closing_debit'], $summary['closing_credit']);
        $summary['balanced'] = TrialBalanceCalculator::compare($summary['difference'], '0') === 0;

        if (in_array(request()->input('export'), ['csv', 'xlsx', 'pdf'], true)) {
            $rows = [];
            $typeFilter = request()->input('account_type');
            $searchFilter = mb_strtolower(trim((string) request()->input('account_search')));
            $hideZero = request()->boolean('hide_zero');
            $flatten = function ($node, $depth = 0, $force = false) use (&$flatten, $typeFilter, $searchFilter, $hideZero) {
                $isType = !empty($node->is_primary_type);
                if ($isType && $typeFilter && $typeFilter !== (string) $node->id) return [];
                $opening = TrialBalanceCalculator::subtract($node->opening_debit, $node->opening_credit);
                $closing = TrialBalanceCalculator::subtract($node->closing_debit, $node->closing_credit);
                $matched = !$searchFilter || mb_strpos(mb_strtolower($node->name.' '.$node->gl_code), $searchFilter) !== false;
                $forceMatch = $searchFilter && ($force || $matched);
                $childRows = [];
                foreach ($node->children_nodes as $child) $childRows = array_merge($childRows, $flatten($child, $depth + 1, $forceMatch));
                $zero = TrialBalanceCalculator::compare($opening, '0') === 0 && TrialBalanceCalculator::compare($node->period_debit, '0') === 0 && TrialBalanceCalculator::compare($node->period_credit, '0') === 0;
                $include = $isType || ($searchFilter ? ($force || $matched || count($childRows) > 0) : (!$hideZero || !$zero || count($childRows) > 0));
                if (!$include) return [];
                $row = [$node->gl_code, str_repeat('  ', $depth).$node->name, $opening, $node->period_debit, $node->period_credit, $closing];
                return array_merge([$row], $childRows);
            };
            foreach ($roots as $root) $rows = array_merge($rows, $flatten($root));
            if (request()->input('export') === 'xlsx') {
                return Excel::download(new TrialBalanceExport($rows, $summary), 'trial-balance-'.$start_date.'-'.$end_date.'.xlsx');
            }
            if (request()->input('export') === 'pdf') {
                return Pdf::loadView('accounting::report.trial_balance_export', compact('rows', 'summary', 'start_date', 'end_date'))
                    ->setPaper('a4', 'landscape')->download('trial-balance-'.$start_date.'-'.$end_date.'.pdf');
            }
            $filename = 'trial-balance-'.$start_date.'-'.$end_date.'.csv';
            return response()->streamDownload(function () use ($rows, $summary) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['Account Code', 'Account Name', 'Opening Balance (D positive / C negative)', 'Debit', 'Credit', 'Closing Balance (D positive / C negative)']);
                foreach ($rows as $row) fputcsv($out, $row);
                fputcsv($out, []);
                fputcsv($out, ['Business-wide grand totals', '', TrialBalanceCalculator::subtract($summary['opening_debit'], $summary['opening_credit']), $summary['period_debit'], $summary['period_credit'], TrialBalanceCalculator::subtract($summary['closing_debit'], $summary['closing_credit'])]);
                fclose($out);
            }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return view('accounting::report.trial_balance')
            ->with(compact('roots', 'summary', 'start_date', 'end_date'));
    }

    public function trialBalanceTransactions($accountId)
    {
        $businessId = request()->session()->get('user.business_id');
        if (! (auth()->user()->can('superadmin') || $this->moduleUtil->hasThePermissionInSubscription($businessId, 'accounting_module')) || ! auth()->user()->can('accounting.view_reports')) {
            abort(403);
        }
        $data = request()->validate([
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d',
            'page' => 'nullable|integer|min:1',
        ]);
        $account = AccountingAccount::where('business_id', $businessId)->findOrFail($accountId);
        $page = (int) ($data['page'] ?? 1);
        $perPage = 50;
        $query = DB::table('accounting_accounts_transactions as aat')
            ->leftJoin('transactions as t', 't.id', '=', 'aat.transaction_id')
            ->leftJoin('accounting_acc_trans_mappings as atm', 'atm.id', '=', 'aat.acc_trans_mapping_id')
            ->leftJoin('transaction_payments as tp', 'tp.id', '=', 'aat.transaction_payment_id')
            ->leftJoin('transactions as payment_parent', 'payment_parent.id', '=', 'tp.transaction_id')
            ->leftJoin('contacts as c', 'c.id', '=', 't.contact_id')
            ->where('aat.accounting_account_id', $account->id)
            ->whereDate('aat.operation_date', '>=', $data['start_date'])
            ->whereDate('aat.operation_date', '<=', $data['end_date']);
        // The account's business scope is enforced above; transaction references are linked only after verifying source ownership.
        $rows = $query->orderBy('aat.operation_date')->orderBy('aat.id')
            ->select('aat.id', 'aat.operation_date', 'aat.type', 'aat.amount', 'aat.sub_type', 'aat.note as description', 'aat.transaction_id', 'aat.transaction_payment_id', 'aat.acc_trans_mapping_id', 'atm.ref_no as mapping_ref', 'atm.business_id as mapping_business_id', 't.invoice_no', 't.ref_no as transaction_ref', 't.type as transaction_type', 't.business_id as source_business_id', 'tp.transaction_id as payment_transaction_id', 'payment_parent.business_id as payment_business_id', 'c.name as contact_name')
            ->forPage($page, $perPage)->get();
        $opening = DB::table('accounting_accounts_transactions')->where('accounting_account_id', $account->id)
            ->whereDate('operation_date', '<', $data['start_date'])
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) as balance")->value('balance');
        $prior = DB::table('accounting_accounts_transactions')->where('accounting_account_id', $account->id)
            ->whereDate('operation_date', '>=', $data['start_date'])->whereDate('operation_date', '<=', $data['end_date'])
            ->where(function ($q) use ($rows, $page, $perPage) {
                if ($page <= 1 || $rows->isEmpty()) { $q->whereRaw('1 = 0'); return; }
                $first = $rows->first();
                $q->where('operation_date', '<', $first->operation_date)->orWhere(function ($nested) use ($first) { $nested->where('operation_date', $first->operation_date)->where('id', '<', $first->id); });
            })->selectRaw("COALESCE(SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END), 0) as balance")->value('balance');
        $running = TrialBalanceCalculator::add((string) $opening, (string) $prior);
        foreach ($rows as $row) {
            $row->running_balance = $row->type === 'debit' ? TrialBalanceCalculator::add($running, $row->amount) : TrialBalanceCalculator::subtract($running, $row->amount);
            $running = $row->running_balance;
            $row->document_url = null;
            $row->reference = $row->invoice_no ?: ($row->transaction_ref ?: ($row->mapping_ref ?: ('#'.$row->id)));
            if ($row->transaction_id && $row->source_business_id && (int) $row->source_business_id === (int) $businessId) {
                if (in_array($row->transaction_type, ['sell', 'sales_order', 'sales_order_partial'], true)) {
                    $row->document_url = action([\App\Http\Controllers\SellController::class, 'show'], [$row->transaction_id]);
                } elseif (in_array($row->transaction_type, ['purchase', 'opening_stock'], true)) {
                    $row->document_url = action([\App\Http\Controllers\PurchaseController::class, 'show'], [$row->transaction_id]);
                } elseif ($row->transaction_type === 'sell_return') {
                    $row->document_url = action([\App\Http\Controllers\SellReturnController::class, 'show'], [$row->transaction_id]);
                } elseif ($row->transaction_type === 'purchase_return') {
                    $row->document_url = action([\App\Http\Controllers\PurchaseReturnController::class, 'show'], [$row->transaction_id]);
                }
            }
            if ($row->transaction_payment_id && $row->payment_transaction_id && (int) $row->payment_business_id === (int) $businessId) {
                $row->document_url = route('accounting.trialBalance.preview', ['kind' => 'payment', 'id' => $row->transaction_payment_id]);
            } elseif (!$row->transaction_id && $row->acc_trans_mapping_id && (int) $row->mapping_business_id === (int) $businessId) {
                $row->document_url = route('accounting.trialBalance.preview', ['kind' => 'mapping', 'id' => $row->acc_trans_mapping_id]);
            } elseif ($row->sub_type === 'opening_balance') {
                $row->document_url = route('accounting.trialBalance.preview', ['kind' => 'line', 'id' => $row->id]);
            }
            if ($row->source_business_id && (int) $row->source_business_id !== (int) $businessId) {
                $row->transaction_id = null;
                $row->transaction_ref = null;
                $row->invoice_no = null;
                $row->contact_name = null;
                $row->reference = '#'.$row->id;
            }
            if ($row->mapping_business_id && (int) $row->mapping_business_id !== (int) $businessId) {
                $row->document_url = null;
                $row->mapping_ref = null;
                $row->reference = '#'.$row->id;
            }
        }
        $total = DB::table('accounting_accounts_transactions')->where('accounting_account_id', $account->id)->whereDate('operation_date', '>=', $data['start_date'])->whereDate('operation_date', '<=', $data['end_date'])->count();
        return view('accounting::report.trial_balance_transactions', compact('rows', 'page', 'perPage', 'total', 'data'));
    }

    public function trialBalancePreview($kind, $id)
    {
        $businessId = request()->session()->get('user.business_id');
        if (! (auth()->user()->can('superadmin') || $this->moduleUtil->hasThePermissionInSubscription($businessId, 'accounting_module')) || ! auth()->user()->can('accounting.view_reports')) abort(403);
        abort_unless(in_array($kind, ['mapping', 'line', 'payment'], true), 404);
        $header = null;
        $lines = collect();
        $payment = null;
        if ($kind === 'mapping') {
            $header = DB::table('accounting_acc_trans_mappings')->where('business_id', $businessId)->where('id', $id)->first();
            abort_unless($header, 404);
            $lines = DB::table('accounting_accounts_transactions as aat')->join('accounting_accounts as a', 'a.id', '=', 'aat.accounting_account_id')
                ->where('a.business_id', $businessId)->where('aat.acc_trans_mapping_id', $header->id)
                ->orderBy('a.gl_code')->get(['a.gl_code', 'a.name', 'aat.operation_date', 'aat.type', 'aat.amount', 'aat.note']);
        } elseif ($kind === 'line') {
            $line = DB::table('accounting_accounts_transactions as aat')->join('accounting_accounts as a', 'a.id', '=', 'aat.accounting_account_id')
                ->where('a.business_id', $businessId)->where('aat.id', $id)->first(['a.gl_code', 'a.name', 'aat.operation_date', 'aat.type', 'aat.amount', 'aat.note', 'aat.sub_type']);
            abort_unless($line, 404);
            $header = (object) ['ref_no' => 'Opening balance', 'operation_date' => $line->operation_date, 'note' => $line->note, 'type' => $line->sub_type];
            $lines = collect([$line]);
        } else {
            $payment = DB::table('transaction_payments as tp')->join('transactions as t', 't.id', '=', 'tp.transaction_id')
                ->leftJoin('contacts as c', 'c.id', '=', 't.contact_id')->where('t.business_id', $businessId)->where('tp.id', $id)
                ->first(['tp.id', 'tp.amount', 'tp.method', 'tp.paid_on', 'tp.payment_ref_no', 'tp.note', 't.invoice_no', 't.ref_no', 't.type', 'c.name as contact_name']);
            abort_unless($payment, 404);
            $header = (object) ['ref_no' => $payment->payment_ref_no ?: $payment->invoice_no ?: $payment->ref_no, 'operation_date' => $payment->paid_on, 'note' => $payment->note, 'type' => $payment->type];
        }
        return view('accounting::report.trial_balance_preview', compact('header', 'lines', 'payment'));
    }

    /**
     * Trial Balance
     *
     * @return Response
     */
    public function balanceSheet()
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') ||
            $this->moduleUtil->hasThePermissionInSubscription($business_id, 'accounting_module')) ||
            ! (auth()->user()->can('accounting.view_reports'))) {
            abort(403, 'Unauthorized action.');
        }

        if (! empty(request()->start_date) && ! empty(request()->end_date)) {
            $start_date = request()->start_date;
            $end_date = request()->end_date;
        } else {
            $fy = $this->businessUtil->getCurrentFinancialYear($business_id);
            $start_date = $fy['start'];
            $end_date = $fy['end'];
        }

        $balance_formula = $this->accountingUtil->balanceFormula();

        $assets = AccountingAccount::join('accounting_accounts_transactions as AAT',
                                'AAT.accounting_account_id', '=', 'accounting_accounts.id')
                    ->join('accounting_account_types as AATP',
                                'AATP.id', '=', 'accounting_accounts.account_sub_type_id')
                    ->leftJoin('accounting_accounts as control', 'control.id', '=', 'accounting_accounts.parent_account_id')
                    ->leftJoin('accounting_account_types as account_class', function ($join) {
                        $join->on('account_class.account_primary_type', '=', 'accounting_accounts.account_primary_type')
                            ->on('account_class.business_id', '=', 'accounting_accounts.business_id')
                            ->where('account_class.account_type', '=', 'account_class');
                    })
                    ->whereDate('AAT.operation_date', '>=', $start_date)
                    ->whereDate('AAT.operation_date', '<=', $end_date)
                    ->select(DB::raw($balance_formula), 'accounting_accounts.id', 'accounting_accounts.gl_code', 'accounting_accounts.name', 'AATP.name as sub_type', 'control.name as control_name', DB::raw('COALESCE(account_class.name, accounting_accounts.account_primary_type) as class_name'))
                    ->where('accounting_accounts.business_id', $business_id)
                    ->where(function ($query) { $query->where('accounting_accounts.account_primary_type', 'asset')->orWhere('account_class.report_group', 'asset'); })
                    ->groupBy('accounting_accounts.id', 'accounting_accounts.gl_code', 'accounting_accounts.name', 'AATP.name', 'control.name', 'account_class.name', 'accounting_accounts.account_primary_type')
                    ->get();

        $liabilities = AccountingAccount::join('accounting_accounts_transactions as AAT',
                                'AAT.accounting_account_id', '=', 'accounting_accounts.id')
                    ->join('accounting_account_types as AATP',
                                'AATP.id', '=', 'accounting_accounts.account_sub_type_id')
                    ->leftJoin('accounting_accounts as control', 'control.id', '=', 'accounting_accounts.parent_account_id')
                    ->leftJoin('accounting_account_types as account_class', function ($join) {
                        $join->on('account_class.account_primary_type', '=', 'accounting_accounts.account_primary_type')
                            ->on('account_class.business_id', '=', 'accounting_accounts.business_id')
                            ->where('account_class.account_type', '=', 'account_class');
                    })
                    ->whereDate('AAT.operation_date', '>=', $start_date)
                    ->whereDate('AAT.operation_date', '<=', $end_date)
                    ->select(DB::raw($balance_formula), 'accounting_accounts.id', 'accounting_accounts.gl_code', 'accounting_accounts.name', 'AATP.name as sub_type', 'control.name as control_name', DB::raw('COALESCE(account_class.name, accounting_accounts.account_primary_type) as class_name'))
                    ->where('accounting_accounts.business_id', $business_id)
                    ->where(function ($query) { $query->where('accounting_accounts.account_primary_type', 'liability')->orWhere('account_class.report_group', 'liability'); })
                    ->groupBy('accounting_accounts.id', 'accounting_accounts.gl_code', 'accounting_accounts.name', 'AATP.name', 'control.name', 'account_class.name', 'accounting_accounts.account_primary_type')
                    ->get();

        $equities = AccountingAccount::join('accounting_accounts_transactions as AAT',
                                'AAT.accounting_account_id', '=', 'accounting_accounts.id')
                    ->join('accounting_account_types as AATP',
                                'AATP.id', '=', 'accounting_accounts.account_sub_type_id')
                    ->leftJoin('accounting_accounts as control', 'control.id', '=', 'accounting_accounts.parent_account_id')
                    ->leftJoin('accounting_account_types as account_class', function ($join) {
                        $join->on('account_class.account_primary_type', '=', 'accounting_accounts.account_primary_type')
                            ->on('account_class.business_id', '=', 'accounting_accounts.business_id')
                            ->where('account_class.account_type', '=', 'account_class');
                    })
                    ->whereDate('AAT.operation_date', '>=', $start_date)
                    ->whereDate('AAT.operation_date', '<=', $end_date)
                    ->select(DB::raw($balance_formula), 'accounting_accounts.id', 'accounting_accounts.gl_code', 'accounting_accounts.name', 'AATP.name as sub_type', 'control.name as control_name', DB::raw('COALESCE(account_class.name, accounting_accounts.account_primary_type) as class_name'))
                    ->where('accounting_accounts.business_id', $business_id)
                    ->where(function ($query) { $query->where('accounting_accounts.account_primary_type', 'equity')->orWhere('account_class.report_group', 'equity'); })
                    ->groupBy('accounting_accounts.id', 'accounting_accounts.gl_code', 'accounting_accounts.name', 'AATP.name', 'control.name', 'account_class.name', 'accounting_accounts.account_primary_type')
                    ->get();

        return view('accounting::report.balance_sheet')
            ->with(compact('assets', 'liabilities', 'equities', 'start_date', 'end_date'));
    }

    public function accountReceivableAgeingReport()
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') ||
            $this->moduleUtil->hasThePermissionInSubscription($business_id, 'accounting_module')) ||
            ! (auth()->user()->can('accounting.view_reports'))) {
            abort(403, 'Unauthorized action.');
        }

        $location_id = request()->input('location_id', null);

        $report_details = $this->accountingUtil->getAgeingReport($business_id, 'sell', 'contact', $location_id);

        $business_locations = BusinessLocation::forDropdown($business_id, true);

        return view('accounting::report.account_receivable_ageing_report')
        ->with(compact('report_details', 'business_locations'));
    }

    public function accountPayableAgeingReport()
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') ||
            $this->moduleUtil->hasThePermissionInSubscription($business_id, 'accounting_module')) ||
            ! (auth()->user()->can('accounting.view_reports'))) {
            abort(403, 'Unauthorized action.');
        }

        $location_id = request()->input('location_id', null);
        $report_details = $this->accountingUtil->getAgeingReport($business_id, 'purchase', 'contact',
        $location_id);
        $business_locations = BusinessLocation::forDropdown($business_id, true);

        return view('accounting::report.account_payable_ageing_report')
        ->with(compact('report_details', 'business_locations'));
    }

    public function accountReceivableAgeingDetails()
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') ||
            $this->moduleUtil->hasThePermissionInSubscription($business_id, 'accounting_module')) ||
            ! (auth()->user()->can('accounting.view_reports'))) {
            abort(403, 'Unauthorized action.');
        }

        $location_id = request()->input('location_id', null);

        $report_details = $this->accountingUtil->getAgeingReport($business_id, 'sell', 'due_date',
        $location_id);

        $business_locations = BusinessLocation::forDropdown($business_id, true);

        return view('accounting::report.account_receivable_ageing_details')
        ->with(compact('business_locations', 'report_details'));
    }

    public function accountPayableAgeingDetails()
    {
        $business_id = request()->session()->get('user.business_id');

        if (! (auth()->user()->can('superadmin') ||
            $this->moduleUtil->hasThePermissionInSubscription($business_id, 'accounting_module')) ||
            ! (auth()->user()->can('accounting.view_reports'))) {
            abort(403, 'Unauthorized action.');
        }

        $location_id = request()->input('location_id', null);

        $report_details = $this->accountingUtil->getAgeingReport($business_id, 'purchase', 'due_date',
        $location_id);

        $business_locations = BusinessLocation::forDropdown($business_id, true);

        return view('accounting::report.account_payable_ageing_details')
        ->with(compact('business_locations', 'report_details'));
    }
}
