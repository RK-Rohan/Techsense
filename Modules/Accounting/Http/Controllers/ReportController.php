<?php

namespace Modules\Accounting\Http\Controllers;

use App\BusinessLocation;
use App\Utils\BusinessUtil;
use App\Utils\ModuleUtil;
use DB;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Utils\AccountingUtil;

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
            $start_date = request()->start_date;
            $end_date = request()->end_date;
        } else {
            $fy = $this->businessUtil->getCurrentFinancialYear($business_id);
            $start_date = $fy['start'];
            $end_date = $fy['end'];
        }

        $accounts = AccountingAccount::join('accounting_accounts_transactions as AAT',
                                'AAT.accounting_account_id', '=', 'accounting_accounts.id')
                            ->leftJoin('accounting_accounts as control', 'control.id', '=', 'accounting_accounts.parent_account_id')
                            ->leftJoin('accounting_account_types as account_group', 'account_group.id', '=', 'accounting_accounts.account_sub_type_id')
                            ->leftJoin('accounting_account_types as account_class', function ($join) {
                                $join->on('account_class.account_primary_type', '=', 'accounting_accounts.account_primary_type')
                                    ->on('account_class.business_id', '=', 'accounting_accounts.business_id')
                                    ->where('account_class.account_type', '=', 'account_class');
                            })
                            ->where('accounting_accounts.business_id', $business_id)
                            ->whereDate('AAT.operation_date', '>=', $start_date)
                            ->whereDate('AAT.operation_date', '<=', $end_date)
                            ->select(
                                DB::raw("SUM(IF(AAT.type = 'credit', AAT.amount, 0)) as credit_balance"),
                                DB::raw("SUM(IF(AAT.type = 'debit', AAT.amount, 0)) as debit_balance"),
                                'accounting_accounts.id', 'accounting_accounts.gl_code', 'accounting_accounts.name',
                                'account_group.name as group_name', 'control.name as control_name',
                                DB::raw('COALESCE(account_class.name, accounting_accounts.account_primary_type) as class_name')
                            )
                            ->groupBy('accounting_accounts.id', 'accounting_accounts.gl_code', 'accounting_accounts.name', 'account_group.name', 'control.name', 'account_class.name', 'accounting_accounts.account_primary_type')
                            ->get();

        return view('accounting::report.trial_balance')
            ->with(compact('accounts', 'start_date', 'end_date'));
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
